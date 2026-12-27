package storage

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"os"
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

func (m *Manager) poked() {
	select {
	case m.poke <- struct{}{}:
	default:
	}
}

// NodeStateChanged makes the manager look at newly declared storages now.
func (m *Manager) NodeStateChanged() {
	if ns := m.nodeState(); ns != nil {
		m.mu.Lock()
		for _, d := range ns.DeleteVolumes {
			m.deleted[string(d.Name)] = true
		}
		m.mu.Unlock()
	}
	m.poked()
}

// Run watches the server's mounts and disks until ctx is done.
func (m *Manager) Run(ctx context.Context) {
	m.o.Tools.Sweep(ctx)
	var wg sync.WaitGroup
	defer m.jobs.Wait()
	defer wg.Wait()
	wg.Go(func() { m.measureLoop(ctx) })
	wg.Go(func() { m.sweepLoop(ctx) })
	t := time.NewTicker(pollEvery)
	defer t.Stop()
	last, saved, savedAt := "", "", time.Time{}
	for {
		key := m.signature()
		changed := key != last
		if changed {
			m.mu.Lock()
			m.nearby, m.seen = key, map[string]seenDisk{}
			m.mu.Unlock()
		}
		m.tick(ctx, changed)
		last = key
		saved, savedAt = m.writeStatus(saved, savedAt)
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		case <-m.poke:
			last = "" // look at everything again
		}
	}
}

// sweepLoop: a probe the guard left behind is recognized by its age only, so
// one look at the start isn't enough.
func (m *Manager) sweepLoop(ctx context.Context) {
	t := time.NewTicker(sweepEvery)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			m.o.Tools.SweepProbes(ctx)
		}
	}
}

// signature changes when a mount or a disk came or went.
func (m *Manager) signature() string {
	var b strings.Builder
	if t, err := m.o.Host.Table(); err == nil {
		b.WriteString(t.Key(m.o.DataRoot()))
	}
	disks, _ := m.o.Host.Disks()
	for _, d := range disks {
		if d.Virtual() && !m.o.LoopDisks {
			continue
		}
		fmt.Fprintf(&b, "\n%s %s %d %t", d.Name, d.Device, d.SizeBytes, d.ReadOnly)
		for _, p := range d.Partitions {
			fmt.Fprintf(&b, " %s %d", p.Name, p.SizeBytes)
		}
	}
	return b.String()
}

// tick checks what is due and, after a change, looks for other disks.
func (m *Manager) tick(ctx context.Context, changed bool) {
	ns := m.nodeState()
	if ns == nil {
		return
	}
	var wg sync.WaitGroup
	var remote []<-chan struct{}
	claimed := map[state.StorageID]bool{}
	m.mu.Lock()
	for _, v := range ns.Volumes {
		claimed[v.Storage] = claimed[v.Storage] || m.waiting[string(v.Name)]
	}
	m.mu.Unlock()
	for _, spec := range ns.Storages {
		e := m.entry(spec)
		m.mu.Lock()
		age := m.o.Now().Sub(e.at)
		due := changed || e.at.IsZero() || age >= probeEvery || ((e.state != state.StorageReady || e.net.problem != "" || claimed[spec.ID]) && age >= retryEvery) || m.takeoverDue(ns, e)
		m.mu.Unlock()
		if spec.Remote() {
			remote = append(remote, m.beside(e, "check", func() {
				if due {
					m.Check(ctx, spec)
				}
				m.settle(ctx, ns, spec)
			}))
		} else if due {
			wg.Go(func() { m.Check(ctx, spec) })
		}
	}
	wg.Wait()
	remote = append(remote, m.settleClaims(ctx, ns)...)
	limit := time.After(remoteWait)
	for _, done := range remote {
		select {
		case <-done:
			continue
		case <-limit:
		case <-ctx.Done():
		}
		break
	}
	waiting := m.claimsWaiting(ns)
	m.mu.Lock()
	before := m.waiting
	m.waiting = waiting
	m.mu.Unlock()
	for n := range before {
		if !waiting[n] {
			m.o.OnReady() // nothing stops it any more
			break
		}
	}
	m.mu.Lock()
	leaving := m.leaving
	m.mu.Unlock()
	if changed || leaving || m.foundDue() {
		m.leave(ctx, ns)
		m.lookAround(ctx, ns)
	}
}

