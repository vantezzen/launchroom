// Package ambassadord runs the ambassador (docs/05 §3) as launchroomd's
// system container lr-system-ambassador and keeps its listeners in step with
// the NodeState's ambassadors.
//
// Design:
//   - Image: built locally from launchroomd's own launchroom-ambassador
//     binary (a static Go binary next to launchroomd) with the Engine's
//     image import, tagged lr-system-ambassador:<16 hex of its sha256>. No
//     registry, no pull and nothing the dashboard chooses: the image is as
//     trusted as launchroomd itself.
//   - Network: its own bridge lr-system-ambassador (LR_AMBASSADOR_SUBNET,
//     default 10.232.1.0/24) provides the default gateway (GwPriority), so
//     every connection to an upstream leaves through that bridge, where the
//     nftables chain `ambassador` allows exactly the listed upstreams
//     (mesh-published ports) and nothing else. Environment networks stay
//     blocked from the mesh range as before.
//   - Listeners: the container joins every environment network with
//     ambassadors, with the remote services' slugs as network aliases, so
//     `postgres` resolves to it there (Docker DNS). Each listener binds the
//     ambassador's address on that network only, and accepts clients only
//     from that network's subnet: one ambassador serves many environments
//     without mixing them.
//   - Config: a JSON file in the volume lr-system-ambassador-config, copied
//     in through the Engine archive API; the forwarder re-reads it several
//     times a second. Changing listeners or upstreams never restarts the
//     container.
//   - Leaving a network (Docker changes aliases only by reconnecting): the
//     forwarder closes its connections there first, so apps notice and
//     connect again instead of waiting on an address that is gone.
//   - Hardening: non-root (65534), cap-drop ALL, no-new-privileges,
//     read-only root filesystem, memory/pids limits, json-file rotation.
package ambassadord

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"maps"
	"net/netip"
	"os"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/api/types/network"

	"github.com/vantezzen/launchroom/daemon/internal/ambassador"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Fixed host-side names.
const (
	// BinaryName is the forwarder binary shipped next to launchroomd.
	BinaryName = "launchroom-ambassador"

	configDir  = "/config"
	configFile = "ambassador.json"
	user       = "65534:65534"
	// gwPriority makes the ambassador's own network the default gateway.
	gwPriority = 1000
	// closeWait is how long the forwarder gets to read a config and close
	// its connections before the container leaves a network.
	closeWait = 3 * ambassador.PollInterval
	memoryMB  = 256
	pids      = 1024
)

// DefaultSubnet is the ambassador network (docs/05 §7).
var DefaultSubnet = netip.MustParsePrefix("10.232.1.0/24")

// Options configures a Manager.
type Options struct {
	ServerID string
	Docker   docker.Client
	Ops      docker.AmbassadorOps
	// Binary is the launchroom-ambassador executable to build the image from.
	Binary string
	Subnet netip.Prefix
	// DrainSeconds is passed to the forwarder (0 = its default).
	DrainSeconds int
	Log          *slog.Logger
}

// Manager converges the ambassador container.
type Manager struct {
	o Options

	mu        sync.Mutex
	binHash   string
	binStamp  string
	written   []byte // the config last copied into the current container
	writtenTo string // its container id
	refused   []string
	clashing  []string
}

