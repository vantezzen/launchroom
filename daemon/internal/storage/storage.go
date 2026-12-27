// Package storage looks after the server's storages (D170,
// docs/notes/2026-12-storage/contract.md): it checks that the disk or
// network share a service's data is on is really there, sets storages up,
// keeps their folders and marker, moves volumes between them, and reports
// what the server has.
//
// The rules everything here follows: refuse when in doubt, never create the
// folder of a volume again that was there before, and never delete data
// unless the NodeState or a task names it.
package storage

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	pollEvery      = 5 * time.Second
	probeEvery     = 5 * time.Minute
	retryEvery     = 30 * time.Second
	probeTimeout   = 20 * time.Second
	freshFor       = 30 * time.Second
	measureEvery   = 30 * time.Minute
	sweepEvery     = time.Minute
	measureShare   = 50 // measuring takes at most 1/50 of the time
	emptyTimeout   = 6 * time.Hour
	measureTimeout = 2 * time.Hour
	declaredEvery  = 2 * time.Second
	deleteWait     = 2 * time.Minute // for a copy that is being stopped
	udevWait       = 20 * time.Second
	uploadTimeout  = time.Minute
	// remoteWait is how long the watch loop waits for the remote storages.
	remoteWait      = 3 * time.Second
	minPartition    = 256 << 20
	foundRetryEvery = 5 * time.Minute
)

// Host is what the manager reads from the server.
type Host interface {
	Table() (hostmounts.Table, error)
	Disks() ([]hostmounts.Disk, error)
	// Idle is hostmounts.Host.Idle with the current table.
	Idle(dev state.DeviceNumber) (hostmounts.Disk, error)
	// Swaps are the swap devices and files.
	Swaps() ([]string, error)
}

// ProcHost is the Host of a running launchroomd (pid: host).
type ProcHost struct {
	DataRoot func() string
	// LoopDisks limits the disks to loop disks with their file in this
	// folder ("" = all disks). A fake server sees the disks of the machine it
	// runs on, and those are nobody's to format.
	LoopDisks string
}

// Table implements Host.
func (h ProcHost) Table() (hostmounts.Table, error) { return hostmounts.Read(hostmounts.HostTable) }

// Disks implements Host.
func (h ProcHost) Disks() ([]hostmounts.Disk, error) {
	all, err := hostmounts.Disks(hostmounts.SysRoot)
	if h.LoopDisks == "" {
		return all, err
	}
	return slices.DeleteFunc(all, func(d hostmounts.Disk) bool { return !loopIn(hostmounts.SysRoot, d.Name, h.LoopDisks) }), err
}

func loopIn(sysRoot, name, folder string) bool {
	b, err := os.ReadFile(filepath.Join(sysRoot, "block", name, "loop/backing_file")) //nolint:gosec // sysfs
	return err == nil && filepath.Dir(strings.TrimSpace(string(b))) == folder
}

// Idle implements Host.
func (h ProcHost) Idle(dev state.DeviceNumber) (hostmounts.Disk, error) {
	t, err := h.Table()
	if err != nil {
		return hostmounts.Disk{}, err
	}
	if h.LoopDisks != "" {
		disks, err := h.Disks()
		if err != nil {
			return hostmounts.Disk{}, err
		}
		if !slices.ContainsFunc(disks, func(d hostmounts.Disk) bool { return d.Device == dev }) {
			return hostmounts.Disk{}, hostmounts.ErrNoDevice
		}
	}
	return hostmounts.Host{Table: t, DataRoot: h.DataRoot()}.Idle(dev)
}

// Swaps implements Host.
func (h ProcHost) Swaps() ([]string, error) { return hostmounts.Swaps("/proc/swaps") }