// leave removes the volumes of storages that aren't declared any more, the
// storages' own and the services'. They hold no data: the files stay in the
// storage's folders, and its marker still names them. Docker refuses while a
// container uses one; that is tried again until it is gone.
func (m *Manager) leave(ctx context.Context, ns *state.NodeState) {
	vols, err := m.o.Docker.ListVolumes(ctx)
	if err != nil {
		return
	}
	m.mu.Lock()
	keep := map[string]bool{}
	for id, e := range m.entries {
		if ns.Storage(id) != nil || e.at.IsZero() || m.o.Now().Sub(e.at) < setupGrace {
			keep[names.StorageVolume(id)] = true
			continue
		}
		delete(m.entries, id)
		_ = os.Remove(m.placePath(id))
	}
	working := maps.Clone(m.working)
	m.mu.Unlock()
	leaving := false
	for _, v := range vols {
		switch {
		case ns.Storage(v.Storage()) != nil:
			continue
		case names.ReStorageVolume.MatchString(v.Name):
			if keep[v.Name] {
				continue
			}
		case names.ReServiceVolume.MatchString(v.Name):
			// Only one whose options say that its data is on a storage.
			if _, err := storagevol.ParseOptions(v.Options); err != nil || v.Storage() == "" || working[v.Name] ||
				slices.ContainsFunc(ns.Volumes, func(d state.VolumeSpec) bool { return string(d.Name) == v.Name }) {
				continue
			}
		default:
			continue
		}
		rctx, cancel := context.WithTimeout(ctx, removeTimeout)
		err := m.o.Docker.RemoveVolume(rctx, v.Name)
		cancel()
		if err != nil && !errors.Is(err, docker.ErrNotFound) {
			leaving = true
			m.o.Log.Debug("volume of a released storage not removed yet", "volume", v.Name, "err", err)
		}
	}
	m.mu.Lock()
	m.leaving = leaving
	m.mu.Unlock()
}

// ---- other disks and mounts ----

// seenDisk is what one look at a disk or mount said.
type seenDisk struct {
	identity *storagevol.Identity
	probe    *storagevol.Probe
	err      bool
	at       time.Time
}

func (m *Manager) foundDue() bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, s := range m.seen {
		if s.err && m.o.Now().Sub(s.at) >= foundRetryEvery {
			return true
		}
	}
	return false
}