// New returns a Manager.
func New(o Options) *Manager {
	if !o.Subnet.IsValid() {
		o.Subnet = DefaultSubnet
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	return &Manager{o: o}
}

// Status is the outcome of one Sync (for logs and tests).
type Status struct {
	Running   bool
	Listeners []ambassador.Listener
}

// Sync converges the container to ns.Ambassadors (after the policy floor).
// Without ambassadors the container and its network are removed (the
// config volume is kept). Environment networks that do not exist yet are
// skipped until the next pass.
func (m *Manager) Sync(ctx context.Context, ns *state.NodeState) (Status, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	desired, refused := policy.FilterAmbassadors(ns)
	if !slices.Equal(refused, m.refused) {
		if len(refused) > 0 {
			m.o.Log.Warn("local policy refused ambassador listeners or upstreams", "refused", refused)
		}
		m.refused = refused
	}
	if len(desired) == 0 {
		return Status{}, m.remove(ctx)
	}
	if m.o.Ops == nil {
		return Status{}, errors.New("ambassador: the Docker client cannot run system containers")
	}
	image, err := m.ensureImage(ctx)
	if err != nil {
		return Status{}, err
	}
	if err := m.ensureNetwork(ctx); err != nil {
		return Status{}, err
	}
	// Docker fails closed: the ambassador only runs behind its firewall
	// chain (docker.ErrNotIsolated).
	c, err := m.ensureContainer(ctx, image)
	if err != nil {
		return Status{}, fmt.Errorf("ambassador: not started: %w", err)
	}
	desired, clashing := distinctPorts(desired, c.Aliases)
	if !slices.Equal(clashing, m.clashing) {
		if len(clashing) > 0 {
			m.o.Log.Warn("services on other servers can't be reached here: another one in their network has the same port", "services", clashing)
		}
		m.clashing = clashing
	}
	if c, err = m.attach(ctx, c, desired); err != nil {
		return Status{}, err
	}
	cfg := Config(c, desired, m.o.DrainSeconds)
	if err := m.writeConfig(ctx, c.ID, cfg); err != nil {
		return Status{}, err
	}
	return Status{Running: true, Listeners: cfg.Listeners}, nil
}

// Detach disconnects the ambassador from an environment network that is
// about to be removed (the reconciler removes networks before the next
// Sync would leave them). No-op when it is not attached.
func (m *Manager) Detach(ctx context.Context, network string) error {
	if network == names.AmbassadorNetwork || m.o.Ops == nil {
		return nil
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	cs, err := m.list(ctx)
	if err != nil {
		return err
	}
	for _, c := range cs {
		if _, ok := c.Networks[network]; !ok {
			continue
		}
		m.o.Log.Info("ambassador leaves network", "network", network, "reason", "network removed")
		if err := m.o.Ops.DisconnectNetwork(ctx, network, c.ID); err != nil && !errors.Is(err, docker.ErrNotFound) {
			return err
		}
		m.written, m.writtenTo = nil, "" // its listeners there are gone; rewrite the config
	}
	return nil
}

// distinctPorts leaves out services whose port another one in the same
// network has: the container has one address per network, so it can serve
// a port there once. A service is left out with all its ports and its
// alias, so its name never leads to the other one. Services that current
// (the container's aliases by network) already names keep their place.
func distinctPorts(desired []policy.Ambassador, current map[string][]string) (kept []policy.Ambassador, clashing []string) {
	type service struct{ network, alias string }
	type listen struct {
		network string
		port    state.Port
	}
	ports := map[service][]state.Port{}
	var order []service
	for _, a := range desired {
		s := service{string(a.Network.Name), string(a.Alias)}
		if _, ok := ports[s]; !ok {
			order = append(order, s)
		}
		ports[s] = append(ports[s], a.Port)
	}
	attached := func(s service) int {
		if slices.Contains(current[s.network], s.alias) {
			return 0
		}
		return 1
	}
	slices.SortStableFunc(order, func(a, b service) int { return attached(a) - attached(b) })
	taken := map[listen]bool{}
	out := map[service]bool{}
	for _, s := range order {
		if slices.ContainsFunc(ports[s], func(p state.Port) bool { return taken[listen{s.network, p}] }) {
			out[s] = true
			clashing = append(clashing, s.network+"/"+s.alias)
			continue
		}
		for _, p := range ports[s] {
			taken[listen{s.network, p}] = true
		}
	}
	slices.Sort(clashing)
	for _, a := range desired {
		if !out[service{string(a.Network.Name), string(a.Alias)}] {
			kept = append(kept, a)
		}
	}
	return kept, clashing
}

// Config builds the forwarder config: one listener per ambassador on the
// container's address in that network (networks it is not attached to yet
// are left out).
func Config(c docker.Container, desired []policy.Ambassador, drainSeconds int) ambassador.Config {
	cfg := ambassador.Config{Listeners: []ambassador.Listener{}, DrainSeconds: drainSeconds}
	for _, a := range desired {
		ip, ok := c.Networks[string(a.Network.Name)]
		if !ok || !ip.IsValid() {
			continue
		}
		ups := make([]string, len(a.Upstreams))
		for i, u := range a.Upstreams {
			ups[i] = u.String()
		}
		cfg.Listeners = append(cfg.Listeners, ambassador.Listener{
			Listen:    netip.AddrPortFrom(ip, uint16(a.Port)).String(), //nolint:gosec // validated 1-65535
			Clients:   string(a.Network.Subnet),
			Upstreams: ups,
			Balance:   ambassador.LeastConn,
		})
	}
	return cfg
}

func (m *Manager) list(ctx context.Context) ([]docker.Container, error) {
	return m.o.Docker.ListContainers(ctx, map[string]string{names.LabelSystem: names.SystemAmbassador})
}

func (m *Manager) remove(ctx context.Context) error {
	cs, err := m.list(ctx)
	if err != nil {
		return err
	}
	var errs []error
	for _, c := range cs {
		m.o.Log.Info("removing the ambassador (no ambassadors left)", "container", c.Name)
		if c.Running() {
			errs = append(errs, m.o.Docker.StopContainer(ctx, c.ID, 10*time.Second))
		}
		errs = append(errs, m.o.Docker.RemoveContainer(ctx, c.ID))
	}
	m.written, m.writtenTo = nil, ""
	if err := errors.Join(errs...); err != nil {
		return err
	}
	nets, err := m.o.Docker.ListNetworks(ctx)
	if err != nil {
		return err
	}
	for _, n := range nets {
		if n.Name == names.AmbassadorNetwork && n.Labels[names.LabelSystem] == names.SystemAmbassador {
			if err := m.o.Docker.RemoveNetwork(ctx, n.ID); err != nil {
				return err
			}
		}
	}
	return nil
}

// binaryHash hashes the forwarder binary (cached by size and mtime).
func (m *Manager) binaryHash() (string, error) {
	fi, err := os.Stat(m.o.Binary)
	if err != nil {
		return "", fmt.Errorf("ambassador: binary %s: %w", m.o.Binary, err)
	}
	stamp := fmt.Sprintf("%d|%d", fi.Size(), fi.ModTime().UnixNano())
	if stamp == m.binStamp && m.binHash != "" {
		return m.binHash, nil
	}
	f, err := os.Open(m.o.Binary)
	if err != nil {
		return "", err
	}
	defer func() { _ = f.Close() }()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	m.binStamp, m.binHash = stamp, hex.EncodeToString(h.Sum(nil))
	return m.binHash, nil
}

// ImageRef is the local image tag for a binary hash.
func ImageRef(hash string) string { return names.AmbassadorImageRepo + ":" + hash[:16] }

func (m *Manager) ensureImage(ctx context.Context) (string, error) {
	hash, err := m.binaryHash()
	if err != nil {
		return "", err
	}
	ref := ImageRef(hash)
	ok, err := m.o.Docker.ImagePresent(ctx, ref)
	if err != nil || ok {
		return ref, err
	}
	bin, err := os.ReadFile(m.o.Binary)
	if err != nil {
		return "", err
	}
	if sum := sha256.Sum256(bin); hex.EncodeToString(sum[:]) != hash {
		return "", errors.New("ambassador: binary changed while building the image; retrying on the next pass")
	}
	m.o.Log.Info("building the ambassador image from launchroomd's binary", "image", ref)
	err = m.o.Ops.ImportImage(ctx, ref, rootfs(bin), []string{
		`ENTRYPOINT ["/` + BinaryName + `"]`,
		`CMD ["--config", "` + configDir + "/" + configFile + `"]`,
		"USER " + user,
		"LABEL " + names.LabelManaged + "=true",
	})
	return ref, err
}

// rootfs is a tar with the forwarder binary at /launchroom-ambassador and
// an empty /config mount point owned by the forwarder's user.
func rootfs(bin []byte) io.Reader {
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	t := time.Unix(0, 0)
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: strings.TrimPrefix(configDir, "/") + "/", Mode: 0o755, Uid: 65534, Gid: 65534, ModTime: t})
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: BinaryName, Mode: 0o555, Size: int64(len(bin)), ModTime: t})
	_, _ = tw.Write(bin)
	_ = tw.Close()
	return &buf
}

