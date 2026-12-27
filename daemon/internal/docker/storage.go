package docker

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"sync"

	"github.com/moby/moby/api/pkg/stdcopy"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Volumes on a storage (D170). The NodeState decides which Docker volume is
// a service volume right now: after a move the old copy still carries the
// same volume id, so nothing may look a volume up by its label alone.

// ErrVolumeNotHere means a declared volume isn't declared or created here (yet).
var ErrVolumeNotHere = errors.New("the volume isn't on this server yet")

// VolumeMount mounts a service volume: on a storage its own folder, on
// Docker's disk the whole volume.
func VolumeMount(name state.HostName, storage state.StorageID, target string, readOnly bool) mount.Mount {
	return storagevol.Place{Name: string(name), Storage: storage}.Mount(target, readOnly)
}

// Storage is the storage a volume is on ("" for Docker's own disk).
func (v Volume) Storage() state.StorageID { return state.StorageID(v.Labels[names.LabelStorage]) }

// Mount mounts the volume (VolumeMount).
func (v Volume) Mount(target string, readOnly bool) mount.Mount {
	return VolumeMount(state.HostName(v.Name), v.Storage(), target, readOnly)
}

// VolumeRef is where a declared volume is and how Docker may run containers on it.
type VolumeRef struct {
	Name    state.HostName
	Storage state.StorageID
	// NoRestart: Docker must not restart containers on it by itself, because
	// a lost mount would leave an empty folder (storages of kind mount), and
	// a share has to be checked before every mount (kind nfs).
	NoRestart bool
}

// VolumeRefs are the declared volumes of a NodeState.
func VolumeRefs(ns *state.NodeState) map[state.VolumeID]VolumeRef {
	out := make(map[state.VolumeID]VolumeRef, len(ns.Volumes))
	for _, v := range ns.Volumes {
		out[v.ID] = RefOf(ns, v)
	}
	return out
}

// RefOf is the VolumeRef of one declared volume.
func RefOf(ns *state.NodeState, v state.VolumeSpec) VolumeRef {
	st := ns.Storage(v.Storage)
	return VolumeRef{Name: v.Name, Storage: v.Storage, NoRestart: st != nil && st.Remote()}
}

// CheckVolumePlace reports why the existing volume v isn't on the storage
// st (nil: Docker's own disk), by its label and its driver options. An entry
// that names an earlier address of a network storage is on it all the same:
// a running service keeps it, and storage.Manager replaces it at a start.
func CheckVolumePlace(v Volume, st *state.StorageSpec) error {
	if st == nil {
		if v.Storage() != "" || len(v.Options) > 0 {
			return fmt.Errorf("volume %s is on another disk than declared", v.Name)
		}
		return nil
	}
	if shape, err := storagevol.ParseOptions(v.Options); err != nil || v.Storage() != st.ID || !shape.SamePlace(storagevol.ShapeOf(st)) {
		return fmt.Errorf("volume %s is on another disk than declared", v.Name)
	}
	return nil
}

// VolumeLister lists managed volumes (Client.ListVolumes).
type VolumeLister interface {
	ListVolumes(ctx context.Context) ([]Volume, error)
}

// DeclaredVolume is the Docker volume the NodeState names for id. An old
// copy of the volume is never returned.
func DeclaredVolume(ctx context.Context, d VolumeLister, ns *state.NodeState, id state.VolumeID) (Volume, error) {
	if ns == nil {
		return Volume{}, ErrVolumeNotHere
	}
	spec, ok := ns.Volume(id)
	if !ok {
		return Volume{}, ErrVolumeNotHere
	}
	vols, err := d.ListVolumes(ctx)
	if err != nil {
		return Volume{}, err
	}
	for _, v := range vols {
		if v.Name != string(spec.Name) {
			continue
		}
		if v.Labels[names.LabelVolume] != string(id) {
			return Volume{}, fmt.Errorf("volume %s carries another id than %s", v.Name, id)
		}
		return v, CheckVolumePlace(v, ns.Storage(spec.Storage))
	}
	return Volume{}, ErrVolumeNotHere
}