// lookAround lists the disks and mounts that aren't storages of this server.
func (m *Manager) lookAround(ctx context.Context, ns *state.NodeState) {
	t, err := m.o.Host.Table()
	if err != nil {
		return
	}
	disks, err := m.o.Host.Disks()
	if err != nil {
		m.o.Log.Warn("disks", "err", err)
		disks = nil
	}
	swaps, err := m.o.Host.Swaps()
	if err != nil {
		return
	}
	root := m.o.DataRoot()
	copies := m.copies(ctx, t, disks, swaps, root, false)
	m.mu.Lock()
	ownDevice, ownUUID, ownPoint := map[state.DeviceNumber]bool{}, map[state.FilesystemUUID]bool{}, map[string]bool{}
	for _, s := range ns.Storages {
		if s.UUID != "" {
			ownUUID[s.UUID] = true
		}
		ownPoint[string(s.MountPoint)] = true
		if e := m.entries[s.ID]; e != nil && e.probe == nil {
			for _, d := range e.twins {
				copies[d] = true
			}
		} else if e != nil && e.state != state.StorageMissing && (e.state != state.StorageMismatch || len(e.twins) > 0) {
			if s.Kind != state.StorageDisk || !anonymous(e.probe.Device) {
				ownDevice[e.probe.Device] = true
			}
			for _, d := range e.twins {
				copies[d] = true
			}
		}
	}
	m.mu.Unlock()

	var out []state.FoundStorage
	add := func(f state.FoundStorage) {
		if copies[f.Device] {
			f.Blocked = state.BlockDuplicate
		} else if f.UUID != "" && ownUUID[f.UUID] {
			return
		}
		out = append(out, f)
	}
	onDisk := map[state.DeviceNumber]bool{}
	for _, whole := range disks {
		if whole.Virtual() && (!m.o.LoopDisks || !strings.HasPrefix(whole.Name, "loop")) || whole.SizeBytes == 0 {
			continue
		}
		parts := whole.Partitions
		if len(parts) == 0 {
			parts = []hostmounts.Disk{whole}
		}
		onDisk[whole.Device] = true
		if slices.ContainsFunc(append([]hostmounts.Disk{whole}, whole.Partitions...), func(p hostmounts.Disk) bool { return m.system(t, disks, p, root) }) {
			for _, p := range parts {
				onDisk[p.Device] = true
			}
			f := diskFound(whole)
			f.Blocked = state.BlockSystem
			add(f)
			continue
		}
		for _, p := range parts {
			onDisk[p.Device] = true
			if ownDevice[p.Device] || (p.Btrfs != nil && ownUUID[p.Btrfs.UUID] && !copies[p.Device]) || (p.Parent != "" && p.SizeBytes < minPartition) {
				continue
			}
			if p.Btrfs != nil {
				for _, mnt := range t {
					if p.MountedAs(mnt) {
						onDisk[mnt.Device] = true
					}
				}
			}
			add(m.foundDisk(ctx, t, p, swaps, root, false))
		}
	}
	done := map[state.DeviceNumber]bool{}
	for _, mnt := range t {
		if onDisk[mnt.Device] || ownDevice[mnt.Device] || done[mnt.Device] || ownPoint[mnt.Point] {
			continue
		}
		if !m.offered(t, mnt, root) {
			// A share inside a system folder is worth an explanation.
			if top, ok := t.Top(mnt.Point); ok && !hostmounts.DockersOwn(mnt, root) && top.ID == mnt.ID && mnt.Root == "/" && hostmounts.Sharing(mnt.Filesystem) == state.SharingShared {
				done[mnt.Device] = true
				add(state.FoundStorage{
					Kind: state.StorageMount, Device: mnt.Device, Filesystem: mnt.Filesystem, Source: clip(mnt.Source),
					Sharing: state.SharingShared, Blocked: state.BlockMountPath,
				})
			}
			continue
		}
		done[mnt.Device] = true
		f := state.FoundStorage{Kind: state.StorageMount, Device: mnt.Device}
		if hostmounts.Network(mnt.Filesystem) {
			f.Source = clip(mnt.Source)
		}
		add(m.foundMount(ctx, t, mnt, f, root, false))
	}
	slices.SortStableFunc(out, func(a, b state.FoundStorage) int {
		// What can be used comes first, so the limit never hides it.
		return cmp.Or(cmp.Compare(len(a.Blocked), 0)-cmp.Compare(len(b.Blocked), 0), cmp.Compare(a.Name, b.Name), cmp.Compare(a.MountPoint, b.MountPoint))
	})
	if len(out) > state.MaxFoundStorages {
		out = out[:state.MaxFoundStorages]
	}
	m.mu.Lock()
	same := sameFound(m.found, out)
	m.found = out
	m.mu.Unlock()
	if !same {
		m.o.OnChange()
	}
}

func sameFound(a, b []state.FoundStorage) bool {
	return slices.EqualFunc(a, b, func(x, y state.FoundStorage) bool {
		return x.Kind == y.Kind && x.Device == y.Device && x.Name == y.Name && x.UUID == y.UUID && x.MountPoint == y.MountPoint &&
			x.Blocked == y.Blocked && x.SizeBytes == y.SizeBytes && x.Label == y.Label && (x.Marker == nil) == (y.Marker == nil)
	})
}