// Options configures a Manager.
type Options struct {
	Docker docker.Client
	Tools  Tools
	Host   Host
	Server state.ServerID
	// DataRoot is Docker's data folder on the server.
	DataRoot func() string
	// Dir is launchroomd's data folder (fences and unfinished formats).
	Dir string
	// NodeState is the current verified desired state.
	NodeState func() *state.NodeState
	// OnChange is called when the report changed, OnReady when a storage
	// became ready (services may be waiting for it).
	OnChange, OnReady func()
	// LoopDisks also offers loop devices (development and tests).
	LoopDisks bool
	// Around are the addresses and networks of this server that no network
	// storage may lead to, Resolve asks for a name's addresses, NFSNull
	// whether an NFS server answers there, and Firewall applies the rules
	// that keep apps away from Manager.Blocked and says that they hold.
	Around   func() (Around, error)
	Resolve  func(ctx context.Context, host string) ([]netip.Addr, error)
	NFSNull  func(ctx context.Context, at netip.AddrPort) error
	Firewall func(ctx context.Context) error
	Clock    Clock
	Now      func() time.Time
	Log      *slog.Logger
}

// Manager owns the storages of this server.
type Manager struct {
	o Options

	mu      sync.Mutex
	entries map[state.StorageID]*entry
	found   []state.FoundStorage
	// working are the volumes being deleted or used for one piece of work.
	working map[string]bool
	// deleted are the names whose deletion was requested. Names are never
	// used twice, so a copy that comes late may not make one of them again.
	deleted map[string]bool
	// writing counts the helpers writing into a volume, measuring is the one
	// sizing it: writing comes first and ends that one, because a volume that
	// is written to may have no other container.
	writing   map[string]int
	measuring map[string]*measurement
	// seen remembers what identify and the read-only probe said about disks
	// and mounts that aren't storages, by what they are.
	seen map[string]seenDisk
	// nearby is the signature of the last tick's disks and mounts.
	nearby string
	// leaving: volumes of storages that were released are still in use.
	leaving bool
	// waiting are the volumes another server's claim stopped at the last tick.
	waiting map[string]bool
	// held are the claims this server last had for databases (takeover.go).
	held map[state.HostName]held

	// scan keeps the identify helper, which holds a disk exclusively, apart
	// from everything that mounts one.
	scan sync.Mutex
	// copying is taken by the one copy or speed test a server runs at a time.
	copying chan struct{}
	poke    chan struct{}
	// jobs is the work beside the watch loop.
	jobs sync.WaitGroup
}

// entry is one declared storage (or one being set up).
type entry struct {
	// op serializes checks and changes of the storage.
	op sync.Mutex

	// Below: guarded by Manager.mu.
	// busy: a check or a measurement of a remote storage runs beside the
	// watch loop, by its kind of work. pinned: a setup works with another
	// spec than the declared one.
	busy   map[string]bool
	pinned bool
	net    place // kind nfs
	// before are the addresses of the spec a setup put aside.
	before  []netip.AddrPort
	spec    state.StorageSpec
	state   state.StorageState
	since   time.Time
	message string
	probe   *storagevol.Probe
	marker  *state.StorageMarker
	twins   []state.DeviceNumber
	moved   *state.StorageMove
	// known are the volumes with a folder according to the marker and every
	// server's file, files the servers' files that can be used, broken the
	// names of the others. ownLost: files holds launchroomd's copy of this
	// server's file, because the storage doesn't have it.
	known    []state.StorageMarkerVolume
	files    map[state.ServerID]*state.StorageServerFile
	broken   []string
	ownLost  bool
	local    *ownCopy
	takeover map[string]takeover
	// taken are other servers' claims that name this one as their source.
	taken  map[state.HostName]suspicion
	at     time.Time // the last check
	total  *int64
	free   *int64
	sizes  map[string]storagevol.Size
	sized  time.Time // when the sizes were measured
	nextAt time.Time // when they are measured again
}

