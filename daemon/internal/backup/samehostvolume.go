package backup

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Stopped-source volume copies (D142, docs/09 R54): another platform's
// volume is read through a never-started, networkless helper that mounts
// it read-only (dockerd-guard's foreign-read class), into a file in the
// transfer folder, then extracted into the target volume with the archive
// rules of uploads. Every container using it must be stopped before the
// read and still stopped, not restarted, after it; launchroom never execs
// into, stops or changes anything of the other platform.

// foreignCopyMargin is the free space a copy leaves.
const foreignCopyMargin = 1 << 30

// errForeignVolumesOff: the host switch doesn't allow volume reads.
var errForeignVolumesOff = errors.New("copying another platform's volumes needs LR_HOST_INSPECTION=read,volumes on this server (./launchroom host-inspection on --volumes)")

// volumeUsers records the containers that mount a foreign volume.
type volumeUsers map[string]string // id → StartedAt

// stoppedUsers lists the containers using the volume and refuses while
// one runs (or is paused or restarting).
func (e *Engine) stoppedUsers(ctx context.Context, volume string) (volumeUsers, error) {
	f := e.o.SameHost.Foreign
	list, err := f.ForeignVolumeUsers(ctx, volume)
	if err != nil {
		return nil, err
	}
	users := volumeUsers{}
	var running []string
	for _, c := range list {
		name := strings.TrimPrefix(firstContainerName(c.Names, c.ID), "/")
		if c.State != "exited" && c.State != "created" && c.State != "dead" {
			running = append(running, name)
			continue
		}
		info, err := f.ForeignContainer(ctx, c.ID)
		if err != nil {
			return nil, err
		}
		if info.State.Running {
			running = append(running, name)
			continue
		}
		users[c.ID] = info.State.StartedAt
	}
	if len(running) > 0 {
		slices.Sort(running)
		return nil, fmt.Errorf("%s uses %s and is running. Stop it on the platform that runs it, then copy again", strings.Join(running, ", "), volume)
	}
	return users, nil
}

func firstContainerName(names []string, id string) string {
	if len(names) > 0 {
		return names[0]
	}
	return id[:min(12, len(id))]
}

// unchangedUsers reports the first container that started (or appeared)
// since before.
func (e *Engine) unchangedUsers(ctx context.Context, volume string, before volumeUsers) error {
	after, err := e.stoppedUsers(ctx, volume)
	if err != nil {
		return fmt.Errorf("the copy was discarded: %w", err)
	}
	for id, started := range after {
		if was, ok := before[id]; !ok || was != started {
			c, err := e.o.SameHost.Foreign.ForeignContainer(ctx, id)
			name := id[:min(12, len(id))]
			if err == nil {
				name = strings.TrimPrefix(c.Name, "/")
			}
			return fmt.Errorf("%s started during the copy, so the copy was discarded. Stop it and copy again", name)
		}
	}
	return nil
}

// checkForeignVolume refuses volumes the copy never reads: another
// driver, driver options (a bound host folder). dockerd-guard refuses
// launchroom's and the install's own (and checks this again).
func (e *Engine) checkForeignVolume(ctx context.Context, name string) (int64, error) {
	sh := e.o.SameHost
	st, err := sh.Foreign.HostInspection(ctx)
	if err != nil {
		return 0, err
	}
	if !st.Read || !st.Volumes || !e.o.Now().Before(st.Until) {
		return 0, errForeignVolumesOff
	}
	v, err := sh.Foreign.ForeignVolume(ctx, name)
	switch {
	case errors.Is(err, docker.ErrNotFound):
		return 0, fmt.Errorf("the volume %s doesn't exist on this server", name)
	case errors.Is(err, docker.ErrHostInspectionOff):
		return 0, errForeignVolumesOff
	case err != nil:
		return 0, err
	case v.Driver != "local" || v.BindsHostPath:
		return 0, fmt.Errorf("the volume %s uses driver options or another driver (it may be a folder of the server); archive that folder and upload it instead", name)
	}
	sizes, err := sh.Foreign.VolumeSizes(ctx)
	if err != nil {
		return 0, err
	}
	size, ok := sizes[name]
	if !ok || size < 0 {
		size = 0
	}
	return size, nil
}