// system: the server runs from p, directly or through RAID, LVM or
// encryption on top of it.
func (m *Manager) system(t hostmounts.Table, disks []hostmounts.Disk, p hostmounts.Disk, root string) bool {
	if p.SystemUse(t, root) != "" {
		return true
	}
	for _, h := range p.Holders {
		for _, d := range disks {
			if d.Name == h && m.system(t, disks, d, root) {
				return true
			}
		}
	}
	return false
}

// offered: a mount of a whole filesystem people put there, seen from the root.
func (m *Manager) offered(t hostmounts.Table, mnt hostmounts.Mount, root string) bool {
	top, ok := t.Top(mnt.Point)
	return ok && top.ID == mnt.ID && mnt.Root == "/" && hostmounts.MountFilesystem(mnt.Filesystem) && !hostmounts.DockersOwn(mnt, root) &&
		t.SystemUse(mnt.Device, root) == ""
}

func clip(s string) string {
	return state.Shorten(strings.Map(func(r rune) rune {
		if r < 0x20 || r > 0x7e {
			return -1
		}
		return r
	}, s), 500)
}

func diskFound(d hostmounts.Disk) state.FoundStorage {
	return state.FoundStorage{
		Kind: state.StorageDisk, Name: state.Label(d.Name), Device: d.Device, Model: d.Model, Serial: d.Serial, SizeBytes: d.SizeBytes,
		Sharing: state.SharingOneServer, Temporary: d.Temporary,
	}
}

func (m *Manager) foundDisk(ctx context.Context, t hostmounts.Table, d hostmounts.Disk, swaps []string, root string, held bool) state.FoundStorage {
	f := diskFound(d)
	if d.Temporary != nil && *d.Temporary {
		f.Blocked = state.BlockTemporary
	}
	for _, mnt := range t {
		// One btrfs over several disks is offered once, with the first.
		if d.MountedAs(mnt) && (d.Btrfs == nil || d.Btrfs.Devices[0] == d.Name) && m.offered(t, mnt, root) {
			out := m.foundMount(ctx, t, mnt, f, root, held)
			if f.Blocked != "" {
				out.Blocked = f.Blocked
			}
			return out
		}
	}
	switch {
	case f.Blocked != "":
		return f
	case d.Busy(t, swaps) != "":
		f.Blocked = state.BlockInUse
		return f
	case d.ReadOnly:
		f.Blocked = state.BlockReadOnly
		return f
	}
	s := m.once(diskKey(d), held, func() seenDisk {
		if !held {
			m.scan.Lock()
			defer m.scan.Unlock()
		}
		// Whatever is known about the disk is from before the wait.
		if now, err := m.o.Host.Idle(d.Device); err != nil || now.SizeBytes != d.SizeBytes || now.Serial != d.Serial {
			return seenDisk{err: true}
		}
		c, cancel := context.WithTimeout(ctx, probeTimeout)
		defer cancel()
		helper := storagevol.Helper{
			Command:    storagevol.Command{Verb: storagevol.VerbIdentify, Disk: state.StorageDevice{Device: d.Device, SizeBytes: d.SizeBytes, Serial: d.Serial}},
			HostDevice: "/dev/" + d.Name,
		}
		l, err := m.o.Tools.Run(c, helper, nil)
		if err != nil && strings.Contains(err.Error(), "busy") {
			// The kernel lets go of a btrfs disk a moment after its unmount.
			select {
			case <-c.Done():
			case <-time.After(2 * time.Second):
				l, err = m.o.Tools.Run(c, helper, nil)
			}
		}
		if ctx.Err() != nil {
			return seenDisk{err: true} // stopped from outside
		}
		if err != nil || l.Identity == nil {
			m.o.Log.Warn("a disk couldn't be read", "disk", d.Name, "err", err)
			return seenDisk{err: true}
		}
		return seenDisk{identity: l.Identity}
	})
	if s.identity == nil {
		f.Blocked = state.BlockUnreadable
		return f
	}
	id := s.identity
	f.Filesystem, f.UUID, f.Label, f.Marker = id.Filesystem, id.UUID, id.Label, id.Marker
	switch {
	case id.Blocked != "":
		f.Blocked = id.Blocked
	case id.Filesystem == "":
		// Blank. Only whole disks are formatted.
		if d.Parent != "" {
			f.Blocked = state.BlockFilesystem
		}
	case strings.HasSuffix(string(id.Filesystem), "_member") || id.Filesystem == "swap":
		f.Blocked = state.BlockInUse
	case !state.DiskFilesystem(id.Filesystem) || id.UUID == "":
		f.Blocked = state.BlockFilesystem
	}
	return f
}