// New returns a Manager. Nothing is checked before Run or the first use.
func New(o Options) *Manager {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Clock == nil {
		o.Clock = systemClock{}
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Around == nil {
		o.Around = Interfaces
	}
	if o.Resolve == nil {
		o.Resolve = Lookup
	}
	if o.NFSNull == nil {
		o.NFSNull = nfsNull
	}
	if o.Firewall == nil {
		o.Firewall = func(context.Context) error { return errors.New("no firewall is wired") }
	}
	for _, f := range []*func(){&o.OnChange, &o.OnReady} {
		if *f == nil {
			*f = func() {}
		}
	}
	return &Manager{
		o: o, entries: map[state.StorageID]*entry{}, working: map[string]bool{}, deleted: map[string]bool{}, writing: map[string]int{}, measuring: map[string]*measurement{}, seen: map[string]seenDisk{},
		copying: make(chan struct{}, 1), poke: make(chan struct{}, 1),
	}
}

// NotReadyError says why a service can't use its storage now.
type NotReadyError struct {
	Storage state.StorageID
	State   state.StorageState // "" while it wasn't checked yet
	Code    state.WorkloadFailureCode
	Message string
	// ClaimedBy is the other server, with storage_claimed.
	ClaimedBy state.ServerID
	// waitsForTakeover: the claim holds, only the wait isn't over.
	waitsForTakeover bool
}

func (e *NotReadyError) Error() string { return e.Message }

func notReady(spec *state.StorageSpec, st state.StorageState, msg string) *NotReadyError {
	e := &NotReadyError{Storage: spec.ID, State: st, Code: state.FailureStorageMissing}
	disk, gone := "disk", "it isn't connected to this server"
	if spec.Kind == state.StorageNFS {
		disk, gone = "network storage", "it doesn't answer"
	}
	why := ""
	switch st {
	case state.StorageMissing:
		why = gone
	case state.StorageMismatch:
		e.Code, why = state.FailureStorageMismatch, "something else is in its place"
	case state.StorageReadOnly:
		why = "it can't be written"
	case state.StorageError:
		why = "it couldn't be checked"
	case state.StorageReady:
	default:
		why = "it is still being checked"
	}
	e.Message = "waiting for its " + disk
	if why != "" {
		e.Message += ": " + why
	}
	if msg != "" {
		e.Message += " (" + msg + ")"
	}
	return e
}

func undeclared(id state.StorageID) *NotReadyError {
	return notReady(&state.StorageSpec{ID: id}, state.StorageMissing, "it isn't declared")
}

func (m *Manager) entry(spec state.StorageSpec) *entry {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.entryLocked(spec)
}

func (m *Manager) entryLocked(spec state.StorageSpec) *entry {
	e := m.entries[spec.ID]
	if e == nil {
		e = &entry{spec: spec}
		m.entries[spec.ID] = e
	}
	if e.spec != spec && !e.pinned {
		// Another disk under the same id: nothing known about it holds.
		e.spec, e.state, e.probe, e.marker, e.twins, e.moved, e.at, e.sizes = spec, "", nil, nil, nil, nil, time.Time{}, nil
		e.known, e.files, e.broken, e.ownLost, e.local, e.takeover, e.taken = nil, nil, nil, false, nil, nil, nil
	}
	return e
}

func (m *Manager) nodeState() *state.NodeState {
	if m.o.NodeState == nil {
		return nil
	}
	return m.o.NodeState()
}

func (m *Manager) declared(id state.StorageID) (state.StorageSpec, bool) {
	ns := m.nodeState()
	if ns == nil {
		return state.StorageSpec{}, false
	}
	if s := ns.Storage(id); s != nil {
		return *s, true
	}
	return state.StorageSpec{}, false
}

// Gate says from the last check why a volume can't be used (nil: it can, or
// it isn't on a storage). It does no I/O.
func (m *Manager) Gate(ns *state.NodeState, v state.VolumeSpec) *NotReadyError {
	if v.Storage == "" {
		return nil
	}
	spec := ns.Storage(v.Storage)
	if spec == nil {
		return undeclared(v.Storage)
	}
	e := m.entry(*spec)
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.working[string(v.Name)] {
		return notReady(spec, state.StorageReady, "this volume is being deleted")
	}
	if err := e.gate(string(v.Name)); err != nil {
		return err
	}
	if err := m.blocked(e, v, ns.GoneServers); err != nil {
		return err
	}
	return nil
}

// gate needs Manager.mu. The folder check only holds for a volume launchroom
// put on the storage before: a new one has none yet.
func (e *entry) gate(name string) *NotReadyError {
	if e.state != state.StorageReady {
		return notReady(&e.spec, e.state, e.message)
	}
	if e.knows(name) && !hasFolder(e.probe, name) {
		return folderGone(e.spec.ID)
	}
	return nil
}

func folderGone(id state.StorageID) *NotReadyError {
	return &NotReadyError{
		Storage: id, State: state.StorageReady, Code: state.FailureStorageMismatch,
		Message: "the folder of this volume isn't on the disk; launchroom doesn't create an empty one in its place",
	}
}

// knows: a server of this launchroom made a folder for the volume.
func (e *entry) knows(name string) bool {
	return slices.ContainsFunc(e.known, func(v state.StorageMarkerVolume) bool { return string(v.Name) == name })
}

func hasFolder(p *storagevol.Probe, name string) bool {
	return p != nil && slices.ContainsFunc(p.Folders, func(f storagevol.Folder) bool { return f.Name == name })
}

func emptyFolder(p *storagevol.Probe, name string) bool {
	return p != nil && slices.ContainsFunc(p.Folders, func(f storagevol.Folder) bool { return f.Name == name && f.Empty })
}

// Ready checks right before a container starts on the volume: it looks at
// the disk again unless that just happened. A volume with a claim is claimed.
func (m *Manager) Ready(ctx context.Context, v state.VolumeSpec) error {
	if v.Storage == "" {
		return nil
	}
	spec, ok := m.declared(v.Storage)
	if !ok {
		return undeclared(v.Storage)
	}
	e := m.entry(spec)
	key := ""
	if spec.Kind == state.StorageDisk {
		key = m.signature()
	}
	m.mu.Lock()
	// A disk that just came could be a copy of this one.
	fresh := e.state == state.StorageReady && m.o.Now().Sub(e.at) < freshFor && (key == "" || key == m.nearby)
	m.mu.Unlock()
	if v.Claim != nil {
		if err := m.claim(ctx, v); err != nil {
			return err
		}
	} else if !fresh || m.answers(ctx, v.Storage) != nil {
		m.Check(ctx, spec)
	}
	if err := m.usable(e, v); err != nil {
		return err
	}
	return m.renew(ctx, e, string(v.Name))
}

func (m *Manager) usable(e *entry, v state.VolumeSpec) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	if err := e.gate(string(v.Name)); err != nil {
		return err
	}
	if !hasFolder(e.probe, string(v.Name)) {
		return folderGone(v.Storage)
	}
	return nil
}