// foreignReader creates the never-started read-only helper of a foreign volume.
func (e *Engine) foreignReader(ctx context.Context, name string) (string, func(), error) {
	if err := e.o.Volumes.EnsureHelperImage(ctx); err != nil {
		return "", nil, err
	}
	labels := docker.ManagedLabels(e.o.ServerID)
	labels[names.LabelHelper] = names.HelperForeignRead
	hc := policy.BaseHostConfig()
	hc.NetworkMode = "none"
	hc.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: name, Target: names.HelperMount, ReadOnly: true}}
	id, err := e.o.Volumes.CreateContainer(ctx, &docker.ContainerCreate{
		Name: names.ForeignReadHelper(),
		Config: &container.Config{
			Image: names.VolumeHelperImage, Labels: labels,
			Cmd: []string{"/launchroom-volume-helper"}, NetworkDisabled: true,
		},
		HostConfig: hc,
	})
	if err != nil {
		return "", nil, err
	}
	return id, func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		_ = e.o.Volumes.RemoveContainer(rctx, id)
	}, nil
}

// sweepForeignReaders removes foreign-read helpers an interrupted copy
// left (copies hold the heavy slot, so none is in use).
func (e *Engine) sweepForeignReaders(ctx context.Context) {
	cs, err := e.o.Volumes.ListContainers(ctx, map[string]string{names.LabelHelper: names.HelperForeignRead})
	if err != nil {
		return
	}
	for _, c := range cs {
		_ = e.o.Volumes.RemoveContainer(ctx, c.ID)
	}
}

// readForeignVolume copies the stopped foreign volume into a file of the
// transfer folder and returns its path (the caller removes it).
func (e *Engine) readForeignVolume(ctx context.Context, task state.TaskID, name string, size int64, logf Logf, progress Progress) (string, int64, error) {
	if free, ok := e.free(); ok && free < 2*size+foreignCopyMargin {
		return "", 0, fmt.Errorf("the volume %s holds %s; this server needs %s free for the copy and has %s", name, humanBytes(size), humanBytes(2*size+foreignCopyMargin), humanBytes(free))
	}
	users, err := e.stoppedUsers(ctx, name)
	if err != nil {
		return "", 0, err
	}
	e.sweepForeignReaders(ctx)
	hid, remove, err := e.foreignReader(ctx, name)
	if err != nil {
		return "", 0, err
	}
	defer remove()
	if err := os.MkdirAll(e.o.TransferDir, 0o700); err != nil {
		return "", 0, err
	}
	path := transfer.PartPath(e.o.TransferDir, task)
	f, err := os.OpenFile(path, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0o600) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return "", 0, err
	}
	logf("Reading the volume %s (read-only, its containers stopped)", name)
	src, err := e.o.Volumes.StreamFromContainer(ctx, hid, names.HelperMount)
	if err != nil {
		_ = f.Close()
		return "", 0, err
	}
	limit := 2*size + foreignCopyMargin
	in := &progressReader{r: io.LimitReader(src, limit+1), tick: func(n int64) { progress("Reading " + transfer.HumanBytes(n)) }}
	n, err := io.Copy(f, in)
	_ = src.Close()
	if cerr := f.Close(); err == nil {
		err = cerr
	}
	if err == nil && n > limit {
		err = fmt.Errorf("the volume %s grew past %s while it was read", name, humanBytes(limit))
	}
	if err == nil {
		err = e.unchangedUsers(ctx, name, users)
	}
	if err != nil {
		transfer.Remove(e.o.TransferDir, task)
		return "", 0, err
	}
	return path, n, nil
}

// free is the transfer folder's free space.
func (e *Engine) free() (int64, bool) {
	if e.o.Free == nil {
		return 0, false
	}
	return e.o.Free(e.o.TransferDir)
}