func (m *Manager) foundMount(ctx context.Context, t hostmounts.Table, mnt hostmounts.Mount, f state.FoundStorage, root string, held bool) state.FoundStorage {
	f.Filesystem, f.Sharing = mnt.Filesystem, hostmounts.Sharing(mnt.Filesystem)
	point := state.HostMountPath(mnt.Point)
	if _, err := t.CheckMountPoint(point, root); err != nil {
		f.Blocked = state.BlockMountPath
		if point.Validate() == nil {
			f.MountPoint = point
		}
		return f
	}
	f.MountPoint = point
	s := m.once(fmt.Sprintf("mount %s %s %s", mnt.Device, mnt.Point, mnt.Filesystem), held, func() seenDisk {
		if !hostmounts.Network(mnt.Filesystem) && !held {
			m.scan.Lock()
			defer m.scan.Unlock()
		}
		id := pseudoStorage(mnt)
		spec := state.StorageSpec{ID: id, Kind: state.StorageMount, Filesystem: mnt.Filesystem, MountPoint: point}
		p, err := m.probe(ctx, spec, storagevol.ShapeOf(&spec))
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), removeTimeout)
		defer cancel()
		_ = m.o.Docker.RemoveVolume(rctx, names.StorageVolume(id))
		if err != nil || p.Device != mnt.Device {
			m.o.Log.Warn("a mount couldn't be read", "mount", mnt.Point, "err", err)
			return seenDisk{err: true}
		}
		return seenDisk{probe: p}
	})
	if s.probe == nil {
		f.Blocked = state.BlockUnreadable
		return f
	}
	f.SizeBytes = s.probe.TotalBytes
	f.FreeMB = mb(&s.probe.FreeBytes)
	if marker, ok := s.probe.ReadMarker(); ok {
		vols := entry{marker: marker}
		vols.readServers("", state.StorageSpec{ID: marker.Storage}, s.probe, nil)
		f.Marker = withVolumes(marker, vols.known)
	}
	// A local disk is better addressed by its UUID: Docker then mounts it
	// itself and never writes underneath a missing mount.
	if f.Name != "" || f.Sharing == state.SharingOneServer {
		f.UUID = s.probe.UUID
	}
	f.Kind = state.StorageMount
	if f.UUID != "" && state.DiskFilesystem(mnt.Filesystem) {
		f.Kind = state.StorageDisk
	}
	if s.probe.ReadOnly || mnt.ReadOnly {
		f.Blocked = state.BlockReadOnly
	}
	return f
}

// pseudoStorage is the id a mount is looked at with before it is a storage.
func pseudoStorage(mnt hostmounts.Mount) state.StorageID {
	const crockford = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"
	sum := names.Digest(fmt.Sprintf("found %s %s", mnt.Device, mnt.Point))
	id := []byte("0")
	for i := range 25 {
		id = append(id, crockford[int(sum[2*i]+sum[2*i+1])%len(crockford)])
	}
	return state.StorageID("sto_" + string(id))
}

// once keeps an answer until the server's disks or mounts change; a failed
// look is repeated later, but not while the caller holds up other storages.
// held: the caller has m.scan.
func (m *Manager) once(key string, held bool, look func() seenDisk) seenDisk {
	m.mu.Lock()
	s, ok := m.seen[key]
	m.mu.Unlock()
	if ok && (!s.err || held || m.o.Now().Sub(s.at) < foundRetryEvery) {
		return s
	}
	s = look()
	s.at = m.o.Now()
	m.mu.Lock()
	m.seen[key] = s
	m.mu.Unlock()
	return s
}

