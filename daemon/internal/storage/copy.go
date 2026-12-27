package storage

import (
	"context"
	"errors"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// refusal is why a copy doesn't run, for the result.
type copyRefusal struct {
	r   state.VolumeCopyRefusal
	msg string
}

func (c *copyRefusal) Error() string { return c.msg }

func refuseCopy(r state.VolumeCopyRefusal, msg string) error { return &copyRefusal{r: r, msg: msg} }

// CopyLog receives the lines of the task log.
type CopyLog func(format string, args ...any)

// Copy does one pass of moving a volume (contract §5.2). A refusal is a
// result and an error; the source is unchanged either way.
func (m *Manager) Copy(ctx context.Context, s *state.VolumeCopySpec, logf CopyLog, progress func(state.CopyProgress)) (*state.VolumeCopyResult, error) {
	start := m.o.Now()
	res := &state.VolumeCopyResult{Pass: s.Pass}
	err := m.copy(ctx, s, res, logf, progress)
	res.DurationMs = m.o.Now().Sub(start).Milliseconds()
	var r *copyRefusal
	if errors.As(err, &r) {
		res.Refusal, res.Verified = r.r, false
		return res, err
	}
	if err != nil {
		return nil, err
	}
	return res, nil
}

func (m *Manager) copy(ctx context.Context, s *state.VolumeCopySpec, res *state.VolumeCopyResult, logf CopyLog, progress func(state.CopyProgress)) error {
	select {
	case m.copying <- struct{}{}:
	default:
		logf("Waiting for another copy on this server to finish")
		select {
		case m.copying <- struct{}{}:
		case <-ctx.Done():
			return ctx.Err()
		}
	}
	defer func() { <-m.copying }()
	// Taken before the NodeState is read: a deletion of the target requested
	// from here on waits until this copy and its helper are gone.
	target := string(s.Target.Name)
	if !m.take(target) {
		return errors.New("the target is being worked on")
	}
	defer m.released(target)
	defer m.writeInto(target)()
	// A copy a killed launchroomd left behind must not write next to this one.
	m.o.Tools.Sweep(ctx)

	for _, l := range []state.VolumeLocation{s.Source, s.Target} {
		if err := m.locationReady(ctx, l.Storage); err != nil {
			return err
		}
	}
	if err := m.copyDeclared(s); err != nil {
		return err
	}
	if err := m.sourceFree(ctx, s); err != nil {
		return err
	}
	src, ok, err := m.volume(ctx, string(s.Source.Name))
	switch {
	case err != nil:
		return err
	case !ok:
		return refuseCopy(state.CopySourceNotDeclared, "the volume isn't on this server")
	}
	if err := m.checkPlace(src, s, s.Source.Storage); err != nil {
		return refuseCopy(state.CopySourceNotDeclared, err.Error())
	}
	fresh, err := m.copyTarget(ctx, s)
	if err != nil {
		return err
	}

	now, clockErr := m.reading()
	if clockErr != nil {
		m.o.Log.Warn("clock", "err", clockErr)
	}
	key := string(s.Source.Name) + ">" + string(s.Target.Name)
	last, have := m.fences()[key]
	network := m.networkSource(s.Source.Storage)
	var from time.Time
	switch {
	case network:
		logf("The source is a network share: comparing the content of every file")
	case have && clockErr == nil && last.sameClock(now):
		from = last.At
	case !fresh:
		logf("Comparing the content of every file: no usable time of an earlier copy")
	}

	line, err := m.runCopy(ctx, s, from, progress)
	if err != nil {
		return err
	}
	out := line.Copy
	if out == nil {
		return storagevol.ErrNoResult
	}
	res.SourceBytes, res.Files, res.CopiedBytes = out.SourceBytes, out.Files, out.CopiedBytes
	for _, d := range out.Details {
		logf("%s", d)
	}
	if out.Refusal != "" {
		if out.Refusal == state.CopyNoSpace || out.Refusal == state.CopySpaceRanOut {
			res.NeededBytes, res.FreeBytes = &out.NeededBytes, &out.FreeBytes
		}
		return refuseCopy(out.Refusal, refusalText(out.Refusal))
	}
	res.Verified = s.Pass == state.CopyFinal && out.Verified
	if s.Pass == state.CopyFinal && !out.Verified {
		return errors.New("the final pass ended without comparing both sides")
	}
	// The fence moves only behind a pass that completed on an unchanged clock.
	end, err := m.reading()
	if err != nil || network || clockErr != nil || !end.sameClock(now) {
		return m.saveFence(key, nil)
	}
	return m.saveFence(key, &now)
}

func refusalText(r state.VolumeCopyRefusal) string {
	switch r {
	case state.CopyNoSpace:
		return "the data doesn't fit on the target"
	case state.CopySpaceRanOut:
		return "the target ran out of space while copying"
	case state.CopySourceChanged:
		return "the data changed during the final copy"
	case state.CopyUnsupportedFiles:
		return "some files can't be copied faithfully"
	case state.CopyTargetDiffers:
		return "the target didn't return what was written to it"
	}
	return string(r)
}

// notUsable: "missing" only says that the right disk isn't there. A disk that
// couldn't be checked, or can't be written, keeps its own reason.
func notUsable(nr *NotReadyError) error {
	if nr.State == state.StorageMissing || nr.State == state.StorageMismatch {
		return refuseCopy(state.CopyStorageMissing, nr.Message)
	}
	return nr
}

// locationReady: a storage has to be there, Docker's own disk always is.
func (m *Manager) locationReady(ctx context.Context, id state.StorageID) error {
	if id == "" {
		return nil
	}
	_, unlock, err := m.lock(ctx, id)
	if err != nil {
		var nr *NotReadyError
		if errors.As(err, &nr) {
			return notUsable(nr)
		}
		return err
	}
	unlock()
	return nil
}

// copyDeclared: the NodeState names the volume at the source and nothing at
// the target, so a late task can't write into data a service uses.
func (m *Manager) copyDeclared(s *state.VolumeCopySpec) error {
	ns := m.nodeState()
	if ns == nil {
		return refuseCopy(state.CopySourceNotDeclared, "this server has no desired state yet")
	}
	for _, v := range ns.Volumes {
		if v.Name == s.Target.Name {
			return refuseCopy(state.CopyTargetDeclared, "the target is already in use")
		}
	}
	v, ok := ns.Volume(s.Volume)
	if !ok || v.Name != s.Source.Name || v.Storage != s.Source.Storage {
		return refuseCopy(state.CopySourceNotDeclared, "the volume is somewhere else by now")
	}
	m.mu.Lock()
	deleted := m.deleted[string(s.Target.Name)]
	m.mu.Unlock()
	if deleted {
		return refuseCopy(state.CopySourceNotDeclared, "the target was deleted")
	}
	for _, d := range ns.DeleteVolumes {
		if d.Name == s.Target.Name || d.Name == s.Source.Name {
			return refuseCopy(state.CopySourceNotDeclared, "one side of the copy is being deleted")
		}
	}
	return nil
}

// sourceFree: a final pass needs every container off the volume.
func (m *Manager) sourceFree(ctx context.Context, s *state.VolumeCopySpec) error {
	if s.Pass != state.CopyFinal {
		return nil
	}
	cs, err := m.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return err
	}
	for _, c := range docker.VolumeUsers(cs, string(s.Source.Name)) {
		if !isHelper(c) && (c.Running() || c.State == docker.StateCreated) {
			return refuseCopy(state.CopySourceInUse, "container "+c.Name+" still uses the volume")
		}
	}
	err = m.AtRest(ctx, docker.Volume{Name: string(s.Source.Name), Labels: map[string]string{names.LabelStorage: string(s.Source.Storage)}})
	var nr *NotReadyError
	switch {
	case errors.Is(err, ErrUsedElsewhere):
		return refuseCopy(state.CopySourceInUse, err.Error())
	case errors.As(err, &nr):
		return notUsable(nr)
	}
	return err
}

