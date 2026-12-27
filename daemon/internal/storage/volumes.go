package storage

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Labels are the labels of a volume on a storage.
func Labels(server state.ServerID, storage state.StorageID, volume state.VolumeID, service state.ServiceID, environment state.EnvironmentID) map[string]string {
	l := docker.ManagedLabels(string(server))
	l[names.LabelVolume] = string(volume)
	if storage != "" {
		l[names.LabelStorage] = string(storage)
	}
	if service != "" {
		l[names.LabelService], l[names.LabelEnvironment] = string(service), string(environment)
	}
	return l
}

// EnsureVolume creates a service volume on its storage: its folder and the
// marker first, then the Docker volume. A volume that was on the storage
// before is never given a new, empty folder.
func (m *Manager) EnsureVolume(ctx context.Context, storage state.StorageID, name string, labels map[string]string) error {
	e, unlock, err := m.lock(ctx, storage)
	if err != nil {
		return err
	}
	defer unlock()
	return m.ensureLocked(ctx, e, name, labels, false)
}

// ensureLocked needs e.op. mine: the caller has taken the name.
func (m *Manager) ensureLocked(ctx context.Context, e *entry, name string, labels map[string]string, mine bool) error {
	m.mu.Lock()
	spec, probe, marker, vols, busy := e.spec, e.probe, e.marker, e.known, m.working[name] && !mine
	m.mu.Unlock()
	if busy {
		return notReady(&spec, state.StorageReady, "this volume is being deleted")
	}
	id := state.VolumeID(labels[names.LabelVolume])
	v, exists, err := m.volume(ctx, name)
	if err != nil {
		return err
	}
	if exists {
		if err := docker.CheckVolumePlace(v, &spec); err != nil {
			return err
		}
	}
	known := false
	for _, mv := range vols {
		if string(mv.Name) != name {
			continue
		}
		if mv.Volume != id {
			return &NotReadyError{Storage: spec.ID, State: state.StorageReady, Code: state.FailureStorageMismatch, Message: "the folder of this volume belongs to another volume"}
		}
		known = true
	}
	folder := hasFolder(probe, name)
	switch {
	case (known || exists) && !folder:
		return folderGone(spec.ID)
	case !known && folder && !emptyFolder(probe, name):
		return &NotReadyError{
			Storage: spec.ID, State: state.StorageReady, Code: state.FailureStorageMismatch,
			Message: "the disk already has a folder with files for this volume that launchroom doesn't know",
		}
	}
	if !known {
		add := name
		if folder {
			add = ""
		}
		if shared(spec) {
			err = m.writeOwn(ctx, e, add, func(f *state.StorageServerFile) {
				f.Volumes = append(f.Volumes, state.StorageMarkerVolume{Volume: id, Name: state.HostName(name)})
			})
		} else if len(marker.Volumes) >= state.MaxStorageFolders {
			err = fmt.Errorf("the storage already has %d volumes", len(marker.Volumes))
		} else {
			err = m.put(ctx, e, add, with(marker, id, name), nil)
		}
		if err != nil {
			return err
		}
	}
	if exists {
		return nil
	}
	return m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels, Options: m.options(e)})
}

