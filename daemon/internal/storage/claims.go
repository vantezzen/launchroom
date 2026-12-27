package storage

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// ---- Storages several servers reach: one file per server (docs/03 §14) ----
//
// Two servers that change the marker at the same time lose an entry. So on a
// storage others may reach, a server writes only its own file: the folders it
// made and the volumes it uses (claims). Before a start it writes its claim,
// then reads everybody else's: of two servers that start at the same moment
// at least one sees the other.

// takeoverWait is how long a database waits before its first start on
// another server's data, so that a server that is on after all sees the
// claim and has time to stop.
const takeoverWait = 150 * time.Second

// shared: other servers may reach the storage, or it can't be told.
func shared(s state.StorageSpec) bool {
	return hostmounts.Sharing(s.Filesystem) != state.SharingOneServer
}

// ownCopy is what launchroomd keeps of its own file in its data folder: for a
// file that got lost while it was written, and to give claims back on a
// storage that isn't declared any more.
type ownCopy struct {
	Spec state.StorageSpec       `json:"spec"`
	File state.StorageServerFile `json:"file"`
	// Waited are the takeovers whose wait is over, by volume name.
	Waited map[string]int64 `json:"waited,omitempty"`
}

func (m *Manager) copyDir() string { return filepath.Join(m.o.Dir, "storage-files") }

func (m *Manager) copyPath(id state.StorageID) string {
	return filepath.Join(m.copyDir(), strings.ToLower(string(id))+".json")
}

func (m *Manager) loadCopy(id state.StorageID) *ownCopy {
	b, err := os.ReadFile(m.copyPath(id))
	if err != nil {
		if !errors.Is(err, fs.ErrNotExist) {
			m.o.Log.Warn("the copy of this server's file can't be read", "storage", id, "err", err)
		}
		return nil
	}
	var c ownCopy
	if json.Unmarshal(b, &c) != nil || c.File.Validate() != nil || c.File.Server != m.o.Server || c.Spec.ID != id || c.File.Storage != id {
		m.o.Log.Warn("the copy of this server's file is damaged", "storage", id)
		return nil
	}
	return &c
}

func (m *Manager) saveCopy(c *ownCopy) error {
	b, err := json.Marshal(c)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(m.copyDir(), 0o700); err != nil {
		return err
	}
	return atomicfile.Write(m.copyPath(c.Spec.ID), b, 0o600)
}

// readServers sorts a probe's server files into e. It needs Manager.mu. local
// is this server's own copy; it stands in for a file that is lost.
func (e *entry) readServers(self state.ServerID, spec state.StorageSpec, p *storagevol.Probe, local *ownCopy) {
	e.files, e.broken, e.ownLost = map[state.ServerID]*state.StorageServerFile{}, nil, false
	known := map[state.StorageMarkerVolume]bool{}
	e.known = nil
	add := func(vols []state.StorageMarkerVolume) {
		for _, v := range vols {
			if !known[v] {
				known[v] = true
				e.known = append(e.known, v)
			}
		}
	}
	if e.marker != nil {
		add(e.marker.Volumes)
	}
	own := names.StorageServerFile(self)
	for _, f := range p.Servers {
		switch {
		case f.File == nil && f.Name != own:
			e.broken = append(e.broken, f.Name)
		case f.File == nil:
		case f.File.Storage != spec.ID:
			// From before the storage was taken over by this launchroom: its
			// folders are still known, its claims mean nothing any more.
			add(f.File.Volumes)
		default:
			add(f.File.Volumes)
			e.files[f.File.Server] = f.File
		}
	}
	if e.files[self] == nil && local != nil {
		add(local.File.Volumes)
		e.files[self], e.ownLost = &local.File, true
	}
}

