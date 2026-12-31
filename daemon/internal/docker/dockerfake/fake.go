// Package dockerfake is an in-memory docker.Client for unit tests. It
// enforces the same ownership rules as the real Engine (managed labels,
// generated names) and records every mutating call.
package dockerfake

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"maps"
	"net/netip"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Fake is an in-memory Docker daemon.
type Fake struct {
	ServerID string

	mu         sync.Mutex
	containers map[string]*entry
	networks   map[string]*docker.Network
	volumes    map[string]*docker.Volume
	images     map[string]bool
	nextIP     map[string]netip.Addr
	calls      []string
	pid        int

	// PullErr makes PullImage fail for a reference.
	PullErr map[string]error
	// CreateErr makes CreateContainer fail for a container name.
	CreateErr map[string]error
	// FilesErr fails CreateContainer for this container name as if writing
	// its config files failed (the real engine removes the container then).
	FilesErr map[string]error
	// ExitOnStart makes a container exit immediately with this code when started.
	ExitOnStart map[string]int
	// Unbound names containers whose published ports Docker did not bind on
	// start (the mesh address was missing).
	Unbound map[string]bool
	// Logs are returned by StreamLogs per container id.
	Logs map[string][]docker.LogLine
	// Now is the clock (default time.Now).
	Now     func() time.Time
	isolate func(context.Context) error

	// OnPull runs at the start of every PullImage (without the lock), e.g. to
	// report progress through docker.ReportPullProgress.
	OnPull func(ctx context.Context, ref string)
	// OnCreate observes every successful CreateContainer (called with the lock held).
	OnCreate func(docker.ContainerCreate)
	// Stats are returned by ContainerStats per container id (missing: an error).
	Stats map[string]docker.ContainerStats
	// Own are launchroom's own compose containers (stats from Stats by id).
	Own []docker.OwnContainer
	// ImageLabels are an image's own labels, merged into the labels of
	// containers created from it (like Docker).
	ImageLabels map[string]map[string]string
	// Images are image configs returned by ImageConfig (missing: empty config).
	Images map[string]docker.ImageConfig
	// Arch is the host architecture Info reports ("": unknown).
	Arch string
	// StartErr makes StartContainer fail for a container name (the container
	// stays created with State.Error set, like Docker).
	StartErr map[string]error

	// Before runs before a start, stop, remove or inspect of a container
	// (without the lock); an error is the call's answer. It may block, like
	// Docker does while a network storage doesn't answer.
	Before func(ctx context.Context, op, id string) error
	// NoAnswer are the containers ListContainers says nothing more about, by id.
	NoAnswer map[string]bool

	waiters map[string][]chan docker.ExitResult
	roots   map[string]*VolumeRoot
}

type entry struct {
	c      docker.Container
	create docker.ContainerCreate
}

var _ docker.Client = (*Fake)(nil)

// New returns an empty fake daemon for serverID.
func New(serverID string) *Fake {
	return &Fake{
		ServerID:    serverID,
		containers:  map[string]*entry{},
		networks:    map[string]*docker.Network{},
		volumes:     map[string]*docker.Volume{},
		images:      map[string]bool{},
		nextIP:      map[string]netip.Addr{},
		PullErr:     map[string]error{},
		CreateErr:   map[string]error{},
		ExitOnStart: map[string]int{},
		Logs:        map[string][]docker.LogLine{},
		Stats:       map[string]docker.ContainerStats{},
		Images:      map[string]docker.ImageConfig{},
		StartErr:    map[string]error{},
		waiters:     map[string][]chan docker.ExitResult{},
		pid:         1000,
	}
}

func (f *Fake) now() time.Time {
	if f.Now != nil {
		return f.Now()
	}
	return time.Now()
}

func (f *Fake) record(format string, args ...any) {
	f.calls = append(f.calls, fmt.Sprintf(format, args...))
}

// Calls returns and clears the recorded mutating calls ("create lr-…", "start lr-…", …).
func (f *Fake) Calls() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := f.calls
	f.calls = nil
	return out
}

