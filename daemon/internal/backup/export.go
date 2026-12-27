package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"slices"
	"strings"
	"sync"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Exports (D55, docs/14 §12.2): a database's data in the engine's native
// format, or a volume's files as a .tar.gz, from the running service or a
// stored backup, uploaded to the dashboard in chunks.

// exportSink is where an export's bytes go: optionally gzip, then the uploader.
type exportSink struct {
	up *transfer.Uploader
	gz *gzip.Writer
	w  io.Writer
}

func newExportSink(ctx context.Context, c transfer.Client, target state.TransferTarget, compress bool, progress Progress) *exportSink {
	up := transfer.NewUploader(ctx, c, target, func(done, _ int64) { progress("Uploading " + transfer.HumanBytes(done)) })
	s := &exportSink{up: up, w: up}
	if compress {
		s.gz = gzip.NewWriter(up)
		s.w = s.gz
	}
	return s
}

func (s *exportSink) Write(p []byte) (int, error) { return s.w.Write(p) }

func (s *exportSink) finish(format state.DataFormat, compressed bool, durationMs int64) (*state.DataExportResult, error) {
	if s.gz != nil {
		if err := s.gz.Close(); err != nil {
			return nil, err
		}
	}
	if err := s.up.Close(); err != nil {
		return nil, err
	}
	r := s.up.Result()
	return &state.DataExportResult{Format: format, Compressed: compressed, SizeBytes: r.SizeBytes, Chunks: r.Chunks, SHA256: state.SHA256Hex(r.SHA256), DurationMs: durationMs}, nil
}

// ExportDatabase runs a db_export task. creds open spec.Destination (snapshot exports only).
func (e *Engine) ExportDatabase(ctx context.Context, spec *state.DbExportSpec, creds Credentials, logf Logf, progress Progress) (*state.DataExportResult, error) {
	if logf == nil {
		logf = nopLog
	}
	if progress == nil {
		progress = nopProgress
	}
	if e.o.Transfers == nil {
		return nil, fmt.Errorf("backup: exports: %w", ErrUnsupported)
	}
	en, err := engineFor(spec.Engine)
	if err != nil {
		return nil, err
	}
	start := e.o.Now()
	format, compress := dumpsOf(spec.Engine).export, dumpsOf(spec.Engine).exportGzip
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	sink := newExportSink(ctx, e.o.Transfers, spec.Transfer, compress, progress)

	if spec.Snapshot != "" {
		r, err := e.openRepo(*spec.Destination, creds)
		if err != nil {
			return nil, err
		}
		if ok, err := r.exists(ctx); err != nil {
			return nil, err
		} else if !ok {
			return nil, errors.New("backup: the backup repository does not exist")
		}
		snap, file, err := r.snapshotFile(ctx, spec.Snapshot, en.file)
		if err != nil {
			return nil, err
		}
		logf("Decrypting backup %s", short(snap.ID))
		if err := r.streamFile(ctx, snap.ID, file, func(src io.Reader) error {
			_, err := io.Copy(sink, src)
			return err
		}); err != nil {
			return nil, err
		}
		return sink.finish(format, compress, e.o.Now().Sub(start).Milliseconds())
	}

	env, err := e.workloadEnv(spec.Workload)
	if err != nil {
		return nil, err
	}
	id, err := e.container(ctx, spec.Workload)
	if err != nil {
		return nil, err
	}
	logf("Dumping %s", spec.Engine)
	if native(spec.Engine) {
		dump := e.clickhouseDump
		if spec.Engine == state.EngineMeilisearch {
			dump = e.meiliDump
		}
		if err := dump(ctx, id, env, sink); err != nil {
			return nil, err
		}
		return sink.finish(format, compress, e.o.Now().Sub(start).Milliseconds())
	}
	cmd, err := en.dump(env)
	if err != nil {
		return nil, err
	}
	res, err := e.o.Docker.ExecStream(ctx, id, docker.ExecOptions{Argv: cmd.argv, Env: cmd.env, Stdin: cmd.input(nil), Stdout: sink})
	switch {
	case err != nil:
		return nil, fmt.Errorf("backup: running %s: %w", cmd.argv[0], err)
	case res.ExitCode != 0:
		return nil, fmt.Errorf("%s failed (exit %d): %s", cmd.argv[0], res.ExitCode, cmd.masked(res.Stderr))
	}
	return sink.finish(format, compress, e.o.Now().Sub(start).Milliseconds())
}