// claimsOf are the claims of all servers, this one's first.
func (e *entry) claimsOf(self state.ServerID) []state.StorageClaim {
	var out []state.StorageClaim
	servers := slices.Sorted(maps.Keys(e.files))
	slices.SortStableFunc(servers, func(a, b state.ServerID) int {
		switch self {
		case a:
			return -1
		case b:
			return 1
		}
		return 0
	})
	for _, s := range servers {
		if s == self && e.ownLost {
			continue // not on the storage at the moment
		}
		for _, c := range e.files[s].Claims {
			if len(out) == state.MaxStorageFolders {
				return out
			}
			out = append(out, state.StorageClaim{Name: c.Name, Server: s, Mode: c.Mode, Epoch: c.Epoch})
		}
	}
	return out
}

func claimOn(f *state.StorageServerFile, name string) *state.StorageFileClaim {
	if f == nil {
		return nil
	}
	for i := range f.Claims {
		if string(f.Claims[i].Name) == name {
			return &f.Claims[i]
		}
	}
	return nil
}

func sameClaim(have *state.StorageFileClaim, v state.VolumeSpec) bool {
	return have != nil && have.Volume == v.ID && have.Mode == v.Claim.Mode && have.Epoch == v.Claim.Epoch && have.TakeoverFrom == v.Claim.TakeoverFrom
}

// verdict is what the other servers' claims say about a start.
type verdict struct {
	// by has a claim that is in the way.
	by state.ServerID
	// after is the server whose older claim this one takes over.
	after state.ServerID
}

// decide compares this server's claim on a volume with every other one.
func decide(self state.ServerID, name string, mine *state.VolumeClaim, files map[state.ServerID]*state.StorageServerFile, gone []state.ServerID) (v verdict) {
	for _, server := range slices.Sorted(maps.Keys(files)) {
		other := claimOn(files[server], name)
		switch {
		case server == self || other == nil || slices.Contains(gone, server):
		case mine.Mode == state.ClaimShared && other.Mode == state.ClaimShared:
		case mine.Mode == state.ClaimExclusive && mine.TakeoverFrom == server && other.Epoch < mine.Epoch:
			v.after = server
		default:
			return verdict{by: server}
		}
	}
	return v
}

// usedElsewhere is why a volume's files may change although nothing on this
// server uses them: another server's claim, of whatever mode, or a file that
// can't be read ("" for neither). It needs Manager.mu and a fresh look.
func (m *Manager) usedElsewhere(e *entry, name string, gone []state.ServerID) string {
	// Only a take-over a person confirmed passes over another claim.
	mine := &state.VolumeClaim{Mode: state.ClaimExclusive}
	if ns := m.nodeState(); ns != nil {
		for _, v := range ns.Volumes {
			if string(v.Name) == name && v.Claim != nil && v.Claim.Mode == state.ClaimExclusive {
				mine = v.Claim
			}
		}
	}
	if f := e.unreadable(gone); f != "" {
		return "another server's file on the storage can't be read: " + f
	}
	if by := decide(m.o.Server, name, mine, e.files, gone).by; by != "" {
		return "another server still uses this data (" + string(by) + ")"
	}
	return ""
}

// unreadable is a file of a server that isn't gone and that can't be used.
func (e *entry) unreadable(gone []state.ServerID) string {
	for _, f := range e.broken {
		if !slices.ContainsFunc(gone, func(id state.ServerID) bool { return names.StorageServerFile(id) == f }) {
			return f
		}
	}
	return ""
}

// ErrUsedElsewhere means that another server uses the volume.
var ErrUsedElsewhere = errors.New("the volume is in use on another server")

// AtRest looks at the storage now and refuses while another server uses the
// volume (backup.Storages). Containers of this server are the caller's part.
func (m *Manager) AtRest(ctx context.Context, v docker.Volume) error {
	if v.Storage() == "" {
		return nil
	}
	e, unlock, err := m.lock(ctx, v.Storage())
	if err != nil {
		return err
	}
	defer unlock()
	gone := m.goneServers()
	m.mu.Lock()
	defer m.mu.Unlock()
	if why := m.usedElsewhere(e, v.Name, gone); why != "" {
		return fmt.Errorf("%w: %s", ErrUsedElsewhere, why)
	}
	return nil
}