func newID() string {
	b := make([]byte, 32)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// AddImage marks an image as present locally.
func (f *Fake) AddImage(ref string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.images[ref] = true
}

// AddUnmanagedContainer adds a container that the daemon must never touch.
func (f *Fake) AddUnmanagedContainer(name string, labels map[string]string) string {
	f.mu.Lock()
	defer f.mu.Unlock()
	id := newID()
	f.containers[id] = &entry{c: docker.Container{ID: id, Name: name, Labels: labels, State: docker.StateRunning}}
	return id
}

// Create returns the create spec of a container by name, if it exists.
func (f *Fake) Create(name string) (docker.ContainerCreate, bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, e := range f.containers {
		if e.c.Name == name {
			return e.create, true
		}
	}
	return docker.ContainerCreate{}, false
}

// SetState changes a container's observed state (simulating crashes).
func (f *Fake) SetState(id, state string, exitCode int) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if e, ok := f.containers[id]; ok {
		e.c.State, e.c.ExitCode = docker.ContainerState(state), exitCode
	}
}

// Update changes a container's observed state in place (restart counts,
// OOM kills, Docker's restarting state).
func (f *Fake) Update(id string, fn func(c *docker.Container)) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if e, ok := f.containers[id]; ok {
		fn(&e.c)
	}
}

func (f *Fake) owned(labels map[string]string) bool { return docker.IsManaged(labels, f.ServerID) }

func (f *Fake) before(ctx context.Context, op, id string) error {
	if f.Before == nil {
		return nil
	}
	return f.Before(ctx, op, id)
}

func (f *Fake) get(id string) (*entry, error) {
	e, ok := f.containers[id]
	if !ok {
		return nil, fmt.Errorf("container %s: %w", id, docker.ErrNotFound)
	}
	if !f.owned(e.c.Labels) {
		return nil, fmt.Errorf("container %s: %w", e.c.Name, docker.ErrNotManaged)
	}
	return e, nil
}

func clone(c docker.Container) docker.Container {
	c.Labels = maps.Clone(c.Labels)
	c.Networks = maps.Clone(c.Networks)
	c.Volumes = slices.Clone(c.Volumes)
	c.HostPorts = slices.Clone(c.HostPorts)
	return c
}

var _ docker.StatsOps = (*Fake)(nil)

// ContainerStats implements docker.StatsOps.
func (f *Fake) ContainerStats(_ context.Context, id string) (docker.ContainerStats, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if _, err := f.get(id); err != nil {
		return docker.ContainerStats{}, err
	}
	s, ok := f.Stats[id]
	if !ok {
		return docker.ContainerStats{}, fmt.Errorf("container %s: no stats", id)
	}
	return s, nil
}

var _ docker.OwnOps = (*Fake)(nil)

// OwnContainers implements docker.OwnOps.
func (f *Fake) OwnContainers(context.Context) ([]docker.OwnContainer, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return slices.Clone(f.Own), nil
}

// OwnContainerStats implements docker.OwnOps.
func (f *Fake) OwnContainerStats(_ context.Context, c docker.OwnContainer) (docker.ContainerStats, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	s, ok := f.Stats[c.ID]
	if !ok {
		return docker.ContainerStats{}, fmt.Errorf("container %s: no stats", c.ID)
	}
	return s, nil
}

// SetStats sets the stats returned for a container.
func (f *Fake) SetStats(id string, s docker.ContainerStats) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.Stats[id] = s
}

// Info implements docker.Client.
func (f *Fake) Info(context.Context) (docker.EngineInfo, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return docker.EngineInfo{Version: "29.0.0-fake", CPUs: 4, MemoryMB: 8192, OSType: "linux", Architecture: f.Arch}, nil
}

var (
	_ docker.ExitOps  = (*Fake)(nil)
	_ docker.ImageOps = (*Fake)(nil)
)