func (m *Manager) ensureNetwork(ctx context.Context) error {
	nets, err := m.o.Docker.ListNetworks(ctx)
	if err != nil {
		return err
	}
	for _, n := range nets {
		if n.Name != names.AmbassadorNetwork {
			continue
		}
		if len(n.Subnets) == 1 && n.Subnets[0] == m.o.Subnet {
			return nil
		}
		return fmt.Errorf("ambassador: network %s exists with subnet %v, want %s (remove it or change LR_AMBASSADOR_SUBNET)", names.AmbassadorNetwork, n.Subnets, m.o.Subnet)
	}
	labels := docker.ManagedLabels(m.o.ServerID)
	labels[names.LabelSystem] = names.SystemAmbassador
	labels[names.LabelNetwork] = "system-ambassador"
	_, err = m.o.Docker.CreateNetwork(ctx, docker.NetworkCreate{Name: names.AmbassadorNetwork, Subnet: m.o.Subnet, Labels: labels})
	return err
}

// ContainerSpec is the built-in container spec.
func (m *Manager) ContainerSpec(image string) *docker.ContainerCreate {
	labels := docker.ManagedLabels(m.o.ServerID)
	labels[names.LabelSystem] = names.SystemAmbassador
	pidLimit := int64(pids)
	mem := int64(memoryMB) << 20
	init := true
	hc := policy.BaseHostConfig()
	hc.NetworkMode = names.AmbassadorNetwork
	hc.RestartPolicy = container.RestartPolicy{Name: container.RestartPolicyUnlessStopped}
	hc.ReadonlyRootfs, hc.Init = true, &init
	// Listeners on service ports below 1024 without capabilities (Docker's
	// default for bridge networks, made explicit).
	hc.Sysctls = map[string]string{"net.ipv4.ip_unprivileged_port_start": "0"}
	hc.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: names.AmbassadorConfigVolume, Target: configDir}}
	hc.Resources = container.Resources{Memory: mem, MemorySwap: mem, NanoCPUs: 1e9, PidsLimit: &pidLimit}
	return &docker.ContainerCreate{
		Name: names.AmbassadorContainer,
		Config: &container.Config{
			Image:  image,
			User:   user,
			Labels: labels,
		},
		HostConfig: hc,
		Networking: &network.NetworkingConfig{EndpointsConfig: map[string]*network.EndpointSettings{
			names.AmbassadorNetwork: {GwPriority: gwPriority},
		}},
	}
}

