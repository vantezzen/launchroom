package storage

import (
	"archive/tar"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const folderRoot = names.StorageFolder + "/"

// setupTar is what the setup helper unpacks: the launchroom folder, one new
// volume folder at most, then the marker or this server's own file. The
// marker of now is written as the previous one first, because unpacking isn't
// atomic.
func setupTar(folder string, previous, marker *state.StorageMarker, own *state.StorageServerFile, at time.Time) ([]byte, error) {
	var buf bytes.Buffer
	w := tar.NewWriter(&buf)
	dir := func(name string) error {
		return w.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: name, Mode: 0o755, ModTime: at})
	}
	file := func(name string, v any, limit int) error {
		b, err := json.Marshal(v)
		if err != nil {
			return err
		}
		if len(b) > limit {
			return errors.New("the storage has too many volumes")
		}
		if err := w.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: folderRoot + name, Mode: 0o644, Size: int64(len(b)), ModTime: at}); err != nil {
			return err
		}
		_, err = w.Write(b)
		return err
	}
	if err := dir(folderRoot); err != nil {
		return nil, err
	}
	if folder != "" {
		if err := dir(folderRoot + folder + "/"); err != nil {
			return nil, err
		}
	}
	if previous != nil {
		if err := file(storagevol.MarkerPreviousFile, previous, storagevol.MaxMarkerBytes); err != nil {
			return nil, err
		}
	}
	if marker != nil {
		if err := file(storagevol.MarkerFile, marker, storagevol.MaxMarkerBytes); err != nil {
			return nil, err
		}
	}
	if own != nil {
		if err := file(names.StorageServerFile(own.Server), own, storagevol.MaxServerFileBytes); err != nil {
			return nil, err
		}
	}
	if err := w.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// anonymous: a number the kernel gives out per mount (btrfs, network
// filesystems), not a disk's.
func anonymous(d state.DeviceNumber) bool { return strings.HasPrefix(string(d), "0:") }

// sameFilesystem compares two probes of a storage. A btrfs disk that nothing
// holds is mounted anew for each probe and has another number every time.
func sameFilesystem(kind state.StorageKind, a, b *storagevol.Probe) bool {
	if kind == state.StorageDisk && anonymous(a.Device) && anonymous(b.Device) {
		return a.UUID != "" && a.UUID == b.UUID
	}
	if kind == state.StorageNFS {
		// The kernel numbers every mount anew, and the server's address was
		// just checked: what is read back afterwards decides.
		return true
	}
	return a.Device == b.Device
}