// Delete carries out a deleteVolumes entry on a storage. The caller has made
// sure that the name isn't declared, that the labels of an existing volume
// match and that no container uses it.
func (m *Manager) Delete(ctx context.Context, d state.VolumeDeletion) (state.VolumeDeletionOutcome, string) {
	name := string(d.Name)
	m.mu.Lock()
	m.deleted[name] = true
	m.mu.Unlock()
	// A copy into it stops when it sees the request; its helper has to be
	// gone before anything is deleted.
	if !m.takeWaiting(ctx, name) {
		return state.VolumeRefused, "the volume is still being worked on"
	}
	defer m.released(name)
	defer m.writeInto(name)()
	// What a killed launchroomd left behind still holds the volume.
	m.o.Tools.Sweep(ctx)
	cs, err := m.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return state.VolumeDeleteFailed, err.Error()
	}
	for _, c := range docker.VolumeUsers(cs, name) {
		return state.VolumeRefused, "the volume is in use by " + c.Name
	}
	e, unlock, err := m.lock(ctx, d.Storage)
	if err != nil {
		return state.VolumeRefused, err.Error()
	}
	defer func() { unlock() }()
	m.mu.Lock()
	spec, probe, vols, known := e.spec, e.probe, e.known, e.knows(name)
	elsewhere := m.usedElsewhere(e, name, m.goneServers())
	m.mu.Unlock()
	if elsewhere != "" {
		return state.VolumeRefused, elsewhere
	}
	v, exists, err := m.volume(ctx, name)
	if err != nil {
		return state.VolumeDeleteFailed, err.Error()
	}
	if exists {
		if err := docker.CheckVolumePlace(v, &spec); err != nil {
			return state.VolumeRefused, err.Error()
		}
		// Nothing starts it again, so nothing else gives it the storage's
		// new address, and the helper that empties it needs that.
		if err := m.renew(ctx, e, name); err != nil {
			return state.VolumeDeleteFailed, err.Error()
		}
	}
	if known && !slices.Contains(vols, state.StorageMarkerVolume{Volume: d.ID, Name: d.Name}) {
		return state.VolumeRefused, "the folder belongs to another volume"
	}
	data := hasFolder(probe, name) && !emptyFolder(probe, name)
	if data && !known && !exists {
		return state.VolumeRefused, "launchroom doesn't know the folder with this name"
	}
	if data {
		if !exists {
			// The folder came with the disk: emptying it needs a volume.
			err := m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: Labels(m.o.Server, spec.ID, d.ID, d.Service, d.Environment), Options: m.options(e)})
			if err != nil {
				return state.VolumeDeleteFailed, err.Error()
			}
			exists = true
		}
		// Emptying can take long: the storage stays usable meanwhile.
		unlock()
		unlock = func() {}
		if err := m.empty(ctx, name, spec.ID); err != nil {
			return state.VolumeDeleteFailed, err.Error()
		}
		e2, unlock2, err := m.lock(ctx, d.Storage)
		if err != nil {
			return state.VolumeDeleteFailed, err.Error()
		}
		e, unlock = e2, unlock2
		m.mu.Lock()
		known = e.knows(name)
		m.mu.Unlock()
	}
	if known {
		if err := m.forgetVolume(ctx, e, name); err != nil {
			return state.VolumeDeleteFailed, err.Error()
		}
	}
	m.mu.Lock()
	delete(e.sizes, name)
	m.mu.Unlock()
	if !exists {
		if known {
			return state.VolumeDeleted, ""
		}
		return state.VolumeAbsent, ""
	}
	if err := m.o.Docker.RemoveVolume(ctx, name); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return state.VolumeDeleteFailed, err.Error()
	}
	return state.VolumeDeleted, ""
}

// forgetVolume takes a deleted volume out of the marker, or out of this
// server's file. Where another server or the marker of a shared storage names
// it, it stays: names are never used again, so that does no harm.
func (m *Manager) forgetVolume(ctx context.Context, e *entry, name string) error {
	m.mu.Lock()
	spec, marker, own := e.spec, e.marker, e.files[m.o.Server]
	m.mu.Unlock()
	is := func(v state.StorageMarkerVolume) bool { return string(v.Name) == name }
	if own != nil && slices.ContainsFunc(own.Volumes, is) {
		if err := m.writeOwn(ctx, e, "", func(f *state.StorageServerFile) { f.Volumes = slices.DeleteFunc(f.Volumes, is) }); err != nil {
			return err
		}
	}
	if shared(spec) || !slices.ContainsFunc(marker.Volumes, is) {
		return nil
	}
	return m.put(ctx, e, "", without(marker, name), nil)
}