// ExportVolume runs a volume_export task: the volume's files as a .tar.gz
// whose names are relative to the volume ("./", "uploads/a.png"), with the
// numeric owners and modes kept.
func (e *Engine) ExportVolume(ctx context.Context, spec *state.VolumeExportSpec, creds Credentials, logf Logf, progress Progress) (*state.DataExportResult, error) {
	if logf == nil {
		logf = nopLog
	}
	if progress == nil {
		progress = nopProgress
	}
	if e.o.Transfers == nil || e.o.Volumes == nil || spec.Transfer.Stream {
		return nil, fmt.Errorf("backup: exports: %w", ErrUnsupported)
	}
	start := e.o.Now()
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	sink := newExportSink(ctx, e.o.Transfers, spec.Transfer, true, progress)

	if spec.Snapshot != "" {
		r, err := e.openRepo(*spec.Destination, creds)
		if err != nil {
			return nil, err
		}
		if ok, err := r.exists(ctx); err != nil {
			return nil, err
		} else if !ok {
			return nil, errors.New("backup: the backup repository does not exist")
		}
		snap, file, err := r.snapshotFile(ctx, spec.Snapshot, VolumeFile)
		if err != nil {
			return nil, err
		}
		logf("Decrypting volume backup %s", short(snap.ID))
		details := &state.FileDetails{}
		if !slices.Contains(snap.Tags, string(detailsTag)) {
			details.Missing = state.DetailsNotInBackup
			logf("This backup has no file details (content types and other data programs attach to files), only the files")
		}
		if err := r.streamFile(ctx, snap.ID, file, func(src io.Reader) error { return rerootVolumeTar(sink, src, tarExtras{kept: &details.Files}) }); err != nil {
			return nil, err
		}
		return withDetails(details)(sink.finish(state.FormatTar, true, e.o.Now().Sub(start).Milliseconds()))
	}

	vol, err := e.findVolume(ctx, spec.Volume)
	if err != nil {
		return nil, err
	}
	e.sweepHelpers(ctx)
	hid, remove, err := e.helper(ctx, vol, true)
	if err != nil {
		return nil, err
	}
	defer remove()
	prepared := e.prepareDetails(ctx)
	unpause := func() {}
	if spec.Consistency == state.ConsistencyPause {
		// Only this server's containers can be paused.
		if err := e.atRest(ctx, vol); err != nil {
			return nil, fmt.Errorf("backup: the service can't be paused: %w", err)
		}
		paused, err := e.pauseUsers(ctx, vol.Name)
		if err != nil {
			return nil, err
		}
		unpause = sync.OnceFunc(func() { e.unpauseAll(ctx, paused) })
		if len(paused) > 0 {
			logf("Paused the service while the volume is read")
		}
	}
	defer unpause()
	logf("Reading volume %s", spec.Volume)
	list, details := e.readDetails(ctx, vol, prepared, logf)
	defer list.close()
	var join *attributeJoin
	if list != nil && list.files > 0 {
		if join, err = newAttributeJoin(list); err != nil {
			return nil, err
		}
	}
	src, err := e.o.Volumes.StreamFromContainer(ctx, hid, names.HelperMount)
	if err != nil {
		return nil, err
	}
	defer func() { _ = src.Close() }()
	if err := rerootVolumeTar(sink, src, tarExtras{join: join}); err != nil {
		return nil, err
	}
	unpause()
	if join != nil {
		if err := join.finish(details, logf); err != nil {
			return nil, err
		}
	}
	return withDetails(details)(sink.finish(state.FormatTar, true, e.o.Now().Sub(start).Milliseconds()))
}

// tarExtras is what differs between the ways to read a volume.
type tarExtras struct {
	// join has the files' attributes; without it they come from the tar
	// itself (a snapshot), and kept counts them.
	join *attributeJoin
	kept *int64
	// stats counts what a stream sends, the way an import counts it.
	stats *archiveStats
}

func withDetails(d *state.FileDetails) func(*state.DataExportResult, error) (*state.DataExportResult, error) {
	return func(r *state.DataExportResult, err error) (*state.DataExportResult, error) {
		if r != nil {
			r.FileDetails = d
		}
		return r, err
	}
}

// rerootVolumeTar rewrites a volume tar (entries "data/…") with names
// relative to the volume: "data/" becomes "./", "data/x" becomes "x" (hard
// link targets too). Owners, modes, times and user.* attributes are kept.
// Other attributes and owner names are left out.
func rerootVolumeTar(dst io.Writer, src io.Reader, x tarExtras) error {
	tr := tar.NewReader(src)
	tw := tar.NewWriter(dst)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return fmt.Errorf("backup: reading the volume: %w", err)
		}
		name, ok := volumeEntryName(h.Name)
		if !ok {
			return fmt.Errorf("backup: unexpected entry %q in the volume", state.Clip(h.Name, 96))
		}
		out := &tar.Header{Name: reroot(name), Mode: h.Mode, Uid: h.Uid, Gid: h.Gid, ModTime: h.ModTime, Typeflag: h.Typeflag, Linkname: h.Linkname, Format: tar.FormatPAX}
		switch h.Typeflag {
		case tar.TypeDir:
			out.Name = strings.TrimSuffix(out.Name, "/") + "/"
		case tar.TypeReg, tar.TypeRegA: //nolint:staticcheck // legacy regular files
			out.Typeflag, out.Size = tar.TypeReg, h.Size
		case tar.TypeLink:
			target, ok := volumeEntryName(h.Linkname)
			if !ok {
				return fmt.Errorf("backup: unexpected hard link %q in the volume", state.Clip(h.Name, 96))
			}
			out.Linkname = reroot(target)
		case tar.TypeFifo:
			if x.stats != nil {
				x.stats.Skipped++
				continue
			}
		case tar.TypeSymlink:
		default:
			continue // device nodes can't exist in a volume a workload wrote
		}
		var as []storagevol.Attribute
		switch {
		case x.join != nil:
			if as, err = x.join.of(name, h); err != nil {
				return err
			}
		case x.kept != nil && (out.Typeflag == tar.TypeReg || out.Typeflag == tar.TypeDir):
			if as = userAttributes(h); len(as) > 0 {
				*x.kept++
			}
		}
		if x.stats != nil && name != "data" {
			x.stats.Files++
			x.stats.Bytes += out.Size
		}
		setUserAttributes(out, as)
		if err := tw.WriteHeader(out); err != nil {
			return err
		}
		if out.Typeflag == tar.TypeReg {
			if _, err := io.CopyN(tw, tr, h.Size); err != nil {
				return fmt.Errorf("backup: reading the volume: %w", err)
			}
		}
	}
	return tw.Close()
}

func reroot(clean string) string {
	if clean == "data" {
		return "./"
	}
	return strings.TrimPrefix(clean, "data/")
}
