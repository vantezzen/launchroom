package backup

import (
	"bytes"
	"cmp"
	"context"
	"errors"
	"fmt"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Parallel Postgres copies (D145, docs/14 §12.3): a db_import with
// `parallel` from a url or same_host source dumps the source in the
// directory format with several jobs (pg_dump -Fd -j) into a staging volume
// mounted in the throwaway, then restores it with several jobs
// (pg_restore -j). The target's own client tools run both, so the dump is
// always readable by the restore. Owners and privileges are left out on
// both sides, like the single stream does. The dump runs before the target
// is replaced: a source that refuses a parallel dump (a transaction pooler
// can't share a snapshot between connections) or a staging volume that
// runs out of room falls back to the single stream and the target is
// untouched until then.

const (
	// helperImportStage labels the staging volume of a parallel copy; the
	// heavy slot makes a leftover one unused, so sweepImports removes it.
	helperImportStage = "import-stage"
	stageMount        = state.ContainerPath("/stage")
	stageDir          = "/stage/dump"
	// stagePoll is how often the staging volume's size and the free disk
	// are checked while the dump runs.
	stagePoll = 5 * time.Second
)

// errStageFull stops a dump whose staging volume left less than
// transfer.DiskMargin free.
var errStageFull = errors.New("not enough disk space on this server for the parallel dump")

// stagedDump is a finished directory-format dump in the staging volume.
type stagedDump struct {
	bytes int64
	// scale is the transfer bar's total for both stages: the source's size
	// (the dump's own size when the source didn't report one).
	scale int64
}

// parallelJobs is the job count of a parallel copy, 0 for the single
// stream: the server's ImportJobs, two per CPU of the throwaway at most
// (jobs wait on the network as much as they compute), never more than
// state.MaxImportJobs, and only with two or more.
func (e *Engine) parallelJobs(spec *state.DbImportSpec, src *sourceConn) int {
	if !spec.Parallel || spec.Mode != state.ImportRun || spec.Engine != state.EnginePostgres || spec.Profile != "" || src == nil {
		return 0
	}
	n := min(e.o.ImportJobs, state.MaxImportJobs)
	if spec.Resources.CPUs > 0 {
		n = min(n, max(1, int(spec.Resources.CPUs*2)))
	}
	if n < 2 {
		return 0
	}
	return n
}

// stageVolume creates the staging volume; remove deletes it (after the
// throwaway that mounts it is gone).
func (e *Engine) stageVolume(ctx context.Context) (string, func(), error) {
	name := names.Prefix + "stage-" + randomSuffix()
	labels := docker.ManagedLabels(e.o.ServerID)
	labels[names.LabelHelper] = helperImportStage
	if err := e.o.Runtime.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels}); err != nil {
		return "", nil, fmt.Errorf("backup: the staging volume: %w", err)
	}
	return name, func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
		defer cancel()
		_ = e.o.Runtime.RemoveVolume(rctx, name)
	}, nil
}

// sweepStages removes staging volumes an interrupted copy left behind.
func (e *Engine) sweepStages(ctx context.Context) {
	vols, err := e.o.Runtime.ListVolumes(ctx)
	if err != nil {
		return
	}
	for _, v := range vols {
		if v.Labels[names.LabelHelper] == helperImportStage {
			_ = e.o.Runtime.RemoveVolume(ctx, v.Name)
		}
	}
}

// stageFree is the free space where Docker keeps volumes (the staging
// volume lives there), else the transfer folder's.
func (e *Engine) stageFree() (int64, bool) {
	if e.o.StageFree != nil {
		if f, ok := e.o.StageFree(); ok {
			return f, true
		}
	}
	return e.free()
}

// stageRoom says why the dump of a source of size bytes doesn't fit ("" =
// it does). The database's size bounds its compressed dump from above.
func (e *Engine) stageRoom(size int64) string {
	f, ok := e.stageFree()
	if !ok || f >= size+transfer.DiskMargin {
		return ""
	}
	return fmt.Sprintf("the parallel dump needs up to %s and %s must stay free, %s are free",
		transfer.HumanBytes(size), transfer.HumanBytes(transfer.DiskMargin), transfer.HumanBytes(f))
}