// blocked says from the last look why another server's claim stops a start
// (nil: none does). It needs Manager.mu.
func (m *Manager) blocked(e *entry, v state.VolumeSpec, gone []state.ServerID) *NotReadyError {
	if v.Claim == nil || e.probe == nil {
		return nil
	}
	if v.Claim.Mode == state.ClaimExclusive {
		if f := e.unreadable(gone); f != "" {
			return notReady(&e.spec, state.StorageMismatch, "another server's file on it can't be read: "+f)
		}
	}
	d := decide(m.o.Server, string(v.Name), v.Claim, e.files, gone)
	refuse := func(by state.ServerID, msg string) *NotReadyError {
		return &NotReadyError{Storage: e.spec.ID, State: state.StorageReady, Code: state.FailureStorageClaimed, Message: msg, ClaimedBy: by}
	}
	switch {
	case d.by != "":
		return refuse(d.by, fmt.Sprintf("waiting: another server still uses this data (%s)", d.by))
	case d.after != "" && v.Claim.Database:
		if since, started := e.takeover[string(v.Name)]; started && since.epoch == v.Claim.Epoch && !since.over && m.o.Now().Sub(since.at) < takeoverWait {
			return refuse(d.after, fmt.Sprintf("waiting to make sure the other server has stopped (%s)", d.after))
		}
	}
	return nil
}

// takeover is the wait of a database before it starts on another server's data.
type takeover struct {
	epoch int64
	at    time.Time
	over  bool
}

// claim makes sure this server may start on the volume: it writes its claim,
// looks at the storage again and reads the others'. A claim that is refused
// is taken back, unless a container of this server still runs on the volume.
func (m *Manager) claim(ctx context.Context, v state.VolumeSpec) error {
	e, unlock, err := m.lock(ctx, v.Storage)
	if err != nil {
		return err
	}
	defer unlock()
	name := string(v.Name)
	look := func() (refused *NotReadyError, have bool) {
		gone := m.goneServers()
		m.mu.Lock()
		defer m.mu.Unlock()
		return m.blocked(e, v, gone), !e.ownLost && sameClaim(claimOn(e.files[m.o.Server], name), v)
	}
	refused, have := look()
	if refused == nil && !have {
		if err := m.writeOwn(ctx, e, "", func(f *state.StorageServerFile) { setClaim(f, v) }); err != nil {
			return err
		}
		refused, _ = look()
	}
	if refused == nil {
		refused = m.takeoverStarted(e, v)
	}
	if refused == nil {
		return nil
	}
	if refused.waitsForTakeover {
		return refused // the claim is what tells the other server
	}
	running, err := m.inUse(ctx, name, true)
	if err != nil {
		return err
	}
	if !running {
		if err := m.dropClaim(ctx, e, name); err != nil {
			m.o.Log.Warn("a claim wasn't taken back", "storage", v.Storage, "volume", name, "err", err)
		}
	}
	return refused
}

// takeoverStarted starts the wait of a database, or says that it is over.
func (m *Manager) takeoverStarted(e *entry, v state.VolumeSpec) *NotReadyError {
	name, gone := string(v.Name), m.goneServers()
	m.mu.Lock()
	defer m.mu.Unlock()
	if !v.Claim.Database || decide(m.o.Server, name, v.Claim, e.files, gone).after == "" {
		return nil
	}
	t, ok := e.takeover[name]
	if !ok || t.epoch != v.Claim.Epoch {
		t = takeover{epoch: v.Claim.Epoch, at: m.o.Now()}
	}
	if !t.over && m.o.Now().Sub(t.at) >= takeoverWait {
		t.over = true
		if e.local != nil {
			c := *e.local
			c.Waited = maps.Clone(c.Waited)
			if c.Waited == nil {
				c.Waited = map[string]int64{}
			}
			c.Waited[name] = t.epoch
			if err := m.saveCopy(&c); err != nil {
				m.o.Log.Warn("the end of a wait wasn't saved", "storage", v.Storage, "err", err)
			}
			e.local = &c
		}
	}
	if e.takeover == nil {
		e.takeover = map[string]takeover{}
	}
	e.takeover[name] = t
	if t.over {
		return nil
	}
	r := m.blocked(e, v, gone)
	if r != nil {
		r.waitsForTakeover = true
	}
	return r
}