func (m *Manager) checkPlace(v docker.Volume, s *state.VolumeCopySpec, storage state.StorageID) error {
	if err := docker.CheckServiceVolume(v, s.Volume, docker.VolumeOwner{Service: s.Service, Environment: s.Environment}); err != nil {
		return err
	}
	if storage == "" {
		return docker.CheckVolumePlace(v, nil)
	}
	spec, _ := m.declared(storage)
	return docker.CheckVolumePlace(v, &spec)
}

// copyTarget creates the target's folder and Docker volume. fresh: nothing
// was copied there yet.
func (m *Manager) copyTarget(ctx context.Context, s *state.VolumeCopySpec) (fresh bool, err error) {
	name := string(s.Target.Name)
	labels := Labels(m.o.Server, s.Target.Storage, s.Volume, s.Service, s.Environment)
	v, exists, err := m.volume(ctx, name)
	if err != nil {
		return false, err
	}
	if exists {
		if err := m.checkPlace(v, s, s.Target.Storage); err != nil {
			return false, refuseCopy(state.CopyTargetDeclared, err.Error())
		}
	}
	if s.Target.Storage == "" {
		if exists {
			return false, nil
		}
		return true, m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels})
	}
	e, unlock, err := m.lock(ctx, s.Target.Storage)
	if err == nil {
		err = m.ensureLocked(ctx, e, name, labels, true)
		unlock()
	}
	if err != nil {
		var nr *NotReadyError
		if errors.As(err, &nr) {
			return false, notUsable(nr)
		}
		return false, err
	}
	return !exists, nil
}