// put unpacks a folder, a marker and this server's file (each optional) and
// makes sure they arrived on the filesystem that was checked. The caller
// holds e.op.
func (m *Manager) put(ctx context.Context, e *entry, folder string, marker *state.StorageMarker, own *state.StorageServerFile) error {
	m.mu.Lock()
	spec, before, previous := e.spec, e.probe, e.marker
	m.mu.Unlock()
	switch {
	case marker == nil:
		previous = nil
	case previous == nil:
		previous = marker
	}
	b, err := setupTar(folder, previous, marker, own, m.o.Now())
	if err != nil {
		return err
	}
	defer m.mounting(spec.Kind)()
	if err := m.upload(ctx, spec, b); err != nil {
		return fmt.Errorf("write to the storage: %w", err)
	}
	if st := m.checkLocked(ctx, e); st != state.StorageReady {
		if err := ctx.Err(); err != nil {
			return err
		}
		m.mu.Lock()
		defer m.mu.Unlock()
		return notReady(&spec, st, e.message)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	switch {
	case before != nil && !sameFilesystem(spec.Kind, before, e.probe):
		return errors.New("the storage's mount changed while it was written")
	case folder != "" && !hasFolder(e.probe, folder):
		return errors.New("the new folder didn't arrive on the storage")
	case marker != nil && !sameMarker(e.marker, marker):
		return errors.New("the marker didn't arrive on the storage")
	case own != nil && (e.ownLost || !sameFile(e.files[own.Server], own)):
		return errors.New("this server's file didn't arrive on the storage")
	}
	return nil
}

// upload unpacks b on the storage. Docker mounts it for that, so a share gets
// a limit of its own: an upload that hangs must not hold the storage forever.
func (m *Manager) upload(ctx context.Context, spec state.StorageSpec, b []byte) error {
	if spec.Remote() {
		var cancel context.CancelFunc
		ctx, cancel = context.WithTimeout(ctx, uploadTimeout)
		defer cancel()
	}
	return m.o.Tools.Upload(ctx, storagevol.Helper{Storage: spec.ID}, b)
}

func sameMarker(a, b *state.StorageMarker) bool {
	return a != nil && b != nil && a.Version == b.Version && a.Storage == b.Storage && a.Installation == b.Installation && a.Server == b.Server &&
		slices.Equal(a.Volumes, b.Volumes)
}

// replaceMarker gives a disk another identity: a take-over or a fork. Each
// file is written and flushed on its own, so that a crash at any moment leaves
// either the old marker or the new one:
//
//  1. .storage.previous = the old marker
//  2. .storage = the new marker
//  3. .storage.previous = the new marker
//
// A file that is cut off while it is replaced leaves the other one, which is
// the old marker in 1 and 2 and the new one in 3. The caller holds e.op.
func (m *Manager) replaceMarker(ctx context.Context, e *entry, spec state.StorageSpec, p *storagevol.Probe, next *state.StorageMarker) error {
	old, _ := p.ReadMarker()
	write := func(previous, marker *state.StorageMarker) error {
		b, err := setupTar("", previous, marker, nil, m.o.Now())
		if err != nil {
			return err
		}
		defer m.mounting(spec.Kind)()
		if err := m.upload(ctx, spec, b); err != nil {
			return fmt.Errorf("write to the storage: %w", err)
		}
		l := m.look(ctx, e, spec)
		if err := ctx.Err(); err != nil {
			return err
		}
		if l.state != state.StorageReady {
			return notReady(&spec, l.state, l.msg)
		}
		if !sameFilesystem(spec.Kind, p, l.probe) {
			return errors.New("the storage's mount changed while it was written")
		}
		raw, want := l.probe.Marker, marker
		if marker == nil {
			raw, want = l.probe.MarkerPrevious, previous
		}
		if have, _ := storagevol.ParseMarker([]byte(raw)); !sameMarker(have, want) {
			return errors.New("the marker didn't arrive on the storage")
		}
		return nil
	}
	current, _ := storagevol.ParseMarker([]byte(p.Marker))
	previous, _ := storagevol.ParseMarker([]byte(p.MarkerPrevious))
	if !sameMarker(current, next) {
		if !sameMarker(previous, old) {
			if err := write(old, nil); err != nil {
				return err
			}
		}
		if err := write(nil, next); err != nil {
			return err
		}
	}
	if !sameMarker(previous, next) || !sameMarker(current, next) {
		if err := write(next, nil); err != nil {
			return err
		}
	}
	defer m.mounting(spec.Kind)()
	if st := m.checkLocked(ctx, e); st != state.StorageReady {
		m.mu.Lock()
		defer m.mu.Unlock()
		return errors.Join(ctx.Err(), notReady(&spec, st, e.message))
	}
	return nil
}

// with returns the marker with the volume named, without returns it without.
func with(m *state.StorageMarker, id state.VolumeID, name string) *state.StorageMarker {
	out := without(m, name)
	out.Volumes = append(out.Volumes, state.StorageMarkerVolume{Volume: id, Name: state.HostName(name)})
	return out
}

func without(m *state.StorageMarker, name string) *state.StorageMarker {
	out := *m
	out.Volumes = slices.DeleteFunc(slices.Clone(m.Volumes), func(v state.StorageMarkerVolume) bool { return string(v.Name) == name })
	return &out
}
