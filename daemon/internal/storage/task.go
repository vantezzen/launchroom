package storage

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"os"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	speedPurpose = "storage-speed"
	// formatTimeout: mkfs of a large disk discards its blocks first.
	formatTimeout = 30 * time.Minute
	// setupGrace keeps a storage that was just set up until the dashboard
	// declares it.
	setupGrace = 15 * time.Minute
)

type setupRefusal struct {
	r      state.StorageSetupRefusal
	msg    string
	marker *state.StorageMarker
	// address is where the storage was found, for network storage.
	address netip.Addr
}

func (s *setupRefusal) Error() string { return s.msg }

func refuseSetup(r state.StorageSetupRefusal, msg string) error { return &setupRefusal{r: r, msg: msg} }

// Setup carries out a storage_setup task. A refusal is a result and an
// error; nothing was written then (except with "interrupted").
func (m *Manager) Setup(ctx context.Context, s *state.StorageSetupSpec) (*state.StorageSetupResult, error) {
	start := m.o.Now()
	res := &state.StorageSetupResult{Action: s.Action}
	e, done := m.pin(s.Storage)
	defer done()
	err := m.setup(ctx, e, s, res)
	res.DurationMs = m.o.Now().Sub(start).Milliseconds()
	m.poked()
	var r *setupRefusal
	if errors.As(err, &r) {
		res.Refusal, res.Marker, res.Checks = r.r, r.marker, nil
		if r.address.IsValid() {
			res.Address = state.StorageAddress(r.address.String())
		}
		m.forget(ctx, s.Storage.ID)
		return res, err
	}
	if err != nil {
		m.forget(ctx, s.Storage.ID)
		return nil, err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	res.TotalMB, res.FreeMB, res.Marker = mb(e.total), mb(e.free), withVolumes(e.marker, e.known)
	return res, nil
}

// pin takes a storage for a setup, which may work with other values than the
// declared ones: a storage gets another address only after its marker was
// found there. The addresses of the declared one stay blocked meanwhile.
func (m *Manager) pin(spec state.StorageSpec) (e *entry, done func()) {
	for {
		m.mu.Lock()
		if e = m.entries[spec.ID]; e == nil {
			e = m.entryLocked(spec)
		}
		m.mu.Unlock()
		e.op.Lock()
		m.mu.Lock()
		if m.entries[spec.ID] == e {
			break
		}
		m.mu.Unlock() // another setup dropped it
		e.op.Unlock()
	}
	defer m.mu.Unlock()
	if e.spec != spec && e.spec.Kind == state.StorageNFS {
		for _, a := range m.where(e).all() {
			e.before = append(e.before, netip.AddrPortFrom(a, uint16(e.spec.Port))) //nolint:gosec // validated
		}
	}
	m.entryLocked(spec)
	e.pinned = true
	return e, func() {
		m.mu.Lock()
		e.pinned, e.before = false, nil
		m.mu.Unlock()
		e.op.Unlock()
	}
}

func mb(b *int64) *int64 {
	if b == nil {
		return nil
	}
	v := *b >> 20
	return &v
}

// forget drops what was made for a storage the NodeState doesn't have.
func (m *Manager) forget(ctx context.Context, id state.StorageID) {
	if _, ok := m.declared(id); ok {
		return
	}
	m.mu.Lock()
	delete(m.entries, id)
	m.mu.Unlock()
	_ = os.Remove(m.placePath(id))
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), removeTimeout)
	defer cancel()
	if err := m.o.Docker.RemoveVolume(ctx, names.StorageVolume(id)); err != nil && !errors.Is(err, docker.ErrNotFound) {
		m.o.Log.Warn("storage volume not removed", "storage", id, "err", err)
	}
}