// WaitNextExit implements docker.ExitOps: it returns at the container's
// next exit (Exit, StopContainer, ExitOnStart).
func (f *Fake) WaitNextExit(ctx context.Context, id string) (docker.ExitResult, error) {
	f.mu.Lock()
	if _, err := f.get(id); err != nil {
		f.mu.Unlock()
		return docker.ExitResult{}, err
	}
	ch := make(chan docker.ExitResult, 1)
	f.waiters[id] = append(f.waiters[id], ch)
	f.mu.Unlock()
	select {
	case res, ok := <-ch:
		if !ok {
			return docker.ExitResult{}, fmt.Errorf("container %s removed: %w", id, docker.ErrNotFound)
		}
		return res, nil
	case <-ctx.Done():
		f.mu.Lock()
		f.waiters[id] = slices.DeleteFunc(f.waiters[id], func(c chan docker.ExitResult) bool { return c == ch })
		f.mu.Unlock()
		return docker.ExitResult{}, ctx.Err()
	}
}

// Waiting reports how many exit waits are pending for a container.
func (f *Fake) Waiting(id string) int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return len(f.waiters[id])
}

// exitedLocked wakes the exit waiters of a container (f.mu held).
func (f *Fake) exitedLocked(id string, code int) {
	for _, ch := range f.waiters[id] {
		ch <- docker.ExitResult{Code: code}
	}
	delete(f.waiters, id)
}

// Exit simulates the container's process exiting: with restarting set,
// Docker's restart policy is about to start it again (state restarting,
// restart count incremented by Restarted).
func (f *Fake) Exit(id string, code int, oom, restarting bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	e, ok := f.containers[id]
	if !ok {
		return
	}
	e.c.State, e.c.Pid, e.c.ExitCode, e.c.OOMKilled, e.c.FinishedAt = docker.StateExited, 0, code, oom, f.now().UTC()
	if restarting {
		e.c.State = docker.StateRestarting
	}
	f.exitedLocked(id, code)
}

// Restarted simulates Docker's restart policy starting an exited container again.
func (f *Fake) Restarted(id string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	e, ok := f.containers[id]
	if !ok {
		return
	}
	f.pid++
	e.c.State, e.c.Pid, e.c.StartedAt, e.c.ExitCode, e.c.OOMKilled = docker.StateRunning, f.pid, f.now().UTC(), 0, false
	e.c.RestartCount++
}

// ImageConfig implements docker.ImageOps.
func (f *Fake) ImageConfig(_ context.Context, ref string) (docker.ImageConfig, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if !f.images[ref] {
		return docker.ImageConfig{}, fmt.Errorf("no such image %s: %w", ref, docker.ErrNotFound)
	}
	return f.Images[ref], nil
}

// ListContainers implements docker.Client.
func (f *Fake) ListContainers(_ context.Context, labels map[string]string) ([]docker.Container, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []docker.Container
	for _, e := range f.containers {
		if !f.owned(e.c.Labels) {
			continue
		}
		match := true
		for k, v := range labels {
			if e.c.Labels[k] != v {
				match = false
			}
		}
		if match {
			c := clone(e.c)
			for _, name := range c.Volumes {
				if v := f.volumes[name]; v != nil {
					s, err := storagevol.ParseOptions(v.Options)
					c.Remote = c.Remote || err == nil && s.Kind != state.StorageDisk
				}
			}
			if f.NoAnswer[c.ID] {
				c = docker.Container{ID: c.ID, Name: c.Name, Image: c.Image, Labels: c.Labels, State: c.State, Created: c.Created, Networks: c.Networks, Volumes: c.Volumes, Remote: true, NoAnswer: true}
			}
			out = append(out, c)
		}
	}
	slices.SortFunc(out, func(a, b docker.Container) int { return strings.Compare(a.Name, b.Name) })
	return out, nil
}

// InspectContainer implements docker.Client.
func (f *Fake) InspectContainer(ctx context.Context, id string) (docker.Container, error) {
	if err := f.before(ctx, "inspect", id); err != nil {
		return docker.Container{}, err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return docker.Container{}, err
	}
	return clone(e.c), nil
}

// SetIsolation implements docker.Isolator.
func (f *Fake) SetIsolation(check func(ctx context.Context) error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.isolate = check
}