// Free is the free space of a storage as last measured.
func (m *Manager) Free(id state.StorageID) (int64, bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	e := m.entries[id]
	if e == nil || e.free == nil || e.state != state.StorageReady {
		return 0, false
	}
	return *e.free, true
}

// ---- checking a storage ----

// Check looks at a declared storage now and records its state.
func (m *Manager) Check(ctx context.Context, spec state.StorageSpec) state.StorageState {
	e := m.entry(spec)
	e.op.Lock()
	defer e.op.Unlock()
	defer m.mounting(spec.Kind)()
	return m.checkLocked(ctx, e)
}

// mounting takes m.scan for a disk. A share is no disk the identify helper
// could hold, and one that doesn't answer must not hold up the others.
func (m *Manager) mounting(k state.StorageKind) (done func()) {
	if k != state.StorageDisk {
		return func() {}
	}
	m.scan.Lock()
	return m.scan.Unlock
}

// checkLocked needs e.op and, for a disk, m.scan.
func (m *Manager) checkLocked(ctx context.Context, e *entry) state.StorageState {
	m.mu.Lock()
	spec := e.spec
	m.mu.Unlock()
	l := m.look(ctx, e, spec)
	p, st, msg := l.probe, l.state, l.msg
	if ctx.Err() != nil {
		return st // stopped from outside: that says nothing about the disk
	}
	var marker *state.StorageMarker
	if p != nil {
		marker, _ = p.ReadMarker()
		if st == state.StorageReady {
			st, msg = judgeMarker(p, marker, spec, m.o.Server)
		}
	}
	m.mu.Lock()
	if e.spec == spec {
		e.twins, e.moved = l.twins, l.moved
	}
	m.mu.Unlock()
	if spec.Kind == state.StorageNFS && (st == state.StorageReady || st == state.StorageReadOnly) {
		m.arrived(e, l.at)
	}
	m.record(e, spec, p, marker, st, msg)
	if m.judgeTakeovers(e) {
		m.o.OnReady() // a pass removes the container
	}
	return st
}