func (m *Manager) setup(ctx context.Context, e *entry, s *state.StorageSetupSpec, res *state.StorageSetupResult) error {
	if s.Action == state.StorageFormat {
		if err := m.format(ctx, s); err != nil {
			return err
		}
	}
	l, err := m.setupLook(ctx, e, s)
	if err != nil {
		return err
	}
	p := l.probe
	marker, parsed := p.ReadMarker()
	ours := parsed && marker.Storage == s.Storage.ID && marker.Installation == s.Storage.Installation
	if err := m.foreign(s, p, marker, ours); err != nil {
		return err
	}
	next := &state.StorageMarker{Version: state.StorageMarkerVersion, Storage: s.Storage.ID, Installation: s.Storage.Installation}
	if s.Storage.Kind == state.StorageDisk {
		next.Server = m.o.Server
	}
	takesOver := s.Action == state.StorageTakeOver || s.Action == state.StorageFork
	switch {
	case ours: // a repeated task
		next.Volumes = marker.Volumes
	case s.Action == state.StorageAdopt || takesOver:
		if !parsed || marker.Storage != s.Expect.Storage || marker.Installation != s.Expect.Installation {
			return &setupRefusal{r: state.SetupMarkerMismatch, msg: "this isn't the storage that was expected", marker: marker}
		}
		if s.Action != state.StorageFork {
			next.Volumes = marker.Volumes
		}
	case parsed:
		return &setupRefusal{r: state.SetupMarkerExists, msg: "launchroom already used this storage", marker: marker}
	case p.Marker != "" || p.MarkerPrevious != "" || slices.ContainsFunc(p.Folders, func(f storagevol.Folder) bool { return !f.Empty }) || len(p.Servers) > 0 || p.Others > 0:
		return refuseSetup(state.SetupFolderExists, "there already is a launchroom folder with files on it, but no marker that can be read")
	}
	if p.ReadOnly {
		return refuseSetup(state.SetupReadOnly, "it is mounted read-only")
	}
	if takesOver {
		local := m.loadCopy(s.Storage.ID)
		m.mu.Lock()
		e.local = local
		m.mu.Unlock()
		return m.replaceMarker(ctx, e, s.Storage, p, next)
	}
	if s.Storage.Kind == state.StorageNFS {
		m.arrived(e, l.at)
		res.Address = state.StorageAddress(l.at.String())
	}
	if s.Storage.Remote() {
		if res.Checks, err = m.checkShare(ctx, e, s.Storage); err != nil {
			return err
		}
	}
	local := m.loadCopy(s.Storage.ID)
	m.mu.Lock()
	e.probe, e.marker, e.local = p, marker, local
	e.readServers(m.o.Server, s.Storage, p, local)
	m.mu.Unlock()
	// Another server of a shared storage doesn't write the marker again:
	// one that isn't up to date yet may be adding a volume to it.
	if !ours || !shared(s.Storage) {
		if err := m.put(ctx, e, "", next, nil); err != nil {
			return err
		}
	}
	m.mu.Lock()
	joined := e.files[m.o.Server] != nil && !e.ownLost
	m.mu.Unlock()
	if !shared(s.Storage) || joined {
		return nil
	}
	return m.writeOwn(ctx, e, "", func(*state.StorageServerFile) {})
}

// foreign refuses a storage that somebody else may still use, or whose marker
// this launchroomd doesn't understand.
func (m *Manager) foreign(s *state.StorageSetupSpec, p *storagevol.Probe, marker *state.StorageMarker, ours bool) error {
	takeOver, fork := s.Action == state.StorageTakeOver, s.Action == state.StorageFork
	gone := m.goneServers()
	free := func(id state.ServerID) bool {
		return id == "" || id == m.o.Server || slices.Contains(gone, id) || takeOver && id == s.Expect.Server
	}
	switch {
	case p.NewerMarker():
		return refuseSetup(state.SetupMarkerVersion, "a newer launchroom set it up; update this server first")
	case marker != nil && (takeOver || fork) && marker.Installation != s.Expect.Installation:
		return &setupRefusal{r: state.SetupOtherInstallation, msg: "it belongs to another launchroom", marker: marker}
	case marker != nil && s.Storage.Kind == state.StorageDisk && marker.Installation == s.Storage.Installation && (!fork || ours) && !free(marker.Server):
		return &setupRefusal{r: state.SetupOtherServer, msg: "it belongs to another server (" + string(marker.Server) + ")", marker: marker}
	case !takeOver && !fork:
		return nil
	}
	if fork {
		if _, here := m.declared(s.Expect.Storage); here {
			return refuseSetup(state.SetupInUse, "this server has the storage it would be a copy of, so this may be the original")
		}
	}
	for _, f := range p.Servers {
		switch {
		case f.File == nil && slices.ContainsFunc(gone, func(id state.ServerID) bool { return names.StorageServerFile(id) == f.Name }):
		case f.File == nil:
			return refuseSetup(state.SetupClaimed, "a server's file on it can't be read: "+f.Name)
		case len(f.File.Claims) > 0 && (fork || !free(f.File.Server)):
			return refuseSetup(state.SetupClaimed, "another server uses volumes on it ("+string(f.File.Server)+")")
		}
	}
	return nil
}

// withVolumes is a marker that lists the volumes of the servers' files too.
func withVolumes(m *state.StorageMarker, vols []state.StorageMarkerVolume) *state.StorageMarker {
	if m == nil {
		return nil
	}
	out := *m
	out.Volumes = slices.Clone(vols[:min(len(vols), state.MaxStorageFolders)])
	return &out
}