func (f *Fake) isolated(ctx context.Context, networks []string) error {
	f.mu.Lock()
	check := f.isolate
	f.mu.Unlock()
	return docker.CheckIsolation(ctx, check, networks...)
}

// CreateContainer implements docker.Client.
func (f *Fake) CreateContainer(ctx context.Context, cc *docker.ContainerCreate) (string, error) {
	if err := f.isolated(ctx, docker.AttachedNetworks(cc)); err != nil {
		return "", err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	if !f.owned(cc.Config.Labels) {
		return "", docker.ErrNotManaged
	}
	if err := f.CreateErr[cc.Name]; err != nil {
		return "", err
	}
	for _, e := range f.containers {
		if e.c.Name == cc.Name {
			return "", fmt.Errorf("conflict: container name %s is in use", cc.Name)
		}
	}
	if err := f.FilesErr[cc.Name]; err != nil && len(cc.Files) > 0 {
		return "", err
	}
	if !f.images[cc.Config.Image] {
		return "", fmt.Errorf("no such image %s: %w", cc.Config.Image, docker.ErrNotFound)
	}
	// Like Docker: every network to attach must exist at create time.
	if cc.Networking != nil {
		for name := range cc.Networking.EndpointsConfig {
			if !f.hasNetwork(name) {
				return "", fmt.Errorf("network %s not found: %w", name, docker.ErrNotFound)
			}
		}
	}
	id := newID()
	labels := maps.Clone(f.ImageLabels[cc.Config.Image])
	if labels == nil {
		labels = map[string]string{}
	}
	maps.Copy(labels, cc.Config.Labels)
	c := docker.Container{ID: id, Name: cc.Name, Image: cc.Config.Image, Labels: labels, State: "created", Networks: map[string]netip.Addr{}, Created: f.now().UTC()}
	if cc.Config.StopTimeout != nil {
		c.StopTimeout = time.Duration(*cc.Config.StopTimeout) * time.Second
	}
	if cc.Networking != nil {
		for name := range cc.Networking.EndpointsConfig {
			c.Networks[name] = f.allocIP(name)
		}
	}
	if cc.HostConfig != nil {
		for _, m := range cc.HostConfig.Mounts {
			if m.Type == mount.TypeVolume {
				c.Volumes = append(c.Volumes, m.Source)
			}
		}
	}
	f.containers[id] = &entry{c: c, create: *cc}
	f.record("create %s", cc.Name)
	if f.OnCreate != nil {
		f.OnCreate(*cc)
	}
	return id, nil
}

func (f *Fake) hasNetwork(name string) bool {
	for _, n := range f.networks {
		if n.Name == name {
			return true
		}
	}
	return false
}

func (f *Fake) allocIP(network string) netip.Addr {
	for _, n := range f.networks {
		if n.Name != network || len(n.Subnets) == 0 {
			continue
		}
		ip, ok := f.nextIP[network]
		if !ok {
			ip = n.Subnets[0].Addr().Next() // .1 is the gateway
		}
		ip = ip.Next()
		f.nextIP[network] = ip
		return ip
	}
	return netip.Addr{}
}

// StartContainer implements docker.Client.
func (f *Fake) StartContainer(ctx context.Context, id string) error {
	if err := f.before(ctx, "start", id); err != nil {
		return err
	}
	f.mu.Lock()
	e, err := f.get(id)
	var nets []string
	if err == nil {
		nets = e.c.NetworkNames()
	}
	f.mu.Unlock()
	if err != nil {
		return err
	}
	if err := f.isolated(ctx, nets); err != nil {
		return err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	if e, err = f.get(id); err != nil {
		return err
	}
	if err := f.StartErr[e.c.Name]; err != nil {
		e.c.Error, e.c.ExitCode = err.Error(), 127
		return err
	}
	f.pid++
	e.c.State, e.c.Pid, e.c.StartedAt, e.c.ExitCode, e.c.Error = "running", f.pid, f.now().UTC(), 0, ""
	e.c.HostPorts = nil
	if hc := e.create.HostConfig; hc != nil && !f.Unbound[e.c.Name] {
		for _, bs := range hc.PortBindings {
			for _, b := range bs {
				if p, err := strconv.ParseUint(b.HostPort, 10, 16); err == nil {
					e.c.HostPorts = append(e.c.HostPorts, netip.AddrPortFrom(b.HostIP, uint16(p)))
				}
			}
		}
	}
	if code, ok := f.ExitOnStart[e.c.Name]; ok {
		e.c.State, e.c.Pid, e.c.ExitCode, e.c.FinishedAt = "exited", 0, code, f.now().UTC()
		f.exitedLocked(id, code)
	}
	f.record("start %s", e.c.Name)
	return nil
}

// StopContainer implements docker.Client.
func (f *Fake) StopContainer(ctx context.Context, id string, grace time.Duration) error {
	if err := f.before(ctx, "stop", id); err != nil {
		return err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return err
	}
	wasRunning := e.c.Running()
	e.c.State, e.c.Pid, e.c.FinishedAt, e.c.HostPorts = "exited", 0, f.now().UTC(), nil
	if wasRunning {
		e.c.ExitCode = 143
		f.exitedLocked(id, 143)
	}
	f.record("stop %s %s", e.c.Name, grace)
	return nil
}

// RemoveContainer implements docker.Client.
func (f *Fake) RemoveContainer(ctx context.Context, id string) error {
	if err := f.before(ctx, "remove", id); err != nil {
		return err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return err
	}
	delete(f.containers, id)
	for _, ch := range f.waiters[id] {
		close(ch)
	}
	delete(f.waiters, id)
	f.record("remove %s", e.c.Name)
	return nil
}

// DamagedLine in Logs is a spot Docker can't read: it returns nothing after it.
const DamagedLine = "\x00"

// StreamLogs implements docker.Client.
func (f *Fake) StreamLogs(ctx context.Context, id string, opts docker.LogsOptions, fn func(docker.LogLine) error) error {
	f.mu.Lock()
	if _, err := f.get(id); err != nil {
		f.mu.Unlock()
		return err
	}
	lines := slices.Clone(f.Logs[id])
	f.mu.Unlock()
	if opts.Tail >= 0 && len(lines) > opts.Tail {
		lines = lines[len(lines)-opts.Tail:]
	}
	for _, l := range lines {
		if l.Text == DamagedLine {
			return nil
		}
		if !opts.Since.IsZero() && l.Time.Before(opts.Since) {
			continue
		}
		if !opts.Until.IsZero() && l.Time.After(opts.Until) {
			continue
		}
		if err := ctx.Err(); err != nil {
			return nil
		}
		if err := fn(l); err != nil {
			return err
		}
	}
	if opts.Follow {
		// Like Docker, a follow ends when the followed process exits.
		ch := make(chan docker.ExitResult, 1)
		f.mu.Lock()
		f.waiters[id] = append(f.waiters[id], ch)
		f.mu.Unlock()
		select {
		case <-ctx.Done():
			f.mu.Lock()
			f.waiters[id] = slices.DeleteFunc(f.waiters[id], func(c chan docker.ExitResult) bool { return c == ch })
			f.mu.Unlock()
		case <-ch:
		}
	}
	return nil
}

// ListNetworks implements docker.Client.
func (f *Fake) ListNetworks(context.Context) ([]docker.Network, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []docker.Network
	for _, n := range f.networks {
		if f.owned(n.Labels) {
			c := *n
			c.Labels = maps.Clone(n.Labels)
			out = append(out, c)
		}
	}
	slices.SortFunc(out, func(a, b docker.Network) int { return strings.Compare(a.Name, b.Name) })
	return out, nil
}

// AddUnmanagedNetwork adds a network that the daemon must never touch.
func (f *Fake) AddUnmanagedNetwork(name string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	id := newID()
	f.networks[id] = &docker.Network{ID: id, Name: name, Labels: map[string]string{}}
}

// CreateNetwork implements docker.Client.
func (f *Fake) CreateNetwork(_ context.Context, n docker.NetworkCreate) (string, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if !f.owned(n.Labels) {
		return "", docker.ErrNotManaged
	}
	for _, x := range f.networks {
		if x.Name == n.Name {
			return "", fmt.Errorf("conflict: network %s already exists", n.Name)
		}
	}
	id := newID()
	f.networks[id] = &docker.Network{ID: id, Name: n.Name, Labels: maps.Clone(n.Labels), Subnets: []netip.Prefix{n.Subnet}}
	f.record("create-network %s %s", n.Name, n.Subnet)
	return id, nil
}

// RemoveNetwork implements docker.Client.
func (f *Fake) RemoveNetwork(_ context.Context, id string) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	n, ok := f.networks[id]
	if !ok {
		return docker.ErrNotFound
	}
	if !f.owned(n.Labels) {
		return docker.ErrNotManaged
	}
	for _, e := range f.containers {
		if _, attached := e.c.Networks[n.Name]; attached {
			return fmt.Errorf("network %s has active endpoints", n.Name)
		}
	}
	delete(f.networks, id)
	f.record("remove-network %s", n.Name)
	return nil
}

// ListVolumes implements docker.Client.
func (f *Fake) ListVolumes(context.Context) ([]docker.Volume, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	var out []docker.Volume
	for _, v := range f.volumes {
		if f.owned(v.Labels) {
			out = append(out, docker.Volume{Name: v.Name, Labels: maps.Clone(v.Labels), Options: maps.Clone(v.Options)})
		}
	}
	slices.SortFunc(out, func(a, b docker.Volume) int { return strings.Compare(a.Name, b.Name) })
	return out, nil
}

// AddUnmanagedVolume adds a volume that the daemon must never adopt.
func (f *Fake) AddUnmanagedVolume(name string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.volumes[name] = &docker.Volume{Name: name, Labels: map[string]string{}}
}

// CreateVolume implements docker.Client.
func (f *Fake) CreateVolume(_ context.Context, v docker.VolumeCreate) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	if !f.owned(v.Labels) {
		return docker.ErrNotManaged
	}
	if x, ok := f.volumes[v.Name]; ok {
		if !f.owned(x.Labels) {
			return docker.ErrNotManaged
		}
		if len(v.Options) > 0 && !maps.Equal(x.Options, v.Options) {
			return fmt.Errorf("volume %s already exists on another disk", v.Name)
		}
		return nil
	}
	f.volumes[v.Name] = &docker.Volume{Name: v.Name, Labels: maps.Clone(v.Labels), Options: maps.Clone(v.Options)}
	f.record("create-volume %s", v.Name)
	return nil
}