func judgeMarker(p *storagevol.Probe, marker *state.StorageMarker, spec state.StorageSpec, self state.ServerID) (state.StorageState, string) {
	switch {
	case p.NewerMarker():
		return state.StorageMismatch, "a newer launchroom wrote its marker; update this server"
	case marker == nil && p.Marker != "":
		return state.StorageMismatch, "its marker can't be read"
	case marker == nil:
		return state.StorageMismatch, "it has no launchroom marker"
	case marker.Installation != spec.Installation:
		return state.StorageMismatch, "it belongs to another launchroom"
	case marker.Storage != spec.ID:
		return state.StorageMismatch, "it is another storage of this launchroom"
	case marker.Server != "" && marker.Server != self && !shared(spec):
		return state.StorageMismatch, "it belongs to another server now"
	case p.ReadOnly:
		return state.StorageReadOnly, "it is mounted read-only, often after disk errors"
	}
	return state.StorageReady, ""
}

func (m *Manager) record(e *entry, spec state.StorageSpec, p *storagevol.Probe, marker *state.StorageMarker, st state.StorageState, msg string) {
	now := m.o.Now()
	m.mu.Lock()
	local := e.local
	m.mu.Unlock()
	if local == nil && p != nil {
		local = m.loadCopy(spec.ID)
	}
	m.mu.Lock()
	if e.spec != spec {
		m.mu.Unlock()
		return
	}
	was, wasMsg := e.state, e.message
	e.at, e.message = now, state.Clip(msg, 1024)
	if e.state != st {
		e.state, e.since = st, now
	}
	if p != nil {
		e.probe, e.marker = p, marker
		e.total, e.free = &p.TotalBytes, &p.FreeBytes
	}
	changed := was != st || wasMsg != e.message
	if p != nil {
		before := e.claimsOf(m.o.Server)
		if e.local == nil && local != nil {
			e.local, e.takeover = local, map[string]takeover{}
			for n, epoch := range local.Waited {
				e.takeover[n] = takeover{epoch: epoch, over: true}
			}
		}
		e.readServers(m.o.Server, spec, p, e.local)
		if !changed && !slices.Equal(before, e.claimsOf(m.o.Server)) {
			m.mu.Unlock()
			m.o.OnChange()
			return
		}
	}
	m.mu.Unlock()
	if !changed {
		return
	}
	if st == state.StorageReady {
		m.o.Log.Info("storage is ready", "storage", spec.ID)
		m.o.OnReady()
	} else {
		m.o.Log.Warn("storage is not ready", "storage", spec.ID, "state", st, "message", msg)
	}
	m.o.OnChange()
}

// looked is what one look at a storage said. at and trouble are set for kind nfs.
type looked struct {
	probe   *storagevol.Probe
	state   state.StorageState
	msg     string
	at      netip.Addr
	trouble *trouble
	// twins are copies of the disk on this server.
	twins []state.DeviceNumber
	moved *state.StorageMove
}

