// Package hostinspect runs "host_inspection" tasks (D143, docs/03 §13.3,
// docs/09 R53): it reads the containers, volumes and networks another
// platform (or plain docker compose) runs on this server, through
// dockerd-guard's foreign-read allow-list, for an import (docs/25). Only
// while the server's own .env allows it; nothing on the host changes.
//
// What crosses to the dashboard in clear are names, images, ports, mounts,
// networks and labels that don't look like secrets. Variable values that
// differ from the image's defaults, secret-looking labels and commands
// that differ from the image's are sealed with crypto_box_seal to the
// task's own key, whose private half the dashboard keeps in the import
// run's vault. Local logs carry counts only.
package hostinspect

import (
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/netip"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/identity"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Options configures the handler.
type Options struct {
	Docker docker.ForeignOps
	Log    *slog.Logger
	Now    func() time.Time
	// Rand is the randomness for sealing (default crypto/rand).
	Rand io.Reader
}

// Handler returns the handler for "host_inspection" tasks.
func Handler(o Options) tasks.Handler {
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.HostInspectionSpec)
		if !ok {
			return state.TaskResults{}, errors.New("host_inspection handler got another spec")
		}
		res, err := Inspect(ctx, o, spec)
		if err != nil {
			return state.TaskResults{}, err
		}
		return state.TaskResults{HostInspection: res}, nil
	}
}

// Compose and stack labels.
const (
	labelProject   = "com.docker.compose.project"
	labelService   = "com.docker.compose.service"
	labelOneOff    = "com.docker.compose.oneoff"
	labelDependsOn = "com.docker.compose.depends_on"
	labelStack     = "com.docker.stack.namespace"
	labelSwarmSvc  = "com.docker.swarm.service.name"
)