// RemoveVolume implements docker.Client (never forced: refuses volumes in use).
func (f *Fake) RemoveVolume(_ context.Context, name string) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	v, ok := f.volumes[name]
	if !ok {
		return fmt.Errorf("volume %s: %w", name, docker.ErrNotFound)
	}
	if !f.owned(v.Labels) {
		return docker.ErrNotManaged
	}
	for _, e := range f.containers {
		if slices.Contains(e.c.Volumes, name) {
			return fmt.Errorf("conflict: volume %s is in use by %s", name, e.c.Name)
		}
	}
	delete(f.volumes, name)
	f.record("remove-volume %s", name)
	return nil
}

// AddVolume adds a volume with the given labels (e.g. a managed volume created by an earlier daemon run).
func (f *Fake) AddVolume(name string, labels map[string]string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.volumes[name] = &docker.Volume{Name: name, Labels: maps.Clone(labels)}
}

// RemoveNetworkByName deletes a network behind the daemon's back (tests of races).
func (f *Fake) RemoveNetworkByName(name string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	for id, n := range f.networks {
		if n.Name == name {
			delete(f.networks, id)
		}
	}
}

// ImagePresent implements docker.Client.
func (f *Fake) ImagePresent(_ context.Context, ref string) (bool, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.images[ref], nil
}