// DeclaredVolumes finds the volumes a task works on. Everything outside the
// reconciler looks service volumes up through it.
type DeclaredVolumes struct {
	NodeState func() *state.NodeState
	// Ready says why a volume on a storage can't be used now (nil func: this
	// server has no storages).
	Ready func(ctx context.Context, v state.VolumeSpec) error
}

// Find is DeclaredVolume with the storage checked.
func (dv DeclaredVolumes) Find(ctx context.Context, d VolumeLister, id state.VolumeID) (Volume, error) {
	var ns *state.NodeState
	if dv.NodeState != nil {
		ns = dv.NodeState()
	}
	v, err := DeclaredVolume(ctx, d, ns, id)
	if err != nil || v.Storage() == "" {
		return v, err
	}
	if dv.Ready == nil {
		return Volume{}, errors.New("this server has no storages")
	}
	spec, _ := ns.Volume(id)
	return v, dv.Ready(ctx, spec)
}

// HelperOutput follows the output of a storage helper until it ends and
// calls fn with every line of stdout. Unlike StreamLogs it asks for no
// timestamps, which Docker also puts in the middle of lines above 16 KiB.
func (e *Engine) HelperOutput(ctx context.Context, id string, fn func(line []byte)) error {
	if err := e.mustOwnContainer(ctx, id); err != nil {
		return err
	}
	rc, err := e.api.ContainerLogs(ctx, id, client.ContainerLogsOptions{ShowStdout: true, Follow: true})
	if err != nil {
		return wrap("container logs", err)
	}
	defer func() { _ = rc.Close() }()
	w := &lineWriter{fn: fn}
	if _, err := stdcopy.StdCopy(w, io.Discard, rc); err != nil {
		return fmt.Errorf("docker: read logs: %w", err)
	}
	if len(w.buf) > 0 {
		fn(w.buf)
	}
	return ctx.Err()
}

// HelperAttached starts a storage helper with launchroomd attached to it, so
// that what it reads and prints goes through no log: in is its input (nil:
// none), fn gets every line of stdout. An error of fn ends it.
func (e *Engine) HelperAttached(ctx context.Context, id string, in io.Reader, fn func(line []byte) error) error {
	if err := e.mustOwnContainer(ctx, id); err != nil {
		return err
	}
	hr, err := e.api.ContainerAttach(ctx, id, client.ContainerAttachOptions{Stream: true, Stdin: in != nil, Stdout: true})
	if err != nil {
		return wrap("attach", err)
	}
	var once sync.Once
	closeConn := func() { once.Do(hr.Close) }
	defer closeConn()
	defer context.AfterFunc(ctx, closeConn)()
	if err := e.StartContainer(ctx, id); err != nil {
		return err
	}
	if in != nil {
		go func() { // ends with the caller's reader, or with the connection
			_, _ = io.Copy(hr.Conn, in)
			_ = hr.CloseWrite()
		}()
	}
	var failed error
	w := &lineWriter{}
	w.fn = func(line []byte) {
		if failed == nil {
			if failed = fn(line); failed != nil {
				closeConn()
			}
		}
	}
	_, err = stdcopy.StdCopy(w, io.Discard, hr.Reader)
	switch {
	case failed != nil:
		return failed
	case ctx.Err() != nil:
		return ctx.Err()
	case err != nil:
		return fmt.Errorf("docker: attached helper: %w", err)
	}
	return nil
}

// maxHelperLine is more than the largest marker takes as JSON in JSON.
const maxHelperLine = 4 << 20

type lineWriter struct {
	buf []byte
	fn  func([]byte)
}

func (w *lineWriter) Write(p []byte) (int, error) {
	w.buf = append(w.buf, p...)
	for {
		i := bytes.IndexByte(w.buf, '\n')
		if i < 0 {
			break
		}
		w.fn(w.buf[:i])
		w.buf = w.buf[i+1:]
	}
	if len(w.buf) > maxHelperLine {
		return 0, errors.New("a line is too long")
	}
	return len(p), nil
}