// ---- sizes ----

func (m *Manager) measureLoop(ctx context.Context) {
	t := time.NewTicker(pollEvery)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		}
		if ns := m.nodeState(); ns != nil {
			for _, s := range ns.Storages {
				if s.Remote() {
					m.beside(m.entry(s), "measure", func() { m.measureDue(ctx, s) })
				} else {
					m.measureDue(ctx, s)
				}
			}
		}
	}
}

// measureDue sizes every folder of a storage that has a Docker volume.
func (m *Manager) measureDue(ctx context.Context, spec state.StorageSpec) {
	e := m.entry(spec)
	m.mu.Lock()
	due := e.state == state.StorageReady && !m.o.Now().Before(e.nextAt)
	var folders []storagevol.Folder
	var before map[string]storagevol.Size
	if due && e.probe != nil {
		folders = slices.Clone(e.probe.Folders)
		before = maps.Clone(e.sizes)
	}
	m.mu.Unlock()
	if !due {
		return
	}
	vols, err := m.o.Docker.ListVolumes(ctx)
	if err != nil {
		return
	}
	start, sizes := time.Now(), map[string]storagevol.Size{}
	for _, f := range folders {
		i := slices.IndexFunc(vols, func(v docker.Volume) bool { return v.Name == f.Name && v.Storage() == spec.ID })
		if i < 0 {
			continue
		}
		n, err := m.measureVolume(ctx, vols[i])
		if ctx.Err() != nil {
			return
		}
		if errors.Is(err, errBeingWritten) || errors.Is(err, context.Canceled) {
			if n, ok := before[f.Name]; ok {
				sizes[f.Name] = n
			}
			continue // a helper writes into it
		}
		if err != nil {
			m.o.Log.Warn("a folder couldn't be measured", "storage", spec.ID, "volume", f.Name, "err", err)
			continue
		}
		sizes[f.Name] = n
	}
	m.mu.Lock()
	now := m.o.Now()
	e.sizes, e.sized = sizes, now
	e.nextAt = now.Add(max(measureEvery, measureShare*time.Since(start)))
	m.mu.Unlock()
	m.o.OnChange()
}