// look probes the storage without judging its marker.
func (m *Manager) look(ctx context.Context, e *entry, spec state.StorageSpec) looked {
	const (
		noTable = "the server's mount table can't be read"
		twoOf   = "two disks on this server are copies of each other; detach one of them"
	)
	t, err := m.o.Host.Table()
	if err != nil {
		return looked{state: state.StorageError, msg: noTable}
	}
	if spec.Kind == state.StorageMount {
		if _, err := t.CheckMountPoint(spec.MountPoint, m.o.DataRoot()); err != nil {
			if errors.Is(err, hostmounts.ErrNotMounted) {
				return looked{state: state.StorageMissing, msg: "nothing is mounted at " + string(spec.MountPoint)}
			}
			return looked{state: state.StorageMismatch, msg: err.Error()}
		}
	}
	if spec.Remote() {
		hung, err := m.hangs(ctx, spec.ID)
		if err != nil {
			return looked{state: state.StorageError, msg: "Docker doesn't answer"}
		}
		if hung {
			return looked{state: state.StorageMissing, msg: "an earlier look at it still waits for an answer", trouble: unreachable()}
		}
	}
	var at netip.Addr
	if spec.Kind == state.StorageNFS {
		var wrong *trouble
		if at, wrong = m.locate(ctx, e, spec); wrong != nil {
			return looked{state: wrong.state, msg: wrong.msg, trouble: wrong}
		}
	}
	p, err := m.probe(ctx, spec, storagevol.ShapeAt(&spec, at))
	if err != nil {
		l := m.probeFailed(e, spec, at, err)
		// xfs refuses the copy of a disk that is mounted.
		if spec.Kind == state.StorageDisk && ctx.Err() == nil {
			if twins, err := m.twins(ctx, t, spec, nil); err == nil && len(twins) > 1 {
				return looked{state: state.StorageMismatch, msg: twoOf, twins: twins}
			}
		}
		return l
	}
	if t, err = m.o.Host.Table(); err != nil {
		return looked{state: state.StorageError, msg: noTable}
	}
	if st, msg := judgeFilesystem(p, spec, t, m.o.DataRoot()); st != "" {
		return looked{probe: p, state: st, msg: msg, at: at}
	}
	if spec.Kind == state.StorageDisk {
		twins, err := m.twins(ctx, t, spec, p)
		if err != nil {
			return looked{probe: p, state: state.StorageError, msg: "the server's disks can't be listed"}
		}
		if len(twins) > 0 {
			return looked{probe: p, state: state.StorageMismatch, msg: twoOf, twins: twins}
		}
	}
	return looked{probe: p, state: state.StorageReady, at: at}
}

func (m *Manager) probeFailed(e *entry, spec state.StorageSpec, at netip.Addr, err error) looked {
	st, msg := probeState(err), state.Shorten(err.Error(), 512)
	var moved *state.StorageMove
	switch {
	case spec.Kind == state.StorageNFS && docker.StartFailure(err) == state.FailureOther && !errors.Is(err, context.DeadlineExceeded):
		// Not a mount error: Docker or the tools image, and worth telling.
	case spec.Kind == state.StorageNFS:
		m.o.Log.Info("network storage can't be mounted", "storage", spec.ID, "address", at, "err", err)
		wrong := unreachable()
		wrong.address = at
		if !errors.Is(err, context.DeadlineExceeded) {
			wrong.refusal = mountRefusal(err)
		} else if old := m.addressOf(e); old.IsValid() && old != at {
			// It answered the NULL call and the mount hangs all the same: the
			// kernel recognizes the NFS server and sends the new mount over
			// its connection to the old address, which is dead.
			wrong.msg = "it moved from " + old.String() + " to " + at.String() + ", and this server still waits for the old address. " +
				"Give the storage its old address back, or restart the server"
			moved = &state.StorageMove{From: state.StorageAddress(old.String()), To: state.StorageAddress(at.String())}
		}
		switch wrong.refusal {
		case state.SetupDenied:
			wrong.msg = "it doesn't let this server use the folder"
		case state.SetupVersion:
			wrong.msg = "it doesn't offer NFS " + string(spec.NFSVersion)
		}
		return looked{state: wrong.state, msg: wrong.msg, at: at, trouble: wrong, moved: moved}
	case st == state.StorageMissing && spec.Kind == state.StorageDisk:
		m.o.Log.Info("storage can't be mounted", "storage", spec.ID, "err", err)
		msg = "the disk isn't connected to this server"
	}
	return looked{state: st, msg: msg}
}