// PullImage implements docker.Client.
func (f *Fake) PullImage(ctx context.Context, ref string) error {
	if f.OnPull != nil {
		f.OnPull(ctx, ref)
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	f.record("pull %s", ref)
	if err := f.PullErr[ref]; err != nil {
		return err
	}
	f.images[ref] = true
	return nil
}

// ---- Volume helpers (docker.VolumeOps) ----

// VolumeRoot is the simulated top folder of a volume.
type VolumeRoot struct {
	UID, GID int
	Mode     int64
	// Files are the names inside it (top level only).
	Files []string
}

var _ docker.VolumeOps = (*Fake)(nil)

// SetVolumeRoot sets a volume's top folder.
func (f *Fake) SetVolumeRoot(name string, root VolumeRoot) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.roots == nil {
		f.roots = map[string]*VolumeRoot{}
	}
	f.roots[name] = &root
}

// VolumeRootOf returns a volume's top folder (zero: root-owned, empty, 0755).
func (f *Fake) VolumeRootOf(name string) VolumeRoot {
	f.mu.Lock()
	defer f.mu.Unlock()
	if r := f.roots[name]; r != nil {
		return *r
	}
	return VolumeRoot{Mode: 0o755}
}

// PauseContainer implements docker.VolumeOps.
func (f *Fake) PauseContainer(_ context.Context, id string) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return err
	}
	e.c.State = docker.StatePaused
	return nil
}