// stagedBytes is the size of the staging folder (du -sk in the throwaway).
func (e *Engine) stagedBytes(ctx context.Context, id string) (int64, error) {
	out, res, err := e.execIn(ctx, id, nil, nil, "du", "-sk", string(stageMount))
	if err != nil {
		return 0, err
	}
	if res.ExitCode != 0 {
		return 0, fmt.Errorf("du failed (exit %d)", res.ExitCode)
	}
	f := strings.Fields(out)
	if len(f) == 0 {
		return 0, fmt.Errorf("backup: unexpected answer from du: %q", state.Clip(out, 64))
	}
	kb, err := strconv.ParseInt(f[0], 10, 64)
	if err != nil {
		return 0, err
	}
	return kb << 10, nil
}

// dumpParallel dumps the source into the staging volume with jobs jobs.
// The staged size is sampled for the progress lines; the free disk is
// checked on every sample and the dump stops before the server fills up.
func (e *Engine) dumpParallel(ctx context.Context, id string, src *sourceConn, jobs int, size int64, tr *tracker, progress Progress) (*stagedDump, error) {
	dctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	var staged atomic.Int64
	tr.phase(PhaseDumping, staged.Load, size)
	stop := tr.ticking()
	defer stop()
	done := make(chan struct{})
	var wg sync.WaitGroup
	wg.Go(func() {
		tick := time.NewTicker(e.stagePoll())
		defer tick.Stop()
		for {
			select {
			case <-done:
				return
			case <-dctx.Done():
				return
			case <-tick.C:
			}
			if n, err := e.stagedBytes(dctx, id); err == nil {
				staged.Store(n)
				progress(fmt.Sprintf("Dumping with %d jobs: %s", jobs, transfer.HumanBytes(n)))
			}
			if f, ok := e.stageFree(); ok && f < transfer.DiskMargin {
				cancel(errStageFull)
				return
			}
		}
	})
	env := src.pgEnv()
	argv := []string{"pg_dump", "--format=directory", "--jobs=" + strconv.Itoa(jobs), "--compress=1", "--no-owner", "--no-privileges", "--file=" + stageDir}
	res, err := e.o.Runtime.ExecStream(dctx, id, docker.ExecOptions{Argv: argv, Env: env})
	close(done)
	wg.Wait()
	if cause := context.Cause(dctx); errors.Is(cause, errStageFull) {
		return nil, errStageFull
	}
	switch {
	case err != nil:
		return nil, fmt.Errorf("backup: running pg_dump: %w", err)
	case res.ExitCode != 0:
		return nil, fmt.Errorf("pg_dump failed (exit %d): %s", res.ExitCode, maskTail(res.Stderr, env, src.raw, src.pw))
	}
	n, err := e.stagedBytes(ctx, id)
	if err != nil {
		return nil, err
	}
	staged.Store(n)
	return &stagedDump{bytes: n, scale: cmp.Or(size, n)}, nil
}

func (e *Engine) stagePoll() time.Duration {
	if e.o.PollEvery < stagePoll {
		return e.o.PollEvery
	}
	return stagePoll
}

// clearStage removes a failed dump's files, so the single stream that
// follows has the room back.
func (e *Engine) clearStage(ctx context.Context, id string) {
	_, _, _ = e.execIn(context.WithoutCancel(ctx), id, nil, nil, "rm", "-rf", stageDir)
}