// Inspect reads the server's foreign Docker objects.
func Inspect(ctx context.Context, o Options, spec *state.HostInspectionSpec) (*state.HostInspectionResult, error) {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Rand == nil {
		o.Rand = rand.Reader
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	pub, err := identity.ParseSealingKey(string(spec.SealTo))
	if err != nil {
		return nil, fmt.Errorf("sealTo: %w", err)
	}
	sw, err := o.Docker.HostInspection(ctx)
	if err != nil {
		return nil, err
	}
	if !sw.Read || !o.Now().Before(sw.Until) {
		return nil, docker.ErrHostInspectionOff
	}
	facts, err := o.Docker.DockerFacts(ctx)
	if err != nil {
		return nil, err
	}
	res := &state.HostInspectionResult{
		Docker:     state.HostDocker{Version: state.Shorten(clean(facts.Version), 64), Swarm: state.SwarmRole(facts.Swarm), Rootless: facts.Rootless},
		Containers: []state.ForeignContainer{}, Volumes: []state.ForeignVolume{}, Networks: []state.ForeignNetwork{},
	}
	if res.Docker.Swarm.Validate() != nil {
		res.Docker.Swarm = state.SwarmInactive
	}

	list, err := o.Docker.ForeignContainers(ctx)
	if err != nil {
		return nil, err
	}
	slices.SortFunc(list, func(a, b guardapi.ForeignContainerSummary) int {
		return strings.Compare(firstName(a.Names), firstName(b.Names))
	})
	if len(list) > state.MaxHostContainers {
		list, res.Truncated = list[:state.MaxHostContainers], true
	}
	values := state.HostInspectionValues{}
	images := map[string]*docker.ImageDefaults{}
	netNames := map[string]bool{}
	usedBy := map[string][]string{}
	for _, row := range list {
		c, err := o.Docker.ForeignContainer(ctx, row.ID)
		if errors.Is(err, docker.ErrNotFound) {
			continue // removed meanwhile
		}
		if err != nil {
			return nil, err
		}
		img, ok := images[c.Image]
		if !ok {
			if d, err := o.Docker.ImageDefaults(ctx, c.Image); err == nil {
				img = &d
			}
			images[c.Image] = img
		}
		fc, vals, trunc := project(c, row, img)
		res.Truncated = res.Truncated || trunc
		res.Containers = append(res.Containers, fc)
		if !vals.empty() {
			values[fc.ID] = vals.ForeignContainerValues
		}
		for _, n := range fc.Networks {
			netNames[n.Network] = true
		}
		for _, m := range fc.Mounts {
			if m.Volume != "" && len(usedBy[m.Volume]) < state.MaxHostMounts {
				usedBy[m.Volume] = append(usedBy[m.Volume], fc.Name)
			}
		}
	}

	vols, err := o.Docker.ForeignVolumes(ctx)
	if err != nil {
		return nil, err
	}
	sizes, err := o.Docker.VolumeSizes(ctx)
	if err != nil {
		sizes = nil // sizes are informative; the inspection goes on without them
	}
	slices.SortFunc(vols, func(a, b guardapi.ForeignVolume) int { return strings.Compare(a.Name, b.Name) })
	for _, v := range vols {
		if len(res.Volumes) == state.MaxHostVolumes {
			res.Truncated = true
			break
		}
		if !plain(v.Name, 256) {
			res.Truncated = true
			continue
		}
		size, ok := sizes[v.Name]
		if !ok {
			size = -1
		}
		res.Volumes = append(res.Volumes, state.ForeignVolume{
			Name: v.Name, Driver: state.Shorten(clean(v.Driver), 64), SizeBytes: size, BindsHostPath: v.BindsHostPath,
			Project: text(v.Labels[labelProject], 256), UsedBy: usedBy[v.Name],
		})
	}

	names := make([]string, 0, len(netNames))
	for n := range netNames {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, name := range names {
		if len(res.Networks) == state.MaxHostNetworks {
			res.Truncated = true
			break
		}
		n, err := o.Docker.ForeignNetwork(ctx, name)
		if err != nil {
			continue // launchroom's own, or gone: nothing to describe
		}
		fn := state.ForeignNetwork{Name: name, Driver: state.Shorten(clean(n.Driver), 64), Scope: state.Shorten(clean(n.Scope), 16), Project: text(n.Labels[labelProject], 256)}
		for _, s := range n.Subnets {
			if p, err := netip.ParsePrefix(s); err == nil && len(fn.Subnets) < 8 {
				fn.Subnets = append(fn.Subnets, p.String())
			}
		}
		res.Networks = append(res.Networks, fn)
	}

	box, trunc, err := seal(values, pub, o.Rand)
	if err != nil {
		return nil, err
	}
	res.Sealed, res.Truncated = box, res.Truncated || trunc
	res.InspectedAt = o.Now().UTC()
	// Counts only: never a name, label or value (R53).
	o.Log.Info("host inspection", "containers", len(res.Containers), "volumes", len(res.Volumes), "networks", len(res.Networks), "truncated", res.Truncated)
	return res, nil
}

// containerValues are one container's sealed values while collecting.
type containerValues struct{ state.ForeignContainerValues }

func (v containerValues) empty() bool {
	return len(v.Env) == 0 && len(v.Labels) == 0 && len(v.Cmd) == 0 && len(v.Entrypoint) == 0
}

func project(c guardapi.ForeignContainer, row guardapi.ForeignContainerSummary, img *docker.ImageDefaults) (state.ForeignContainer, containerValues, bool) {
	var vals containerValues
	trunc := false
	fc := state.ForeignContainer{
		ID: c.ID, Name: text(strings.TrimPrefix(c.Name, "/"), 512), Image: text(c.Config.Image, 512),
		State: text(c.State.Status, 32), ExitCode: c.State.ExitCode,
		WorkingDir: text(c.Config.WorkingDir, 1024), User: text(c.Config.User, 64),
		NetworkMode: text(c.HostConfig.NetworkMode, 256), RestartPolicy: text(c.HostConfig.RestartPolicy.Name, 32),
		MemoryBytes: max(c.HostConfig.Memory, 0), NanoCPUs: max(c.HostConfig.NanoCpus, 0),
		Healthcheck: c.Config.Healthcheck != nil && !c.Config.Healthcheck.Disabled,
	}
	if fc.Name == "" {
		fc.Name = c.ID[:12]
	}
	if fc.State == "" {
		fc.State = text(row.State, 32)
	}
	if state.IsImageID(c.Image) {
		fc.ImageID = c.Image
	} else if state.IsImageID(row.ImageID) {
		fc.ImageID = row.ImageID
	}
	if t, err := time.Parse(time.RFC3339Nano, c.Created); err == nil {
		fc.Created = t.UTC()
	} else {
		fc.Created = time.Unix(row.Created, 0).UTC()
	}
	fc.StartedAt, fc.FinishedAt = when(c.State.StartedAt), when(c.State.FinishedAt)

	var imageEnv map[string]string
	if img != nil {
		for _, d := range img.RepoDigests {
			if len(fc.ImageDigests) < 8 && plain(d, 512) {
				fc.ImageDigests = append(fc.ImageDigests, d)
			}
		}
		imageEnv = envMap(img.Env)
	}

	// Variables: only those the image doesn't set to the same value.
	env := map[string]string{}
	for _, kv := range c.Config.Env {
		k, v, _ := strings.Cut(kv, "=")
		if d, ok := imageEnv[k]; ok && d == v {
			continue
		}
		if !state.ValidForeignEnvName(k) || len(v) > state.MaxHostEnvValue || len(env) == state.MaxHostEnvPerContainer {
			trunc = true
			continue
		}
		env[k] = v
	}
	if len(env) > 0 {
		vals.Env = env
		for k := range env {
			fc.EnvKeys = append(fc.EnvKeys, k)
		}
		sort.Strings(fc.EnvKeys)
	}

	// Labels: secret-looking or oversized ones are sealed.
	keys := make([]string, 0, len(c.Config.Labels))
	for k := range c.Config.Labels {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		v := c.Config.Labels[k]
		if !plain(k, 256) || len(fc.Labels)+len(fc.SealedLabels) == state.MaxHostLabels {
			trunc = true
			continue
		}
		if SecretLabel(k) || len(v) > state.MaxHostLabelValue || !plainOrEmpty(v) {
			if vals.Labels == nil {
				vals.Labels = map[string]string{}
			}
			vals.Labels[k] = v
			fc.SealedLabels = append(fc.SealedLabels, k)
			continue
		}
		if fc.Labels == nil {
			fc.Labels = map[string]string{}
		}
		fc.Labels[k] = v
	}
	if p := text(c.Config.Labels[labelProject], 256); p != "" {
		fc.Compose = &state.ForeignCompose{Project: p, Service: text(c.Config.Labels[labelService], 256), OneOff: strings.EqualFold(c.Config.Labels[labelOneOff], "true")}
		fc.Compose.DependsOn = dependsOn(c.Config.Labels[labelDependsOn])
	} else if s := text(c.Config.Labels[labelStack], 256); s != "" {
		svc := strings.TrimPrefix(c.Config.Labels[labelSwarmSvc], s+"_")
		fc.Compose = &state.ForeignCompose{Project: s, Service: text(svc, 256), Stack: true}
	}

	// Command and entrypoint: sealed when they differ from the image's.
	if img == nil || !slices.Equal(c.Config.Cmd, img.Cmd) || !slices.Equal(c.Config.Entrypoint, img.Entrypoint) {
		if size(c.Config.Cmd)+size(c.Config.Entrypoint) <= state.MaxHostEnvValue {
			vals.Cmd, vals.Entrypoint = slices.Clone(c.Config.Cmd), slices.Clone(c.Config.Entrypoint)
			fc.CustomCommand = len(vals.Cmd) > 0 || len(vals.Entrypoint) > 0
		} else {
			trunc = true
		}
	}

	exposed := make([]string, 0, len(c.Config.ExposedPorts))
	for p := range c.Config.ExposedPorts {
		if portKey(p) {
			exposed = append(exposed, p)
		}
	}
	sort.Strings(exposed)
	if len(exposed) > state.MaxHostPorts {
		exposed, trunc = exposed[:state.MaxHostPorts], true
	}
	fc.ExposedPorts = exposed
	fc.Ports = ports(c.HostConfig.PortBindings)
	for _, m := range c.Mounts {
		if len(fc.Mounts) == state.MaxHostMounts {
			trunc = true
			break
		}
		fm := state.ForeignMount{Type: text(m.Type, 16), Destination: text(m.Destination, 1024), ReadOnly: !m.RW}
		switch m.Type {
		case "volume":
			fm.Volume = text(m.Name, 256)
		case "bind":
			fm.Source = text(m.Source, 1024)
		}
		if fm.Type == "" || fm.Destination == "" {
			continue
		}
		fc.Mounts = append(fc.Mounts, fm)
	}
	netKeys := make([]string, 0, len(c.Networks))
	for n := range c.Networks {
		netKeys = append(netKeys, n)
	}
	sort.Strings(netKeys)
	for _, n := range netKeys {
		if len(fc.Networks) == 16 || !plain(n, 256) {
			trunc = true
			continue
		}
		e := c.Networks[n]
		link := state.ForeignNetLink{Network: n}
		if a, err := netip.ParseAddr(e.IPAddress); err == nil && a.Is4() {
			link.IPv4 = a.String()
		}
		seen := map[string]bool{}
		for _, a := range slices.Concat(e.Aliases, e.DNSNames) {
			if !seen[a] && plain(a, 256) && len(link.Aliases) < state.MaxHostAliases && a != c.ID[:12] {
				seen[a] = true
				link.Aliases = append(link.Aliases, a)
			}
		}
		fc.Networks = append(fc.Networks, link)
	}
	fc.Flags = flags(c)
	return fc, vals, trunc
}

// SecretLabel reports whether a label's value is sealed instead of sent
// in clear: Traefik basic and digest auth users, and any key that names a
// password, secret, token or key.
func SecretLabel(k string) bool {
	l := strings.ToLower(k)
	if strings.Contains(l, ".basicauth.users") || strings.Contains(l, ".digestauth.users") {
		return true
	}
	for _, w := range []string{"password", "passwd", "secret", "token", "apikey", "api_key", "api-key", "credential", "private"} {
		if strings.Contains(l, w) {
			return true
		}
	}
	// "key" as a word of the label, not "monkey" or "keycloak".
	for _, part := range strings.FieldsFunc(l, func(r rune) bool { return r == '.' || r == '_' || r == '-' || r == '/' }) {
		if part == "key" {
			return true
		}
	}
	return false
}

func flags(c guardapi.ForeignContainer) []state.ForeignFlag {
	var out []state.ForeignFlag
	add := func(cond bool, f state.ForeignFlag) {
		if cond && !slices.Contains(out, f) {
			out = append(out, f)
		}
	}
	for _, m := range c.Mounts {
		add(m.Type == "bind" && strings.HasSuffix(m.Source, "/docker.sock"), state.FlagSocketMount)
	}
	add(c.HostConfig.Privileged, state.FlagPrivileged)
	add(c.HostConfig.NetworkMode == "host", state.FlagHostNetwork)
	add(c.HostConfig.PidMode == "host", state.FlagHostPID)
	add(c.HostConfig.IpcMode == "host", state.FlagHostIPC)
	add(c.HostConfig.Devices > 0, state.FlagDevices)
	add(len(c.HostConfig.CapAdd) > 0, state.FlagCapAdd)
	return out
}

func ports(b map[string][]guardapi.ForeignPortBinding) []state.ForeignPort {
	var out []state.ForeignPort
	keys := make([]string, 0, len(b))
	for k := range b {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		num, proto, _ := strings.Cut(k, "/")
		p, err := strconv.Atoi(num)
		if proto == "" {
			proto = "tcp"
		}
		if err != nil || p < 1 || p > 65535 || (proto != "tcp" && proto != "udp" && proto != "sctp") {
			continue
		}
		for _, hb := range b[k] {
			if len(out) == state.MaxHostPorts {
				return out
			}
			hp, _ := strconv.Atoi(hb.HostPort)
			fp := state.ForeignPort{ContainerPort: p, Protocol: proto, HostPort: min(max(hp, 0), 65535)}
			if a, err := netip.ParseAddr(hb.HostIP); err == nil {
				fp.HostIP = a.String()
			}
			out = append(out, fp)
		}
	}
	return out
}

func portKey(k string) bool {
	num, proto, _ := strings.Cut(k, "/")
	p, err := strconv.Atoi(num)
	return err == nil && p >= 1 && p <= 65535 && (proto == "tcp" || proto == "udp" || proto == "sctp")
}

// dependsOn parses compose's depends_on label ("db:service_started:false,cache:…").
func dependsOn(v string) []string {
	var out []string
	for _, part := range strings.Split(v, ",") {
		name, _, _ := strings.Cut(strings.TrimSpace(part), ":")
		if plain(name, 256) && !slices.Contains(out, name) && len(out) < 32 {
			out = append(out, name)
		}
	}
	return out
}

func envMap(env []string) map[string]string {
	m := make(map[string]string, len(env))
	for _, kv := range env {
		k, v, _ := strings.Cut(kv, "=")
		m[k] = v
	}
	return m
}

func when(s string) *time.Time {
	t, err := time.Parse(time.RFC3339Nano, s)
	if err != nil || t.Year() < 2000 {
		return nil
	}
	u := t.UTC()
	return &u
}

func firstName(names []string) string {
	if len(names) == 0 {
		return ""
	}
	return names[0]
}

func size(v []string) int {
	n := 0
	for _, s := range v {
		n += len(s)
	}
	return n
}

// plain: non-empty printable UTF-8 of at most n bytes.
func plain(s string, n int) bool {
	return s != "" && len(s) <= n && plainOrEmpty(s)
}

func plainOrEmpty(s string) bool {
	if !utf8.ValidString(s) {
		return false
	}
	for _, r := range s {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	return true
}

// text keeps s when it is plain text of at most n bytes, else "".
func text(s string, n int) string {
	if s == "" || !plain(s, n) {
		return ""
	}
	return s
}

func clean(s string) string { return text(s, 256) }

// seal encrypts the values to pub; values that don't fit are dropped
// from the end (by container) and reported as truncated.
func seal(values state.HostInspectionValues, pub *ecdh.PublicKey, r io.Reader) (state.SealedBox, bool, error) {
	plaintext, err := json.Marshal(values)
	if err != nil {
		return "", false, err
	}
	trunc := false
	if len(plaintext) > state.MaxHostSealedPlain {
		ids := make([]string, 0, len(values))
		for id := range values {
			ids = append(ids, id)
		}
		sort.Strings(ids)
		for len(plaintext) > state.MaxHostSealedPlain && len(ids) > 0 {
			delete(values, ids[len(ids)-1])
			ids = ids[:len(ids)-1]
			clear(plaintext)
			if plaintext, err = json.Marshal(values); err != nil {
				return "", false, err
			}
		}
		trunc = true
	}
	defer clear(plaintext)
	box, err := sealed.Seal(plaintext, pub, r)
	return box, trunc, err
}