func setClaim(f *state.StorageServerFile, v state.VolumeSpec) {
	unclaim(f, string(v.Name))
	f.Claims = append(f.Claims, state.StorageFileClaim{Volume: v.ID, Name: v.Name, Mode: v.Claim.Mode, Epoch: v.Claim.Epoch, TakeoverFrom: v.Claim.TakeoverFrom})
}

func unclaim(f *state.StorageServerFile, name string) {
	f.Claims = slices.DeleteFunc(f.Claims, func(c state.StorageFileClaim) bool { return string(c.Name) == name })
}

func (m *Manager) dropClaim(ctx context.Context, e *entry, name string) error {
	m.mu.Lock()
	have := claimOn(e.files[m.o.Server], name) != nil
	m.mu.Unlock()
	if !have {
		return nil
	}
	return m.writeOwn(ctx, e, "", func(f *state.StorageServerFile) { unclaim(f, name) })
}

// writeOwn changes this server's file, together with a new folder if one is
// named. The caller holds e.op and has just checked the storage.
func (m *Manager) writeOwn(ctx context.Context, e *entry, folder string, change func(*state.StorageServerFile)) error {
	m.mu.Lock()
	spec := e.spec
	next := state.StorageServerFile{Version: state.StorageServerFileVersion, Storage: spec.ID, Server: m.o.Server}
	if have := e.files[m.o.Server]; have != nil {
		next.Volumes, next.Claims = slices.Clone(have.Volumes), slices.Clone(have.Claims)
	}
	m.mu.Unlock()
	change(&next)
	if err := next.Validate(); err != nil {
		return fmt.Errorf("this server's file on the storage: %w", err)
	}
	if err := m.put(ctx, e, folder, nil, &next); err != nil {
		return err
	}
	// Only now: a copy that is ahead of the storage would name folders that
	// were never made.
	m.mu.Lock()
	c := &ownCopy{Spec: spec, File: next}
	if e.local != nil {
		c.Waited = maps.Clone(e.local.Waited)
		maps.DeleteFunc(c.Waited, func(n string, _ int64) bool { return claimOn(&next, n) == nil })
	}
	e.local = c
	m.mu.Unlock()
	return m.saveCopy(c)
}

func sameFile(a, b *state.StorageServerFile) bool {
	return a != nil && b != nil && a.Version == b.Version && a.Storage == b.Storage && a.Server == b.Server && slices.Equal(a.Volumes, b.Volumes) && slices.Equal(a.Claims, b.Claims)
}

func (m *Manager) goneServers() []state.ServerID {
	if ns := m.nodeState(); ns != nil {
		return ns.GoneServers
	}
	return nil
}

// inUse: a container of this server refers to the volume, stopped ones and
// helpers included. running: a service runs on it.
func (m *Manager) inUse(ctx context.Context, name string, running bool) (bool, error) {
	cs, err := m.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return false, err
	}
	return slices.ContainsFunc(docker.VolumeUsers(cs, name), func(c docker.Container) bool { return !running || c.Running() && c.Labels[names.LabelHelper] == "" }), nil
}

// ---- the watch tick ----