func judgeFilesystem(p *storagevol.Probe, spec state.StorageSpec, t hostmounts.Table, root string) (state.StorageState, string) {
	if use := t.SystemUse(p.Device, root); use != "" {
		return state.StorageMismatch, "it is also the server's own filesystem (" + use + ")"
	}
	if p.Filesystem != spec.Filesystem {
		return state.StorageMismatch, fmt.Sprintf("it is %s, not %s", p.Filesystem, spec.Filesystem)
	}
	if spec.Kind == state.StorageDisk && p.UUID != "" && p.UUID != spec.UUID {
		return state.StorageMismatch, "it is another disk"
	}
	if spec.Kind == state.StorageMount {
		if h, err := t.CheckMountPoint(spec.MountPoint, root); err != nil || h.Device != p.Device {
			return state.StorageError, "its mount changed while it was checked"
		}
	}
	return "", ""
}

func probeState(err error) state.StorageState {
	switch {
	case errors.Is(err, context.DeadlineExceeded):
		return state.StorageError
	case docker.StartFailure(err) == state.FailureStorageMissing && !strings.Contains(err.Error(), "wrong fs type"):
		return state.StorageMissing
	}
	return state.StorageError
}

func (m *Manager) probe(ctx context.Context, spec state.StorageSpec, shape storagevol.Shape) (*storagevol.Probe, error) {
	if err := m.wholeVolume(ctx, spec, shape); err != nil {
		return nil, err
	}
	// The time limit is for the disk, not for downloading the image.
	if r, ok := m.o.Tools.(interface{ Prepare(context.Context) error }); ok {
		if err := r.Prepare(ctx); err != nil {
			return nil, err
		}
	}
	ctx, cancel := context.WithTimeout(ctx, probeTimeout)
	defer cancel()
	l, err := m.o.Tools.Run(ctx, storagevol.Helper{Storage: spec.ID, Command: storagevol.Command{Verb: storagevol.VerbProbe}}, nil)
	if ctx.Err() != nil && errors.Is(ctx.Err(), context.DeadlineExceeded) {
		return nil, fmt.Errorf("it didn't answer within %s: %w", probeTimeout, context.DeadlineExceeded)
	}
	if err != nil {
		return nil, err
	}
	if l.Probe == nil {
		return nil, storagevol.ErrNoResult
	}
	return l.Probe, nil
}

// wholeVolume makes sure the volume that stands for the storage has the
// options of its spec. It holds no data itself.
func (m *Manager) wholeVolume(ctx context.Context, spec state.StorageSpec, shape storagevol.Shape) error {
	name, opts := names.StorageVolume(spec.ID), shape.Options()
	v, ok, err := m.volume(ctx, name)
	if err != nil {
		return err
	}
	if ok && maps.Equal(v.Options, opts) && v.Storage() == spec.ID {
		return nil
	}
	if ok {
		if err := m.o.Docker.RemoveVolume(ctx, name); err != nil && !errors.Is(err, docker.ErrNotFound) {
			return err
		}
	}
	labels := docker.ManagedLabels(string(m.o.Server))
	labels[names.LabelStorage] = string(spec.ID)
	return m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels, Options: opts})
}

func (m *Manager) volume(ctx context.Context, name string) (docker.Volume, bool, error) {
	vols, err := m.o.Docker.ListVolumes(ctx)
	if err != nil {
		return docker.Volume{}, false, err
	}
	for _, v := range vols {
		if v.Name == name {
			return v, true, nil
		}
	}
	return docker.Volume{}, false, nil
}

// lock takes a declared storage for a change and checks it now.
func (m *Manager) lock(ctx context.Context, id state.StorageID) (*entry, func(), error) {
	spec, ok := m.declared(id)
	if !ok {
		return nil, nil, undeclared(id)
	}
	e := m.entry(spec)
	e.op.Lock()
	done := m.mounting(spec.Kind)
	st := m.checkLocked(ctx, e)
	done()
	if err := ctx.Err(); err != nil {
		e.op.Unlock()
		return nil, nil, err
	}
	if st != state.StorageReady {
		m.mu.Lock()
		err := notReady(&e.spec, st, e.message)
		m.mu.Unlock()
		e.op.Unlock()
		return nil, nil, err
	}
	return e, e.op.Unlock, nil
}