// Usage are the volumes on storages for the disk breakdown.
func (m *Manager) Usage() []state.VolumeUsage {
	ns := m.nodeState()
	if ns == nil {
		return nil
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	var out []state.VolumeUsage
	for _, s := range ns.Storages {
		e := m.entries[s.ID]
		if e == nil {
			continue
		}
		for _, v := range e.known {
			n, ok := e.sizes[string(v.Name)]
			if !ok {
				continue
			}
			u := state.VolumeUsage{ID: v.Volume, SizeMB: n.Bytes >> 20, LastChangedAt: changedAt(n)}
			if spec, declared := ns.Volume(v.Volume); !declared {
				u.Retired = true
			} else if spec.Name != v.Name {
				u.Name = v.Name
			}
			out = append(out, u)
		}
	}
	return out
}

func changedAt(s storagevol.Size) *time.Time {
	if s.Changed <= 0 {
		return nil
	}
	at := time.Unix(s.Changed, 0).UTC()
	return &at
}

// ---- report ----

// Report is Report.storage.
func (m *Manager) Report(ctx context.Context) *state.StorageReport {
	r := &state.StorageReport{MeasuredAt: m.o.Now().UTC()}
	ns := m.nodeState()
	if ns == nil {
		return r
	}
	used, vols, throwaway := m.usedStorages(ctx)
	m.mu.Lock()
	defer m.mu.Unlock()
	r.Found = slices.Clone(m.found)
	for _, spec := range ns.Storages {
		e := m.entries[spec.ID]
		if e == nil || e.state == "" {
			continue // not checked yet
		}
		s := state.StorageStatus{
			ID: spec.ID, State: e.state, Since: e.since.UTC(), Message: e.message, TotalMB: mb(e.total), FreeMB: mb(e.free), InUse: used[spec.ID],
		}
		if e.probe != nil {
			s.Device = e.probe.Device
		}
		if e.state == state.StorageMismatch {
			s.Marker = e.marker
		} else if e.probe != nil {
			s.Folders = e.folders(vols, throwaway)
		}
		if e.state == state.StorageReady || e.state == state.StorageReadOnly {
			s.Claims = e.claimsOf(m.o.Server)
		}
		if spec.Kind == state.StorageNFS {
			p := m.where(e)
			if s.Problem = p.problem; p.Address.IsValid() {
				since := p.Since
				s.Address, s.AddressSince = state.StorageAddress(p.Address.String()), &since
			}
			s.Moved = e.moved
		}
		if !e.sized.IsZero() {
			at := e.sized.UTC()
			s.FoldersMeasuredAt = &at
		}
		r.Storages = append(r.Storages, s)
	}
	return r
}

// folders are the volume folders. An empty one nobody names is what a
// deletion leaves and holds nothing.
func (e *entry) folders(vols map[string]state.VolumeID, throwaway map[string]bool) []state.StorageFolder {
	var out []state.StorageFolder
	for _, f := range e.probe.Folders {
		s := state.StorageFolder{Name: state.HostName(f.Name), Volume: vols[f.Name]}
		for _, v := range e.known {
			if string(v.Name) == f.Name {
				s.Volume = v.Volume
			}
		}
		if s.Volume == "" && (f.Empty || throwaway[f.Name]) {
			continue
		}
		if n, ok := e.sizes[f.Name]; ok {
			s.SizeMB, s.LastChangedAt = mb(&n.Bytes), changedAt(n)
		}
		if len(out) < state.MaxStorageFolders {
			out = append(out, s)
		}
	}
	return out
}

// usedStorages are the storages running containers have mounted, and the
// volume ids of the volumes on storages. When Docker doesn't answer, every
// storage counts as used: "safe to detach" must never be a guess.
func (m *Manager) usedStorages(ctx context.Context) (used map[state.StorageID]bool, ids map[string]state.VolumeID, throwaway map[string]bool) {
	used, ids, throwaway = map[state.StorageID]bool{}, map[string]state.VolumeID{}, map[string]bool{}
	vols, verr := m.o.Docker.ListVolumes(ctx)
	cs, cerr := m.o.Docker.ListContainers(ctx, nil)
	if verr != nil || cerr != nil {
		if ns := m.nodeState(); ns != nil {
			for _, s := range ns.Storages {
				used[s.ID] = true
			}
		}
		return used, ids, throwaway
	}
	for _, v := range vols {
		if v.Storage() == "" {
			continue
		}
		if v.Labels[names.LabelHelper] != "" {
			throwaway[v.Name] = true
		}
		if id := state.VolumeID(v.Labels[names.LabelVolume]); id.Validate() == nil {
			ids[v.Name] = id
		}
		for _, c := range docker.VolumeUsers(cs, v.Name) {
			if c.Running() && c.Labels[names.LabelHelper] != names.HelperStorageProbe {
				used[v.Storage()] = true
			}
		}
	}
	return used, ids, throwaway
}

// ---- feature ----

// Enabled announces the feature "storage" (contract §3.4). It is one switch
// for everything: storages are refused, not half supported, while it is off.
const Enabled = true

// Facts decide whether a server can have storages.
type Facts struct {
	OSType   string
	Version  string
	Rootless bool
	// MountTable: dockerd-guard reads the server's mount table.
	MountTable bool
}

const minEngine = 26

// Unavailable is why a server can't have storages ("" = it can).
func Unavailable(f Facts) state.StorageUnavailable {
	var major int
	_, err := fmt.Sscanf(f.Version, "%d.", &major)
	switch {
	case f.Rootless || f.OSType != "linux":
		return state.StorageUnsupportedHost
	case err != nil || major < minEngine:
		return state.StorageDockerVersion
	case !f.MountTable:
		return state.StorageNoMountTable
	}
	return ""
}