// networkSource: the times of a network share come from another clock.
func (m *Manager) networkSource(id state.StorageID) bool {
	if id != "" {
		spec, _ := m.declared(id)
		return hostmounts.Network(spec.Filesystem)
	}
	t, err := m.o.Host.Table()
	if err != nil {
		return true
	}
	mnt, ok := t.At(m.o.DataRoot())
	// Docker's folder on an unusual local filesystem (overlay in a nested
	// Docker) still has this server's clock.
	return !ok || slices.Contains([]state.StorageSharing{state.SharingShared}, hostmounts.Sharing(mnt.Filesystem))
}

// runCopy runs the pass and stops it when a new NodeState changes what the
// copy is about.
func (m *Manager) runCopy(ctx context.Context, s *state.VolumeCopySpec, from time.Time, progress func(state.CopyProgress)) (storagevol.Line, error) {
	// Again, right before the first write.
	if err := errors.Join(m.copyDeclared(s), m.sourceFree(ctx, s)); err != nil {
		return storagevol.Line{}, err
	}
	cctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	stopped := make(chan struct{})
	go func() {
		defer close(stopped)
		t := time.NewTicker(declaredEvery)
		defer t.Stop()
		for {
			select {
			case <-cctx.Done():
				return
			case <-t.C:
				if err := m.copyDeclared(s); err != nil {
					cancel(err)
					return
				}
			}
		}
	}()
	h := storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbCopy, Pass: s.Pass, Fence: from},
		Source:  &storagevol.Place{Name: string(s.Source.Name), Storage: s.Source.Storage},
		Target:  &storagevol.Place{Name: string(s.Target.Name), Storage: s.Target.Storage},
	}
	line, err := m.run(cctx, h, progress)
	cause := context.Cause(cctx)
	cancel(nil)
	<-stopped
	var r *copyRefusal
	if errors.As(cause, &r) {
		return storagevol.Line{}, cause
	}
	return line, err
}

// Speed measures a storage with the disk part of the server test.
func (m *Manager) Speed(ctx context.Context, id state.StorageID) (*state.ServerTestDisk, state.ServerTestSkip, error) {
	select {
	case m.copying <- struct{}{}:
	default:
		return nil, "", errors.New("the storage can't be tested while data is copied on this server")
	}
	defer func() { <-m.copying }()
	v, err := m.Throwaway(ctx, id, speedPurpose)
	if err != nil {
		return nil, "", err
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Minute)
		defer cancel()
		if err := m.RemoveThrowaway(rctx, v); err != nil {
			m.o.Log.Warn("speed test folder not emptied", "storage", id, "err", err)
		}
	}()
	l, err := m.run(ctx, storagevol.Helper{Command: storagevol.Command{Verb: storagevol.VerbSpeed}, Target: &storagevol.Place{Name: v.Name, Storage: id}}, nil)
	if err != nil {
		return nil, "", err
	}
	if l.Speed == nil {
		return nil, "", storagevol.ErrNoResult
	}
	return l.Speed.Disk, l.Speed.Skipped, nil
}