// setupLook probes the storage. A disk that was just formatted needs a
// moment until the server knows its UUID.
func (m *Manager) setupLook(ctx context.Context, e *entry, s *state.StorageSetupSpec) (looked, error) {
	deadline := time.Now().Add(udevWait)
	for {
		done := m.mounting(s.Storage.Kind)
		l := m.look(ctx, e, s.Storage)
		done()
		if err := ctx.Err(); err != nil {
			return l, err
		}
		if l.trouble != nil && l.trouble.refusal != "" {
			return l, &setupRefusal{r: l.trouble.refusal, msg: l.trouble.msg, address: l.trouble.address}
		}
		if len(l.twins) > 0 {
			return l, refuseSetup(state.SetupDuplicate, l.msg)
		}
		switch l.state {
		case state.StorageReady:
			return l, nil
		case state.StorageMissing:
			if s.Action == state.StorageFormat && time.Now().Before(deadline) {
				select {
				case <-time.After(time.Second):
					continue
				case <-ctx.Done():
					return l, ctx.Err()
				}
			}
			return l, m.notThere(s)
		case state.StorageMismatch:
			return l, refuseSetup(m.mismatch(l.probe, s.Storage), l.msg)
		default:
			return l, fmt.Errorf("the storage couldn't be checked: %s", l.msg)
		}
	}
}

// notThere tells a disk that is gone from one the server has but doesn't know
// by its filesystem yet.
func (m *Manager) notThere(s *state.StorageSetupSpec) error {
	if s.Action == state.StorageFormat {
		disks, err := m.o.Host.Disks()
		if err != nil {
			return err
		}
		if slices.ContainsFunc(disks, func(d hostmounts.Disk) bool { return d.Device == s.Disk.Device && d.Matches(*s.Disk) }) {
			return errors.New("the disk is formatted, but the server doesn't show its new filesystem yet. Try again, it isn't formatted a second time")
		}
	}
	return refuseSetup(state.SetupMissing, "it isn't connected to this server")
}

// mismatch: the server's own filesystem, or one launchroom can't use.
func (m *Manager) mismatch(p *storagevol.Probe, spec state.StorageSpec) state.StorageSetupRefusal {
	t, err := m.o.Host.Table()
	if err != nil {
		return state.SetupFilesystem
	}
	if p != nil && t.SystemUse(p.Device, m.o.DataRoot()) != "" {
		return state.SetupSystem
	}
	if spec.Kind == state.StorageMount {
		if h, ok := t.Top(string(spec.MountPoint)); ok && t.SystemUse(h.Device, m.o.DataRoot()) != "" {
			return state.SetupSystem
		}
	}
	return state.SetupFilesystem
}

// format writes a filesystem on a blank disk. The journal turns the rest of
// a format that didn't finish into "interrupted" instead of "not blank".
func (m *Manager) format(ctx context.Context, s *state.StorageSetupSpec) error {
	uuid := string(s.Storage.UUID)
	disks, err := m.o.Host.Disks()
	if err != nil {
		return err
	}
	var found *hostmounts.Disk
	for i := range disks {
		if disks[i].Device == s.Disk.Device {
			found = &disks[i]
		}
	}
	switch {
	case found == nil:
		return refuseSetup(state.SetupMissing, "the disk isn't connected to this server")
	case !found.Matches(*s.Disk):
		return refuseSetup(state.SetupChanged, "another disk is in its place")
	case found.ReadOnly:
		return refuseSetup(state.SetupReadOnly, "the disk is read-only")
	case found.Temporary != nil && *found.Temporary:
		return refuseSetup(state.SetupTemporary, "the disk is emptied when the server stops")
	}
	if _, err := m.o.Host.Idle(s.Disk.Device); err != nil {
		if !errors.Is(err, hostmounts.ErrBusy) {
			return err
		}
		// A repeated task: Docker may have the new filesystem mounted.
		return refuseSetup(state.SetupInUse, err.Error())
	}
	before, err := m.journaled(uuid)
	if err != nil {
		return err
	}
	if !before {
		if err := atomicfile.Write(m.journal(uuid), []byte(s.Disk.Device), 0o600); err != nil {
			return err
		}
	}
	fctx, cancel := context.WithTimeout(ctx, formatTimeout)
	defer cancel()
	m.scan.Lock()
	l, err := m.o.Tools.Run(fctx, storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbFormat, Disk: *s.Disk, UUID: s.Storage.UUID}, HostDevice: "/dev/" + found.Name,
	}, nil)
	m.scan.Unlock()
	if errors.Is(err, docker.ErrGuardRefused) {
		// The disk changed since the look above, or an update has replaced
		// launchroomd and not dockerd-guard yet.
		m.o.Log.Warn("formatting was refused", "storage", s.Storage.ID, "err", err)
		if !before {
			_ = os.Remove(m.journal(uuid))
		}
		return errors.New("the server refused to format the disk, and nothing was written. If the server is being updated, try again once that is done")
	}
	if err != nil {
		return err // the journal stays: nobody knows how far it got
	}
	if l.Format == nil {
		return storagevol.ErrNoResult
	}
	if l.Format.Refusal == state.SetupNotBlank && before {
		return refuseSetup(state.SetupInterrupted, "an earlier format of this disk didn't finish")
	}
	if l.Format.Refusal == "" || !before {
		if err := os.Remove(m.journal(uuid)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	if l.Format.Refusal != "" {
		return refuseSetup(l.Format.Refusal, l.Format.Message)
	}
	return nil
}