// UnpauseContainer implements docker.VolumeOps.
func (f *Fake) UnpauseContainer(_ context.Context, id string) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return err
	}
	e.c.State = docker.StateRunning
	return nil
}

// helperVolumeLocked is the volume a helper mounts at /data (f.mu held).
func (f *Fake) helperVolumeLocked(id string) (string, error) {
	e, err := f.get(id)
	if err != nil {
		return "", err
	}
	if e.create.HostConfig != nil {
		for _, m := range e.create.HostConfig.Mounts {
			if m.Target == "/data" {
				return m.Source, nil
			}
		}
	}
	return "", fmt.Errorf("container %s mounts nothing at /data", e.c.Name)
}

// StreamFromContainer implements docker.VolumeOps for "/data" of a helper:
// the folder's header and one empty file per name.
func (f *Fake) StreamFromContainer(_ context.Context, id, src string) (io.ReadCloser, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	vol, err := f.helperVolumeLocked(id)
	if err != nil {
		return nil, err
	}
	if src != "/data" {
		return nil, fmt.Errorf("fake: only /data can be read, not %s", src)
	}
	root := VolumeRoot{Mode: 0o755}
	if r := f.roots[vol]; r != nil {
		root = *r
	}
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: "data/", Mode: root.Mode, Uid: root.UID, Gid: root.GID})
	for _, n := range root.Files {
		_ = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: "data/" + n, Mode: 0o644})
	}
	_ = tw.Close()
	return io.NopCloser(&buf), nil
}

// StreamToContainer implements docker.VolumeOps: a "data/" folder entry
// sets the volume's owner and mode, files are added.
func (f *Fake) StreamToContainer(_ context.Context, id, dst string, r io.Reader) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	e, err := f.get(id)
	if err != nil {
		return err
	}
	vol, _ := f.helperVolumeLocked(id)
	tr := tar.NewReader(r)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return err
		}
		f.record("put %s %s%s uid=%d gid=%d", e.c.Name, dst, h.Name, h.Uid, h.Gid)
		if vol == "" || dst != "/" {
			continue
		}
		if f.roots == nil {
			f.roots = map[string]*VolumeRoot{}
		}
		root := f.roots[vol]
		if root == nil {
			root = &VolumeRoot{Mode: 0o755}
			f.roots[vol] = root
		}
		switch {
		case h.Typeflag == tar.TypeDir && strings.TrimSuffix(h.Name, "/") == "data":
			root.UID, root.GID, root.Mode = h.Uid, h.Gid, h.Mode
		case strings.HasPrefix(h.Name, "data/"):
			root.Files = append(root.Files, strings.TrimPrefix(h.Name, "data/"))
		}
	}
	return nil
}

// EnsureHelperImage implements docker.VolumeOps.
func (f *Fake) EnsureHelperImage(context.Context) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.images[names.VolumeHelperImage] = true
	return nil
}