func (m *Manager) ensureContainer(ctx context.Context, image string) (docker.Container, error) {
	c, created, err := docker.SystemContainer{
		Component: names.SystemAmbassador, Spec: m.ContainerSpec(image), Extra: []string{m.o.Subnet.String()},
		Volumes: []string{names.AmbassadorConfigVolume},
	}.Ensure(ctx, m.o.Docker, m.o.Log)
	if created {
		m.written, m.writtenTo = nil, ""
	}
	return c, err
}

// attach connects the container to the environment networks with
// ambassadors (aliases = the remote services' slugs) and disconnects it from
// the others. An alias change reconnects that network only.
func (m *Manager) attach(ctx context.Context, c docker.Container, desired []policy.Ambassador) (docker.Container, error) {
	want := map[string][]string{}
	for _, a := range desired {
		want[string(a.Network.Name)] = append(want[string(a.Network.Name)], string(a.Alias))
	}
	for name, aliases := range want {
		slices.Sort(aliases)
		want[name] = slices.Compact(aliases)
	}
	have, err := m.o.Docker.ListNetworks(ctx)
	if err != nil {
		return c, err
	}
	subnets := map[string][]netip.Prefix{}
	for _, n := range have {
		subnets[n.Name] = n.Subnets
	}
	changed := false
	var errs []error
	leaving := leavingNetworks(c, want)
	if err := m.closeConnections(ctx, c, desired, leaving, subnets); err != nil {
		return c, err
	}
	for _, name := range leaving {
		_, ok := want[name]
		m.o.Log.Info("ambassador leaves network", "network", name, "reason", map[bool]string{true: "aliases changed", false: "no ambassadors"}[ok])
		if err := m.o.Ops.DisconnectNetwork(ctx, name, c.ID); err != nil && !errors.Is(err, docker.ErrNotFound) {
			errs = append(errs, err)
			continue
		}
		delete(c.Networks, name)
		changed = true
	}
	for _, name := range slices.Sorted(maps.Keys(want)) {
		if _, ok := c.Networks[name]; ok {
			continue
		}
		if _, ok := subnets[name]; !ok {
			continue // created by the reconciler with the first workload; next pass
		}
		m.o.Log.Info("ambassador joins network", "network", name, "aliases", want[name])
		if err := m.o.Ops.ConnectNetwork(ctx, name, c.ID, want[name]); err != nil {
			errs = append(errs, err)
			continue
		}
		changed = true
	}
	if changed {
		fresh, err := m.o.Docker.InspectContainer(ctx, c.ID)
		if err != nil {
			return c, err
		}
		c = fresh
	}
	return c, errors.Join(errs...)
}