func (m *Manager) empty(ctx context.Context, name string, storage state.StorageID) error {
	ctx, cancel := context.WithTimeout(ctx, emptyTimeout)
	defer cancel()
	defer m.writeInto(name)()
	_, err := m.run(ctx, storagevol.Helper{Command: storagevol.Command{Verb: storagevol.VerbEmpty}, Target: &storagevol.Place{Name: name, Storage: storage}}, nil)
	if err != nil {
		return err
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if e := m.entries[storage]; e != nil && e.probe != nil {
		p := *e.probe
		p.Folders = slices.Clone(p.Folders)
		for i := range p.Folders {
			p.Folders[i].Empty = p.Folders[i].Empty || p.Folders[i].Name == name
		}
		e.probe = &p
	}
	return nil
}

// EmptyVolume deletes everything in a volume's folder (backup.Storages).
func (m *Manager) EmptyVolume(ctx context.Context, v docker.Volume) error {
	e, unlock, err := m.lock(ctx, v.Storage())
	if err != nil {
		return err
	}
	gone := m.goneServers()
	m.mu.Lock()
	probe, elsewhere := e.probe, m.usedElsewhere(e, v.Name, gone)
	m.mu.Unlock()
	unlock()
	if !hasFolder(probe, v.Name) {
		return folderGone(v.Storage())
	}
	if elsewhere != "" && v.Labels[names.LabelHelper] == "" {
		return fmt.Errorf("%w: %s", ErrUsedElsewhere, elsewhere)
	}
	return m.empty(ctx, v.Name, v.Storage())
}

// MeasureVolume is how much a volume takes on its disk, on Docker's own disk
// as well (backup.Storages).
func (m *Manager) MeasureVolume(ctx context.Context, v docker.Volume) (int64, error) {
	s, err := m.measureVolume(ctx, v)
	return s.Bytes, err
}

func (m *Manager) measureVolume(ctx context.Context, v docker.Volume) (storagevol.Size, error) {
	ctx, cancel := context.WithTimeout(ctx, measureTimeout)
	defer cancel()
	done, err := m.measure(ctx, v.Name, cancel)
	if err != nil {
		return storagevol.Size{}, err
	}
	defer done()
	l, err := m.run(ctx, storagevol.Helper{Command: storagevol.Command{Verb: storagevol.VerbMeasure}, Source: &storagevol.Place{Name: v.Name, Storage: v.Storage()}}, nil)
	if err != nil {
		return storagevol.Size{}, err
	}
	if l.Size == nil {
		return storagevol.Size{}, storagevol.ErrNoResult
	}
	return *l.Size, nil
}

// errBeingWritten: the size of a volume a helper writes into says nothing.
var errBeingWritten = errors.New("the volume is being written to")

type measurement struct {
	cancel context.CancelFunc
	done   chan struct{}
}

// measure registers the one measurement of a volume, after the one that runs.
func (m *Manager) measure(ctx context.Context, name string, cancel context.CancelFunc) (done func(), err error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for m.measuring[name] != nil {
		before := m.measuring[name].done
		m.mu.Unlock()
		select {
		case <-before:
		case <-ctx.Done():
		}
		m.mu.Lock()
		if err := ctx.Err(); err != nil {
			return nil, err
		}
	}
	if m.writing[name] > 0 {
		return nil, errBeingWritten
	}
	me := &measurement{cancel: cancel, done: make(chan struct{})}
	m.measuring[name] = me
	return func() {
		m.mu.Lock()
		delete(m.measuring, name)
		m.mu.Unlock()
		close(me.done)
	}, nil
}

// writeInto ends a running measurement of the volume, waits until its helper
// is gone and keeps new ones away until the returned function is called.
func (m *Manager) writeInto(name string) (done func()) {
	m.mu.Lock()
	m.writing[name]++
	me := m.measuring[name]
	m.mu.Unlock()
	if me != nil {
		me.cancel()
		<-me.done
	}
	return func() {
		m.mu.Lock()
		defer m.mu.Unlock()
		if m.writing[name]--; m.writing[name] == 0 {
			delete(m.writing, name)
		}
	}
}

// Throwaway makes an empty volume for one purpose on a storage. Its name is
// fixed, so what an interrupted run left behind is reused, never piled up.
func (m *Manager) Throwaway(ctx context.Context, id state.StorageID, purpose string) (docker.Volume, error) {
	key := purpose
	if spec, ok := m.declared(id); ok && shared(spec) {
		key += ":" + string(m.o.Server) // another server may do the same work there now
	}
	name := names.StorageThrowaway(id, key)
	if !m.take(name) {
		return docker.Volume{}, errors.New("the storage is already used for the same kind of work")
	}
	v, err := m.throwaway(ctx, id, name, purpose)
	if err != nil {
		m.released(name)
	}
	return v, err
}

// take reserves a volume name for one piece of work.
func (m *Manager) take(name string) bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.working[name] {
		return false
	}
	m.working[name] = true
	return true
}