// settleClaims brings this server's files in line with what runs and what is
// declared. It never stops anything. The channels close once the work it
// started beside the loop is done.
func (m *Manager) settleClaims(ctx context.Context, ns *state.NodeState) (remote []<-chan struct{}) {
	for _, spec := range ns.Storages {
		if !spec.Remote() {
			m.settle(ctx, ns, spec)
		}
	}
	// Claims on storages that left the desired state are given back as well.
	files, _ := os.ReadDir(m.copyDir())
	for _, f := range files {
		id := state.StorageID("sto_" + strings.ToUpper(strings.TrimPrefix(strings.TrimSuffix(f.Name(), ".json"), "sto_")))
		if id.Validate() != nil || ns.Storage(id) != nil {
			continue
		}
		c := m.loadCopy(id)
		if c == nil {
			continue
		}
		if len(c.File.Claims) == 0 {
			_ = os.Remove(m.copyPath(id))
			continue
		}
		e := m.entry(c.Spec)
		m.mu.Lock()
		due := e.at.IsZero() || m.o.Now().Sub(e.at) >= probeEvery
		m.mu.Unlock()
		if due {
			remote = append(remote, m.beside(e, "check", func() {
				m.Check(ctx, c.Spec)
				m.settle(ctx, ns, c.Spec)
			}))
		}
	}
	return remote
}

func (m *Manager) settle(ctx context.Context, ns *state.NodeState, spec state.StorageSpec) {
	e := m.entry(spec)
	m.mu.Lock()
	ready, own, lost := e.state == state.StorageReady, e.files[m.o.Server], e.ownLost
	m.mu.Unlock()
	if !ready {
		return
	}
	declared := map[string]state.VolumeSpec{}
	for _, v := range ns.Volumes {
		if v.Storage == spec.ID {
			declared[string(v.Name)] = v
		}
	}
	var write []state.VolumeSpec
	var drop []string
	for name, v := range declared {
		if v.Claim == nil || sameClaim(claimOn(own, name), v) {
			continue
		}
		// It runs since before claims existed, or since an older epoch.
		if used, err := m.inUse(ctx, name, true); err == nil && used {
			write = append(write, v)
		}
	}
	if own != nil {
		for _, c := range own.Claims {
			if _, ok := declared[string(c.Name)]; ok && !m.isTaken(e, c.Name) {
				continue
			}
			if used, err := m.inUse(ctx, string(c.Name), false); err == nil && !used {
				drop = append(drop, string(c.Name))
			}
		}
	}
	// Every server has its file from the start, so the others open one they
	// know instead of depending on a listing their kernel may have cached.
	join := shared(spec) && own == nil
	if len(write) == 0 && len(drop) == 0 && !lost && !join {
		return
	}
	e.op.Lock()
	defer e.op.Unlock()
	done := m.mounting(spec.Kind)
	st := m.checkLocked(ctx, e)
	done()
	if st != state.StorageReady || ctx.Err() != nil {
		return
	}
	// The desired state may have changed while this waited.
	if now := m.nodeState(); now != nil {
		drop = slices.DeleteFunc(drop, func(n string) bool {
			return !m.isTaken(e, state.HostName(n)) && slices.ContainsFunc(now.Volumes, func(v state.VolumeSpec) bool { return string(v.Name) == n && v.Storage == spec.ID })
		})
	}
	err := m.writeOwn(ctx, e, "", func(f *state.StorageServerFile) {
		for _, v := range write {
			setClaim(f, v)
		}
		for _, n := range drop {
			unclaim(f, n)
		}
	})
	if err != nil {
		m.o.Log.Warn("this server's file on a storage wasn't written", "storage", spec.ID, "err", err)
		return
	}
	m.o.OnChange()
}

// claimsWaiting are the declared volumes another server's claim stops.
func (m *Manager) claimsWaiting(ns *state.NodeState) map[string]bool {
	out := map[string]bool{}
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, v := range ns.Volumes {
		if e := m.entries[v.Storage]; e != nil && v.Claim != nil && m.blocked(e, v, ns.GoneServers) != nil {
			out[string(v.Name)] = true
		}
	}
	return out
}