// leavingNetworks are the environment networks the container is attached to
// without ambassadors or with other aliases (sorted).
func leavingNetworks(c docker.Container, want map[string][]string) []string {
	var out []string
	for name := range c.Networks {
		if name == names.AmbassadorNetwork {
			continue
		}
		aliases, ok := want[name]
		if !ok || !slices.Equal(slices.Sorted(slices.Values(c.Aliases[name])), aliases) {
			out = append(out, name)
		}
	}
	slices.Sort(out)
	return out
}

// closeConnections has the forwarder close its connections on the networks
// the container is about to leave and waits until it did. The other
// networks' listeners stay as they are.
func (m *Manager) closeConnections(ctx context.Context, c docker.Container, desired []policy.Ambassador, leaving []string, subnets map[string][]netip.Prefix) error {
	if len(leaving) == 0 || !c.Running() {
		return nil
	}
	stay := c
	stay.Networks = maps.Clone(c.Networks)
	var closing []string
	for _, name := range leaving {
		delete(stay.Networks, name)
		for _, p := range subnets[name] {
			closing = append(closing, p.String())
		}
	}
	cfg := Config(stay, desired, m.o.DrainSeconds)
	cfg.Close = closing
	if err := m.writeConfig(ctx, c.ID, cfg); err != nil {
		return err
	}
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(closeWait):
		return nil
	}
}

func (m *Manager) writeConfig(ctx context.Context, id string, cfg ambassador.Config) error {
	data, err := json.MarshalIndent(cfg, "", "  ")
	if err != nil {
		return err
	}
	data = append(data, '\n')
	if bytes.Equal(data, m.written) && m.writtenTo == id {
		return nil
	}
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: configFile, Mode: 0o444, Size: int64(len(data)), Uid: 65534, Gid: 65534, ModTime: time.Now()})
	_, _ = tw.Write(data)
	_ = tw.Close()
	if err := m.o.Ops.CopyToContainer(ctx, id, configDir, &buf); err != nil {
		return fmt.Errorf("ambassador: write config: %w", err)
	}
	m.written, m.writtenTo = data, id
	m.o.Log.Info("ambassador config updated", "listeners", len(cfg.Listeners))
	return nil
}