// takeWaiting is take once the work that has the name is over.
func (m *Manager) takeWaiting(ctx context.Context, name string) bool {
	ctx, cancel := context.WithTimeout(ctx, deleteWait)
	defer cancel()
	t := time.NewTicker(100 * time.Millisecond)
	defer t.Stop()
	for !m.take(name) {
		select {
		case <-ctx.Done():
			return false
		case <-t.C:
		}
	}
	return true
}

// Working reports whether a helper may be writing into the volume, so it
// can't be deleted yet.
func (m *Manager) Working(name string) bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.working[name]
}

func (m *Manager) released(name string) {
	m.mu.Lock()
	delete(m.working, name)
	m.mu.Unlock()
}

func (m *Manager) throwaway(ctx context.Context, id state.StorageID, name, purpose string) (docker.Volume, error) {
	v, dirty, err := m.throwawayPlace(ctx, id, name, purpose)
	if err == nil && dirty {
		err = m.empty(ctx, name, id)
	}
	return v, err
}

func (m *Manager) throwawayPlace(ctx context.Context, id state.StorageID, name, purpose string) (v docker.Volume, dirty bool, err error) {
	e, unlock, err := m.lock(ctx, id)
	if err != nil {
		return docker.Volume{}, false, err
	}
	defer unlock()
	m.mu.Lock()
	probe := e.probe
	m.mu.Unlock()
	labels := docker.ManagedLabels(string(m.o.Server))
	labels[names.LabelStorage], labels[names.LabelHelper] = string(id), purpose
	v = docker.Volume{Name: name, Labels: labels, Options: m.options(e)}
	if have, exists, err := m.volume(ctx, name); err != nil {
		return docker.Volume{}, false, err
	} else if exists && !maps.Equal(have.Options, v.Options) {
		if err := m.o.Docker.RemoveVolume(ctx, name); err != nil {
			return docker.Volume{}, false, err
		}
	}
	if !hasFolder(probe, name) {
		if err := m.put(ctx, e, name, nil, nil); err != nil {
			return docker.Volume{}, false, err
		}
	}
	if err := m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: maps.Clone(labels), Options: maps.Clone(v.Options)}); err != nil {
		return docker.Volume{}, false, err
	}
	return v, hasFolder(probe, name) && !emptyFolder(probe, name), nil
}

// RemoveThrowaway deletes a throwaway volume and its data.
func (m *Manager) RemoveThrowaway(ctx context.Context, v docker.Volume) error {
	if v.Labels[names.LabelHelper] == "" || v.Labels[names.LabelVolume] != "" {
		return errors.New("not a throwaway volume")
	}
	defer m.released(v.Name)
	if err := m.EmptyVolume(ctx, v); err != nil {
		return err
	}
	err := m.o.Docker.RemoveVolume(ctx, v.Name)
	if errors.Is(err, docker.ErrNotFound) {
		return nil
	}
	return err
}
