package backup

import (
	"archive/tar"
	"context"
	"errors"
	"fmt"
	"io"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Copies of a volume from one server to another (D170, docs/14 §13.5). The
// source sends the volume's tar while the target extracts it, reads every
// file back from its disk and compares it with what arrived. The service is
// stopped on both servers, and the source is only read.

// inUseGrace is how long the source waits for a container that is going away.
const inUseGrace = time.Minute

type streamRefusal struct {
	r   state.StreamRefusal
	err error
}

func (s *streamRefusal) Error() string { return s.err.Error() }
func (s *streamRefusal) Unwrap() error { return s.err }

func refuseStream(r state.StreamRefusal, format string, args ...any) error {
	return &streamRefusal{r: r, err: fmt.Errorf(format, args...)}
}

func refusalOf(err error) state.StreamRefusal {
	var r *streamRefusal
	switch {
	case errors.As(err, &r):
		return r.r
	case errors.Is(err, transfer.ErrStreamDiffers):
		return state.StreamDiffers
	}
	return ""
}

// SendVolume runs a volume_export task that another server reads.
func (e *Engine) SendVolume(ctx context.Context, spec *state.VolumeExportSpec, logf Logf, progress Progress) (*state.DataExportResult, error) {
	if e.o.Streams == nil || e.o.Volumes == nil || e.o.Attributes == nil {
		return nil, fmt.Errorf("backup: copies between servers: %w", ErrUnsupported)
	}
	start := e.o.Now()
	vol, err := e.findVolume(ctx, spec.Volume)
	if err != nil {
		return nil, err
	}
	if err := e.unused(ctx, vol, inUseGrace); err != nil {
		return nil, err
	}
	e.sweepHelpers(ctx)
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	out, err := transfer.NewStreamWriter(ctx, e.o.Streams, spec.Transfer, e.o.StreamTimes, func(done, _ int64) { progress("Sending " + transfer.HumanBytes(done)) })
	if err != nil {
		return nil, err
	}
	hid, remove, err := e.helper(ctx, vol, true)
	if err != nil {
		return nil, err
	}
	defer remove()
	logf("Reading volume %s", spec.Volume)
	progress("Reading the volume")
	list, details := e.readDetails(ctx, vol, e.prepareDetails(ctx), logf)
	defer list.close()
	var stats archiveStats
	x := tarExtras{stats: &stats}
	if list != nil && list.files > 0 {
		if x.join, err = newAttributeJoin(list); err != nil {
			return nil, err
		}
	}
	src, err := e.o.Volumes.StreamFromContainer(ctx, hid, names.HelperMount)
	if err != nil {
		return nil, err
	}
	defer func() { _ = src.Close() }()
	if err := errors.Join(rerootVolumeTar(out, src, x), out.Close()); err != nil {
		return nil, err
	}
	if x.join != nil {
		if err := x.join.finish(details, logf); err != nil {
			return nil, err
		}
	}
	// What ran meanwhile may have changed files that were already read.
	if err := e.unused(ctx, vol, 0); err != nil {
		return nil, err
	}
	if stats.Skipped > 0 {
		logf("Skipped %d named pipes", stats.Skipped)
	}
	r := out.Result()
	logf("Sent %d entries (%s)", stats.Files, humanBytes(stats.Bytes))
	return &state.DataExportResult{
		Format: state.FormatTar, SizeBytes: r.SizeBytes, Chunks: r.Chunks, SHA256: state.SHA256Hex(r.SHA256),
		Files: stats.Files, ContentBytes: stats.Bytes, FileDetails: details, DurationMs: e.o.Now().Sub(start).Milliseconds(),
	}, nil
}

// unused refuses while a container has the volume. launchroomd's own helpers
// that measure it only read.
func (e *Engine) unused(ctx context.Context, vol docker.Volume, grace time.Duration) error {
	deadline := time.Now().Add(grace)
	for {
		users, err := e.users(ctx, vol.Name)
		if err != nil {
			return err
		}
		users = slices.DeleteFunc(users, func(c docker.Container) bool { return c.Labels[names.LabelHelper] == names.HelperStorageData })
		if len(users) == 0 {
			err := e.atRest(ctx, vol)
			if errors.Is(err, storage.ErrUsedElsewhere) {
				return refuseStream(state.StreamSourceInUse, "%w", err)
			}
			return err
		}
		if !time.Now().Before(deadline) {
			return refuseStream(state.StreamSourceInUse, "%d container(s) still use the volume, %s among them", len(users), users[0].Name)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(e.o.PollEvery):
		}
	}
}

// ReceiveVolume runs a volume_import task that reads what another server
// sends. Whatever was in the volume is replaced; a second attempt starts over.
func (e *Engine) ReceiveVolume(ctx context.Context, attempt int, spec *state.VolumeImportSpec, logf Logf, progress Progress) (*state.DataImportResult, error) {
	if e.o.Streams == nil || e.o.Volumes == nil || e.o.Attributes == nil {
		return nil, fmt.Errorf("backup: copies between servers: %w", ErrUnsupported)
	}
	start := e.o.Now()
	vol, err := e.findVolume(ctx, spec.Volume)
	if err != nil {
		return nil, err
	}
	// Before anything is written: without the helper nothing can be verified.
	if err := e.prepareDetails(ctx); err != nil {
		return nil, fmt.Errorf("backup: the copy couldn't be verified on this server: %w", err)
	}
	if err := e.roomFor(ctx, vol, spec.Stream.ExpectBytes); err != nil {
		return nil, err
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	in, err := transfer.OpenStream(ctx, e.o.Streams, *spec.Stream, attempt, e.o.StreamTimes)
	if err != nil {
		return nil, err
	}
	if err := e.waitIdle(ctx, vol, logf); err != nil {
		return nil, err
	}
	e.sweepHelpers(ctx)
	progress("Emptying the volume")
	if err := e.emptyVolume(ctx, vol, "copy again"); err != nil {
		return nil, err
	}
	keep := e.collectAttributes()
	defer keep.close()
	written, err := e.newFileList()
	if err != nil {
		return nil, err
	}
	defer written.close()
	logf("Waiting for the other server")
	progress("Waiting for the other server")
	in.Start(ctx)
	defer in.Close()
	stats, err := e.extractStream(ctx, vol, in, archiveOptions{
		Keep: keep, Volume: true, MaxBytes: state.MaxTransferBytes,
		Written: func(name string, size int64, sum storagevol.ContentSum) error {
			return written.add(storagevol.FileContent{Path: []byte(name), Size: size, Sum: sum[:]})
		},
	}, func(done int64) {
		progress(fmt.Sprintf("Copying %s of %s", transfer.HumanBytes(done), transfer.HumanBytes(max(done, spec.Stream.ExpectBytes))))
	})
	if err != nil {
		return nil, err
	}
	logf("Received %d entries (%s)", stats.Files, humanBytes(stats.Bytes))
	r := in.Result()
	res := &state.DataImportResult{
		Mode: spec.Mode, Format: state.FormatTar, Empty: stats.Files == 0, Files: stats.Files, ContentBytes: stats.Bytes,
		SizeBytes: r.SizeBytes, ReadBytes: r.SizeBytes, Chunks: r.Chunks, SHA256: state.SHA256Hex(r.SHA256),
	}
	if res.FileDetails, err = e.writeDetails(ctx, vol, keep, logf); err != nil {
		return nil, err
	}
	if err := e.verifyStream(ctx, vol, written, stats.Bytes, logf, progress); err != nil {
		return nil, err
	}
	res.Verified = true
	res.DurationMs = e.o.Now().Sub(start).Milliseconds()
	return res, nil
}

// extractStream writes the tar of in into the volume. It succeeds only when
// the stream's end was confirmed; until then Docker's archive stays open.
func (e *Engine) extractStream(ctx context.Context, vol docker.Volume, in *transfer.StreamReader, opts archiveOptions, progress func(int64)) (archiveStats, error) {
	hid, remove, err := e.helper(ctx, vol, false)
	if err != nil {
		return archiveStats{}, err
	}
	defer remove() // before attributes are set: nothing else may use the volume then
	var read int64
	counted := io.TeeReader(in, writerFunc(func(p []byte) (int, error) {
		if read += int64(len(p)); read>>23 != (read-int64(len(p)))>>23 {
			progress(read)
		}
		return len(p), nil
	}))
	pr, pw := io.Pipe()
	type converted struct {
		stats archiveStats
		err   error
	}
	done := make(chan converted, 1)
	go func() {
		c := newConverter(pw, opts)
		err := c.tar(counted)
		if err == nil {
			_, err = io.Copy(io.Discard, counted)
		}
		if err == nil {
			err = c.tw.Close()
		}
		_ = pw.CloseWithError(err)
		done <- converted{c.stats, err}
	}()
	putErr := e.o.Volumes.StreamToContainer(ctx, hid, "/", pr)
	_ = pr.CloseWithError(errStoppedReading)
	if putErr != nil {
		in.Stop() // the converter may be waiting for the other server
	}
	c := <-done
	switch {
	case ctx.Err() != nil:
		return c.stats, ctx.Err()
	case errors.Is(c.err, tar.ErrHeader) || errors.Is(c.err, io.ErrUnexpectedEOF):
		// The digest is known only at the end, but damage can break the
		// archive before.
		return c.stats, refuseStream(state.StreamDiffers, "it arrived damaged: %w", c.err)
	case c.err != nil && !errors.Is(c.err, errStoppedReading) && !errors.Is(c.err, context.Canceled):
		return c.stats, c.err
	case noSpace(putErr):
		return c.stats, refuseStream(state.StreamNoSpace, "the disk is full: %w", putErr)
	case putErr != nil:
		return c.stats, fmt.Errorf("backup: writing the volume: %w", putErr)
	case c.err != nil:
		return c.stats, errors.New("backup: writing the volume ended early")
	}
	return c.stats, nil
}

func noSpace(err error) bool {
	if err == nil {
		return false
	}
	msg := strings.ToLower(err.Error())
	return strings.Contains(msg, "no space left on device") || strings.Contains(msg, "disk quota exceeded")
}

// roomFor refuses a copy that can't fit. What the volume holds now is
// deleted first, so it counts as free.
func (e *Engine) roomFor(ctx context.Context, vol docker.Volume, need int64) error {
	free, ok := int64(0), false
	switch {
	case vol.Storage() != "" && e.o.Storages != nil:
		free, ok = e.o.Storages.Free(vol.Storage())
	case vol.Storage() == "" && e.o.StageFree != nil:
		free, ok = e.o.StageFree()
	}
	if !ok || free >= need+transfer.DiskMargin {
		return nil
	}
	if e.o.Storages != nil {
		mctx, cancel := context.WithTimeout(ctx, measureTimeout)
		defer cancel()
		if held, err := e.o.Storages.MeasureVolume(mctx, vol); err == nil {
			free += held
		}
	}
	if free >= need+transfer.DiskMargin {
		return nil
	}
	return refuseStream(state.StreamNoSpace, "not enough space: the data needs %s and %s must stay free, %s are free",
		transfer.HumanBytes(need), transfer.HumanBytes(transfer.DiskMargin), transfer.HumanBytes(free))
}

// verifyStream reads every written file back from the disk. A write that
// reported success isn't proof.
func (e *Engine) verifyStream(ctx context.Context, vol docker.Volume, written *fileList, total int64, logf Logf, progress Progress) error {
	list, err := written.reader()
	if err != nil {
		return err
	}
	progress("Checking what was written")
	v, err := e.o.Attributes.VerifyVolume(ctx, vol, list, func(done int64) {
		progress(fmt.Sprintf("Checking %s of %s", transfer.HumanBytes(done), transfer.HumanBytes(max(done, total))))
	})
	switch {
	case err != nil:
		return fmt.Errorf("backup: checking what was written: %w", err)
	case v.Differs != nil:
		return refuseStream(state.StreamTargetDiffers, "%q isn't on this server's disk as it arrived", state.Clip(string(v.Differs), 256))
	case v.Files != written.files:
		return fmt.Errorf("backup: only %d of %d files were checked", v.Files, written.files)
	}
	logf("Read %d files back from the disk: they are what arrived", v.Files)
	return nil
}