// importForeignVolume runs a volume_import with a foreignVolume source
// into the target volume vol.
func (e *Engine) importForeignVolume(ctx context.Context, task state.TaskID, spec *state.VolumeImportSpec, vol docker.Volume, root volumeRoot, res *state.DataImportResult, start time.Time, logf Logf, progress Progress) (*state.DataImportResult, error) {
	if e.o.SameHost == nil || e.o.SameHost.Foreign == nil {
		return nil, errForeignVolumesOff
	}
	name := string(spec.ForeignVolume)
	size, err := e.checkForeignVolume(ctx, name)
	if err != nil {
		return nil, err
	}
	path, read, err := e.readForeignVolume(ctx, task, name, size, logf, progress)
	if err != nil {
		return nil, err
	}
	defer transfer.Remove(e.o.TransferDir, task)
	logf("Read %s from %s", humanBytes(read), name)

	// The archive's first component is the helper's mount folder (data/).
	opts := archiveOptions{Strip: 1, Owner: spec.Owner, DefaultOwner: root.owner, RootMode: root.mode, MaxBytes: 2*read + foreignCopyMargin}
	progress("Checking the copy")
	stats, err := convertArchive(io.Discard, path, opts)
	if err != nil {
		return nil, err
	}
	res.Format, res.ReadBytes = stats.Format, read
	if spec.Owner != nil {
		res.RootOwner = &state.FileOwner{UID: spec.Owner.UID, GID: spec.Owner.GID}
	}
	if err := e.fits(ctx, vol, stats.Bytes); err != nil {
		return nil, err
	}
	if err := e.waitIdle(ctx, vol, logf); err != nil {
		return nil, err
	}
	e.sweepHelpers(ctx)
	if spec.Replace {
		logf("Emptying volume %s", spec.Volume)
		if err := e.emptyVolume(ctx, vol, "import again"); err != nil {
			return nil, err
		}
	}
	hid, remove, err := e.helper(ctx, vol, false)
	if err != nil {
		return nil, err
	}
	defer remove()
	progress("Importing")
	logf("Extracting %d entries (%s) into volume %s", stats.Files, humanBytes(stats.Bytes), spec.Volume)
	if err := e.extractInto(ctx, hid, path, opts); err != nil {
		return nil, err
	}
	res.Empty = stats.Files == 0 && (spec.Replace || root.empty)
	res.Files, res.SizeBytes = stats.Files, stats.Bytes
	if stats.Skipped > 0 {
		res.Warnings = []string{fmt.Sprintf("Skipped %d named pipes", stats.Skipped)}
	}
	res.DurationMs = e.o.Now().Sub(start).Milliseconds()
	logf("Copied %d entries (%s) from %s", stats.Files, humanBytes(stats.Bytes), name)
	// Reading them would need a helper with more rights on that volume.
	res.FileDetails = &state.FileDetails{Missing: state.DetailsNotCopied}
	logf("Only the files were copied, not their details (content types and other data programs attach to files)")
	return res, nil
}

// extractInto converts the archive at path again and streams it into the
// volume helper hid.
func (e *Engine) extractInto(ctx context.Context, hid, path string, opts archiveOptions) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	pr, pw := io.Pipe()
	convDone := make(chan error, 1)
	go func() {
		_, err := convertArchive(pw, path, opts)
		_ = pw.CloseWithError(err)
		convDone <- err
	}()
	putErr := e.o.Volumes.StreamToContainer(ctx, hid, "/", pr)
	_ = pr.CloseWithError(errStoppedReading)
	if putErr != nil {
		cancel()
	}
	convErr := <-convDone
	switch {
	case convErr != nil && !errors.Is(convErr, errStoppedReading):
		return fmt.Errorf("%w (the volume is incomplete; import again)", convErr)
	case putErr != nil:
		return fmt.Errorf("backup: extracting into the volume (it is incomplete; import again): %w", putErr)
	}
	return nil
}