// restoreParallel restores the staged dump into the target with jobs jobs.
// The transfer bar moves with the tables restored (pg_restore --verbose
// names each one), measured on the source's size like the dump stage.
func (e *Engine) restoreParallel(ctx context.Context, id string, t *importTarget, d *stagedDump, jobs int, tr *tracker, progress Progress) (int64, []string, error) {
	list, res, err := e.execIn(ctx, id, nil, nil, "pg_restore", "--list", stageDir)
	if err == nil && res.ExitCode != 0 {
		err = fmt.Errorf("pg_restore --list failed (exit %d): %s", res.ExitCode, maskTail(res.Stderr, nil))
	}
	if err != nil {
		return 0, nil, err
	}
	total := int64(strings.Count(list, " TABLE DATA "))
	lines := &restoreLines{}
	// On the dump stage's scale (the source's size), so the bar goes on
	// from where the dump left it (ProgressLine.Stage).
	tr.phase(PhaseRestoring, func() int64 {
		if total == 0 {
			return 0
		}
		return d.scale * min(lines.tables.Load(), total) / total
	}, d.scale)
	stop := tr.ticking()
	defer stop()
	lines.tick = func(n int64) { progress(fmt.Sprintf("Restoring with %d jobs: %d of %d tables", jobs, n, total)) }
	env := []string{"PGPASSWORD=" + t.pw, "PGAPPNAME=launchroom-import"}
	argv := []string{"pg_restore", "--format=directory", "--jobs=" + strconv.Itoa(jobs), "--no-owner", "--no-privileges", "--exit-on-error", "--verbose",
		"--host=" + t.host, "--port=" + dbengine.Of(state.EnginePostgres).PortText(), "--username=" + t.user, "--dbname=" + t.db, stageDir}
	res, err = e.o.Runtime.ExecStream(ctx, id, docker.ExecOptions{Argv: argv, Env: env, Stderr: lines})
	switch {
	case err != nil:
		return 0, nil, fmt.Errorf("backup: running pg_restore: %w", err)
	case res.ExitCode != 0:
		why := lines.errorText()
		if why == "" {
			why = res.Stderr
		}
		return 0, nil, fmt.Errorf("pg_restore failed (exit %d): %s", res.ExitCode, maskTail(why, env))
	}
	return d.bytes, []string{ownershipWarning}, nil
}

// restoreLines reads pg_restore --verbose's stderr: it counts the tables
// whose data was restored and keeps the error lines (the tail of a verbose
// run is mostly progress).
type restoreLines struct {
	mu      sync.Mutex
	partial []byte
	errs    []string
	tables  atomic.Int64
	tick    func(int64)
	last    time.Time
}

const maxRestoreErrorLines = 5

func (r *restoreLines) Write(p []byte) (int, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.partial = append(r.partial, p...)
	for {
		i := bytes.IndexByte(r.partial, '\n')
		if i < 0 {
			break
		}
		r.line(string(r.partial[:i]))
		r.partial = r.partial[i+1:]
	}
	if len(r.partial) > 64<<10 {
		r.partial = nil
	}
	return len(p), nil
}

func (r *restoreLines) line(l string) {
	switch {
	case strings.Contains(l, "processing data for table"):
		n := r.tables.Add(1)
		if r.tick != nil && time.Since(r.last) > 2*time.Second {
			r.last = time.Now()
			r.tick(n)
		}
	case strings.Contains(l, "error:") || strings.Contains(l, "ERROR:") || strings.Contains(l, "DETAIL:"):
		if len(r.errs) < maxRestoreErrorLines {
			r.errs = append(r.errs, state.Clip(l, 512))
		}
	}
}

func (r *restoreLines) errorText() string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return strings.Join(r.errs, "\n")
}

// copyParallel is the parallel path of importDatabase after the source was
// probed: it dumps first and says whether the copy stays parallel. A
// dump that can't run in parallel or doesn't fit falls back to the single
// stream with a warning; the target is untouched either way.
func (e *Engine) copyParallel(ctx context.Context, id string, src *sourceConn, jobs int, size int64, tr *tracker, logf Logf, progress Progress) (*stagedDump, string, error) {
	if why := e.stageRoom(size); why != "" {
		logf("Copying in one stream: %s", why)
		return nil, "Copied in one stream: " + why, nil
	}
	logf("Dumping %s with %d jobs", src.display(), jobs)
	progress(fmt.Sprintf("Dumping with %d jobs", jobs))
	// The dump and the restore are the two halves of one transfer bar.
	tr.expectStages(2)
	d, err := e.dumpParallel(ctx, id, src, jobs, size, tr, progress)
	if err == nil {
		logf("Dumped %s", transfer.HumanBytes(d.bytes))
		return d, "", nil
	}
	tr.expectStages(0)
	if ctx.Err() != nil {
		return nil, "", err
	}
	e.clearStage(ctx, id)
	msg := secret.NewMasker(src.raw, src.pw).Mask(err.Error())
	logf("The parallel dump didn't work (%s); copying in one stream instead", msg)
	if errors.Is(err, errStageFull) {
		return nil, "Copied in one stream: the parallel dump ran out of disk space", nil
	}
	return nil, "Copied in one stream: the source didn't allow a parallel dump", nil
}
