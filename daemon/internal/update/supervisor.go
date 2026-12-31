package update

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// pgDump is where the control-plane database is dumped before an update,
// inside the postgres container (./data/postgres on the host).
const pgDump = "/var/lib/postgresql/launchroom-pre-upgrade.dump"

// managed files backed up before an update, relative to the install folder.
var (
	daemonManagedFiles = []string{"compose.yml", ".env"}
	// daemon-compose.yml is what compose.yml's launchroomd and dockerd-guard extend.
	cpManagedFiles = []string{"compose.yml", "daemon-compose.yml", ".env", "launchroom", "data/zot/config.json"}
	cpAppServices  = []string{"dashboard", "horizon", "reverb", "scheduler"}
)

// Supervisor performs the swap described by a plan. It runs in its own
// container (from the old, known-good launchroomd image) so it survives
// the replacement of launchroomd's container.
type Supervisor struct {
	API  *client.Client
	Log  *slog.Logger
	Now  func() time.Time
	Poll time.Duration
	// Version is the supervisor's own (= the running launchroomd's) version.
	Version string
	// TrustedRootJSON replaces the embedded Sigstore root (tests).
	TrustedRootJSON []byte
	// pins replaces the inspection of the supervisor's own container (tests).
	pins func(ctx context.Context) (pinned, error)
}

// RunSupervisor reads the plan at planPath and runs it to completion. The
// outcome is written to status.json once the plan is accepted.
//
// launchroomd wrote the plan, so it is untrusted: a manual plan is refused
// (only RunLocal and FinishRollback build those, in memory), and the
// install folder, socket, data directory, compose project and task must be
// the ones the supervisor's own container was started with (checkPinned).
func (s *Supervisor) RunSupervisor(ctx context.Context, planPath string) error {
	if s.Now == nil {
		s.Now = time.Now
	}
	if s.Log == nil {
		s.Log = slog.New(slog.DiscardHandler)
	}
	if s.Poll <= 0 {
		s.Poll = 2 * time.Second
	}
	defer s.disarm(context.WithoutCancel(ctx))
	var p Plan
	if err := readJSON(planPath, &p); err != nil {
		return err
	}
	if p.Manual {
		return errors.New("plan: a manual update never comes from a plan file")
	}
	if err := p.validate(); err != nil {
		return err
	}
	if s.pins == nil {
		s.pins = s.ownMounts
	}
	pin, err := s.pins(ctx)
	if err != nil {
		return err
	}
	if err := checkPinned(&p, planPath, pin); err != nil {
		return err
	}
	if _, err := readStatus(p.DataDir, p.TaskID); err == nil {
		return nil // finished before; only the restarts were still on
	}
	st := s.run(ctx, &p)
	st.TaskID, st.Scope, st.From, st.To, st.FinishedAt = p.TaskID, p.Scope, p.From, p.To, s.Now().UTC()
	s.Log.Info("update finished", "task", p.TaskID, "outcome", st.Outcome, "error", st.Error)
	if Guarded(p.ProjectDir) {
		// The copy `launchroomd update-rollback` and the doctor trust: the
		// one in the data directory is launchroomd's to read (and write).
		if dir, err := privateTaskDir(p.ProjectDir, p.TaskID); err == nil {
			_ = writeJSON(filepath.Join(dir, fileStatus), st)
		}
	}
	return writeStatus(p.DataDir, st)
}

func (p *Plan) validate() error {
	paths := map[string]string{"projectDir": p.ProjectDir, "dataDir": p.DataDir, "socketPath": p.SocketPath}
	// A manual update without a bundle only pulls the pins in .env again.
	if !p.Manual || p.BundleDir != "" {
		paths["bundleDir"] = p.BundleDir
	}
	for name, v := range paths {
		if !filepath.IsAbs(v) || filepath.Clean(v) != v {
			return fmt.Errorf("plan: %s %q is not a clean absolute path", name, v)
		}
	}
	// A manual update's bundle is the copy in its guard directory, a task's
	// the one launchroomd staged (re-verified on a guarded install).
	bundleRoot := p.DataDir
	if p.Manual {
		bundleRoot = p.stateDir()
	}
	if !strings.HasPrefix(p.DataDir, p.ProjectDir+"/") || (p.BundleDir != "" && !strings.HasPrefix(p.BundleDir, bundleRoot+"/")) {
		return errors.New("plan: data and bundle directories must be inside the install folder")
	}
	if err := p.TaskID.Validate(); err != nil {
		return err
	}
	if err := p.Scope.Validate(); err != nil {
		return err
	}
	if err := p.ComposeImage.Validate(); err != nil {
		return err
	}
	if p.Scope == state.UpdateDaemon {
		if p.Manual {
			return errors.New("plan: manual updates are for the control plane")
		}
		if err := p.DaemonImage.Validate(); err != nil {
			return err
		}
	}
	return nil
}

func (s *Supervisor) run(ctx context.Context, p *Plan) Status {
	start := s.Now().Add(-time.Second)
	// A manual update is started by the admin on the host (./launchroom
	// update, the installer) and keeps everything in its guard directory
	// (RunLocal): nothing launchroomd can write is used for it.
	backup := filepath.Join(p.stateDir(), dirBackup)
	if Guarded(p.ProjectDir) && !p.Manual {
		b, err := s.prepareGuarded(ctx, p)
		if err != nil {
			msg := err.Error()
			if pr, perr := readProgress(filepath.Join(guardTaskDir(p.ProjectDir, p.TaskID), dirBackup)); perr == nil && pr == nil {
				msg += " (nothing was changed)"
			}
			return Status{Outcome: OutcomeFailed, Error: msg}
		}
		backup = b
	}
	pr, err := readProgress(backup)
	if err != nil {
		return Status{Outcome: OutcomeFailed, Error: "reading how far the update got: " + err.Error()}
	}
	resumed := pr != nil
	if resumed {
		s.Log.Warn("the update was interrupted; going on with it", "ready", pr.Ready, "rollback", pr.Failure != "")
		if pr.Status != nil {
			return *pr.Status
		}
	}
	if !resumed || !pr.Ready {
		var st *Status
		if pr, st = s.prepare(ctx, p, backup, start, resumed); st != nil {
			return *st
		}
	}

	var failure error
	if pr.Failure == "" {
		failure = s.swap(ctx, p, pr.StartedAt)
	} else {
		failure = errors.New(pr.Failure)
	}
	rctx := context.WithoutCancel(ctx)
	if failure == nil {
		return s.finish(rctx, p, pr, backup, Status{Outcome: OutcomeSucceeded})
	}

	s.Log.Error("update failed; rolling back", "err", failure)
	if pr.Failure == "" {
		diag := s.saveDiagnostics(rctx, p)
		pr.Failure, pr.MigrationFailed, pr.RollbackAt = failure.Error(), diag.MigrationFailed, s.Now().Add(-time.Second)
		if err := pr.write(backup); err != nil {
			s.Log.Warn("could not record the rollback", "err", err)
		}
	}
	since := pr.StartedAt
	if resumed {
		// The server restarted since: launchroomd's original container did too.
		since = s.Now()
	}
	st := s.rollback(rctx, p, backup, pr.Saved, pr.Dumped, since, pr.RollbackAt, failure)
	st.MigrationFailed = pr.MigrationFailed
	if st.RollbackFailed {
		return st
	}
	return s.finish(rctx, p, pr, backup, st)
}

// prepare backs up the files and the database. Nothing is changed before
// it recorded that both are there.
func (s *Supervisor) prepare(ctx context.Context, p *Plan, backup string, start time.Time, resumed bool) (*progress, *Status) {
	failed := func(msg string) (*progress, *Status) { return nil, &Status{Outcome: OutcomeFailed, Error: msg} }
	files := daemonManagedFiles
	if p.Scope == state.UpdateControlPlane {
		files = cpManagedFiles
	}
	pr := &progress{StartedAt: start}
	saved, err := backupFiles(p.ProjectDir, backup, files)
	if err == nil {
		// The list (with owners and modes) lets `launchroomd update-rollback`
		// finish a rollback that failed half-way.
		err = writeJSON(filepath.Join(backup, fileSaved), saved)
	}
	if err == nil {
		err = pr.write(backup)
	}
	if err != nil {
		return failed("backing up the install folder: " + err.Error())
	}
	if p.Scope == state.UpdateControlPlane {
		if resumed {
			// The database starts together with the supervisor.
			if err := s.compose(ctx, p, 10*time.Minute, "up", "-d", "--wait", "--wait-timeout", "300", "postgres"); err != nil {
				return failed("the database did not start after the update was interrupted (nothing was changed): " + err.Error())
			}
		}
		if err := s.checkDumpSpace(ctx, p); err != nil {
			return failed(err.Error() + " (nothing was changed)")
		}
		s.Log.Info("dumping the control-plane database")
		switch err := s.compose(ctx, p, 15*time.Minute, "exec", "-T", "postgres", "pg_dump", "-U", "launchroom", "-d", "launchroom", "-Fc", "-f", pgDump); {
		case err == nil:
			pr.Dumped = true
		case p.Manual:
			// The installer is also the repair path: a broken database must
			// not stop it. Files still roll back.
			s.Log.Warn("could not copy the database first; a rollback restores only the files", "err", err)
		default:
			return failed("database dump before the update failed (nothing was changed): " + err.Error())
		}
	}
	syscall.Sync() // the backup must survive a power cut from here on
	pr.Ready, pr.Saved = true, saved
	if err := pr.write(backup); err != nil {
		return failed("backing up the install folder: " + err.Error() + " (nothing was changed)")
	}
	return pr, nil
}

// swap installs the new release and waits for its launchroomd.
func (s *Supervisor) swap(ctx context.Context, p *Plan, start time.Time) error {
	s.Log.Info("running the new release's installer", "to", p.To)
	if err := s.install(ctx, p); err != nil {
		return err
	}
	s.Log.Info("waiting for launchroomd", "version", p.To)
	if p.Manual {
		return s.waitManual(ctx, p, start)
	}
	return s.waitRunning(ctx, p, p.To, start)
}

// finish records the outcome, then deletes the database copy: a second run
// must never restore a copy that is gone.
func (s *Supervisor) finish(ctx context.Context, p *Plan, pr *progress, backup string, st Status) Status {
	pr.Status = &st
	if err := pr.write(backup); err != nil {
		s.Log.Warn("could not record the outcome; keeping the database copy", "err", err)
		return st
	}
	if pr.Dumped && st.Outcome != OutcomeFailed {
		s.dropDump(ctx, p)
	}
	return st
}

func (s *Supervisor) dropDump(ctx context.Context, p *Plan) {
	_ = s.compose(ctx, p, time.Minute, "exec", "-T", "postgres", "rm", "-f", pgDump)
}

// rollback brings the previous version back: files, database (when it was
// dumped), compose up, the previous launchroomd healthy. A failing step
// leaves everything it needs in place for `launchroomd update-rollback`.
func (s *Supervisor) rollback(ctx context.Context, p *Plan, backup string, saved []savedFile, dumped bool, updateStart, rollbackStart time.Time, failure error) Status {
	broken := func(step string, err error) Status {
		return Status{Outcome: OutcomeFailed, RollbackFailed: true,
			Error: fmt.Sprintf("%v; ROLLBACK FAILED %s: %v. %s", failure, step, err, finishHint(p.Scope))}
	}
	if err := restoreFiles(p.ProjectDir, backup, saved); err != nil {
		return broken("restoring files", err)
	}
	if dumped {
		if err := s.restoreDatabase(ctx, p); err != nil {
			return broken("restoring the database (the dump is kept in data/postgres)", err)
		}
	}
	up := []string{"up", "-d", "--remove-orphans"}
	if p.Scope == state.UpdateControlPlane {
		up = append(up, "--wait", "--wait-timeout", "600")
	}
	if err := s.compose(ctx, p, 20*time.Minute, up...); err != nil {
		return broken("starting the previous version", err)
	}
	var err error
	if p.Manual {
		err = s.waitManual(ctx, p, rollbackStart)
	} else {
		err = s.waitRolledBack(ctx, p, updateStart, rollbackStart)
	}
	if err != nil {
		return Status{Outcome: OutcomeFailed, Error: fmt.Sprintf("%v; rolled back, but launchroomd %s did not report back: %v", failure, p.From, err)}
	}
	// Error keeps the English sentence for dashboards that predate
	// SelfUpdateResult.reason; newer ones word the rollback from the result.
	return Status{Outcome: OutcomeRolledBack, Error: fmt.Sprintf("rolled back to %s: %v", p.From, failure), Reason: failure.Error()}
}

// finishHint is the command that finishes a failed rollback by hand.
func finishHint(scope state.UpdateScope) string {
	if scope == state.UpdateControlPlane {
		return "On the server, run ./launchroom doctor to finish it."
	}
	return "On the server, run docker compose run --rm launchroomd doctor in launchroomd's folder to finish it."
}

// install runs the bundle's installer (the documented upgrade path) in the
// compose helper container.
func (s *Supervisor) install(ctx context.Context, p *Plan) error {
	var cmd, env []string
	switch {
	case p.Manual && p.BundleDir == "":
		return s.repull(ctx, p)
	case p.Manual:
		cmd = append([]string{"sh", filepath.Join(p.BundleDir, "install", "install.sh"), "--bundle", p.BundleDir, "--dir", p.ProjectDir, "--skip-port-check"}, p.InstallArgs...)
		// The installer on the host already prepared it and checked the
		// bundle; LR_INSTALL_SUPERVISED keeps it from handing over again.
		env = append(slices.Clone(p.InstallEnv), "LR_INSTALL_SUPERVISED=1")
	case p.Scope == state.UpdateControlPlane:
		cmd = []string{"sh", filepath.Join(p.BundleDir, "install", "install.sh"), "--bundle", p.BundleDir, "--dir", p.ProjectDir, "--skip-port-check", "--no-public-ip-detect"}
	default:
		dotenv, err := readDotEnv(filepath.Join(p.ProjectDir, ".env"))
		if err != nil {
			return err
		}
		cmd = []string{"sh", filepath.Join(p.BundleDir, "install", "server.sh")}
		env = []string{
			"LR_BUNDLE_DIR=" + p.BundleDir,
			"LAUNCHROOM_DAEMON_DIR=" + p.ProjectDir,
			"LR_DAEMON_IMAGE=" + string(p.DaemonImage),
			"LR_CONTROL_PLANE_URL=" + dotenv["LR_CONTROL_PLANE_URL"],
			"LR_CP_KEY=" + dotenv["LR_CP_KEY"],
		}
	}
	env = append(env, "LR_BUNDLE_VERIFIED=1")
	return s.helperRun(ctx, p, "install", cmd, env, time.Duration(p.InstallTimeout))
}

// repull is `./launchroom update`: the images pinned in .env again, the
// stack brought up to date (the dashboard migrates on start), then the
// migrations once more for a dashboard container compose kept.
func (s *Supervisor) repull(ctx context.Context, p *Plan) error {
	timeout := time.Duration(p.InstallTimeout)
	if err := s.compose(ctx, p, timeout, "pull", "--quiet", "--ignore-pull-failures"); err != nil {
		return err
	}
	// Compose replaces the queue store before its users; without it the job
	// runner hangs until its stop timeout (60 s) with the dashboard down.
	if err := s.compose(ctx, p, 5*time.Minute, "stop", "horizon", "scheduler"); err != nil {
		return err
	}
	if err := s.compose(ctx, p, timeout, "up", "-d", "--wait", "--wait-timeout", "600", "--remove-orphans"); err != nil {
		return err
	}
	return s.compose(ctx, p, 15*time.Minute, "exec", "-T", "dashboard", "php", "artisan", "migrate", "--force", "--no-interaction")
}

func (s *Supervisor) restoreDatabase(ctx context.Context, p *Plan) error {
	stop := append([]string{"stop"}, cpAppServices...)
	if err := s.compose(ctx, p, 5*time.Minute, stop...); err != nil {
		return err
	}
	// The previous postgres image (restored .env) may differ from the one
	// the failed update started; bring it back first.
	if err := s.compose(ctx, p, 10*time.Minute, "up", "-d", "--wait", "--wait-timeout", "300", "postgres"); err != nil {
		return err
	}
	steps := [][]string{
		{"exec", "-T", "postgres", "dropdb", "-U", "launchroom", "--if-exists", "--force", "launchroom"},
		{"exec", "-T", "postgres", "createdb", "-U", "launchroom", "-O", "launchroom", "launchroom"},
		{"exec", "-T", "postgres", "pg_restore", "-U", "launchroom", "-d", "launchroom", "--no-owner", "--role=launchroom", pgDump},
	}
	for _, args := range steps {
		if err := s.compose(ctx, p, 15*time.Minute, args...); err != nil {
			return err
		}
	}
	return nil
}

func (s *Supervisor) compose(ctx context.Context, p *Plan, timeout time.Duration, args ...string) error {
	cmd := append([]string{"docker", "compose", "--project-directory", p.ProjectDir, "-p", p.Project}, args...)
	return s.helperRun(ctx, p, args[0], cmd, nil, timeout)
}

// helperRun runs argv in the digest-pinned docker CLI image, as the owner
// of the install folder (files the installer writes keep their owner),
// with the Docker socket's group, the install folder mounted at its own
// path and no network.
func (s *Supervisor) helperRun(ctx context.Context, p *Plan, step string, cmd, env []string, timeout time.Duration) error {
	if timeout <= 0 {
		timeout = 30 * time.Minute
	}
	h := s.helperFor(p, step, cmd, env)
	code, logs, err := h.run(ctx, s.API, timeout)
	if logs != "" {
		s.Log.Info("helper output", "step", step, "output", logs)
	}
	if err != nil {
		return err
	}
	if code != 0 {
		what := "docker compose " + step
		if step == "install" {
			what = "the installer"
		}
		return fmt.Errorf("%s exited with %d: %s", what, code, lastLines(logs, 4))
	}
	return nil
}

func (s *Supervisor) helperFor(p *Plan, step string, cmd, env []string) helper {
	user, groups := ownerOf(p.ProjectDir), socketGroup(dockerSocket)
	return helper{
		Name: names.UpdaterStep(p.TaskID, step), Image: string(p.ComposeImage),
		Entrypoint: []string{}, Cmd: cmd, WorkingDir: p.ProjectDir, User: user, GroupAdd: groups, TaskID: string(p.TaskID),
		// Plain compose output: the helper has a TTY (raw log stream), which
		// would otherwise get progress bars and colour codes into logs and
		// error messages.
		Env:       append([]string{"HOME=/tmp", "DOCKER_CONFIG=/tmp/.docker", "COMPOSE_PROGRESS=plain", "COMPOSE_ANSI=never", "NO_COLOR=1"}, env...),
		SameBinds: []string{p.ProjectDir}, SocketPath: p.SocketPath,
	}
}

// waitRunning waits until a launchroomd of version reports itself running
// (data/update/running.json written after since).
func (s *Supervisor) waitRunning(ctx context.Context, p *Plan, version string, since time.Time) error {
	timeout := time.Duration(p.HealthTimeout)
	if timeout <= 0 {
		timeout = 3 * time.Minute
	}
	deadline := time.NewTimer(timeout)
	defer deadline.Stop()
	tick := time.NewTicker(s.Poll)
	defer tick.Stop()
	for {
		if r, err := readRunning(p.DataDir); err == nil && r.Version == version && r.StartedAt.After(since) {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-deadline.C:
			return fmt.Errorf("launchroomd %s did not become healthy within %s", version, timeout)
		case <-tick.C:
		}
	}
}

// waitRolledBack waits for the previous launchroomd after a rollback: one
// that started since the rollback (the installer had replaced it), or the
// very process that started the update, still running in its original
// container (the installer failed before it got to launchroomd: the
// control-plane installer starts launchroomd last, so a release whose
// dashboard never becomes healthy leaves it untouched).
func (s *Supervisor) waitRolledBack(ctx context.Context, p *Plan, updateStart, rollbackStart time.Time) error {
	if r, err := readRunning(p.DataDir); err == nil && r.Version == p.From && r.StartedAt.Before(updateStart) && s.unchanged(ctx, p, updateStart) {
		return nil
	}
	return s.waitRunning(ctx, p, p.From, rollbackStart)
}

// unchanged: launchroomd's original container still runs, started before the update.
func (s *Supervisor) unchanged(ctx context.Context, p *Plan, updateStart time.Time) bool {
	if p.DaemonContainer == "" {
		return false
	}
	res, err := s.API.ContainerInspect(ctx, p.DaemonContainer, client.ContainerInspectOptions{})
	if err != nil || res.Container.State == nil || !res.Container.State.Running {
		return false
	}
	started, err := time.Parse(time.RFC3339Nano, res.Container.State.StartedAt)
	return err == nil && started.Before(updateStart)
}

type savedFile struct {
	Rel      string
	Mode     os.FileMode
	UID, GID int
	Missing  bool
}

func backupFiles(projectDir, backupDir string, rels []string) ([]savedFile, error) {
	if err := os.MkdirAll(backupDir, 0o700); err != nil {
		return nil, err
	}
	var out []savedFile
	for _, rel := range rels {
		src := filepath.Join(projectDir, rel)
		st, err := os.Lstat(src)
		if errors.Is(err, os.ErrNotExist) {
			out = append(out, savedFile{Rel: rel, Missing: true})
			continue
		}
		if err != nil {
			return nil, err
		}
		if !st.Mode().IsRegular() {
			return nil, fmt.Errorf("%s is not a regular file", rel)
		}
		b, err := os.ReadFile(src) //nolint:gosec // fixed names inside the install folder
		if err != nil {
			return nil, err
		}
		dst := filepath.Join(backupDir, strings.ReplaceAll(rel, "/", "__"))
		if err := os.WriteFile(dst, b, 0o600); err != nil { //nolint:gosec // fixed file names below our task directory
			return nil, err
		}
		f := savedFile{Rel: rel, Mode: st.Mode().Perm(), UID: -1, GID: -1}
		if sys, ok := st.Sys().(*syscall.Stat_t); ok {
			f.UID, f.GID = int(sys.Uid), int(sys.Gid)
		}
		out = append(out, f)
	}
	return out, nil
}

func restoreFiles(projectDir, backupDir string, saved []savedFile) error {
	for _, f := range saved {
		dst := filepath.Join(projectDir, f.Rel)
		if f.Missing {
			_ = os.Remove(dst)
			continue
		}
		b, err := os.ReadFile(filepath.Join(backupDir, strings.ReplaceAll(f.Rel, "/", "__"))) //nolint:gosec // our backup
		if err != nil {
			return err
		}
		tmp := dst + ".lr-restore"
		if err := os.WriteFile(tmp, b, f.Mode.Perm()); err != nil { //nolint:gosec // fixed managed file names inside the install folder
			return err
		}
		if f.UID >= 0 {
			_ = os.Lchown(tmp, f.UID, f.GID)
		}
		if err := os.Chmod(tmp, f.Mode.Perm()); err != nil {
			return err
		}
		if err := os.Rename(tmp, dst); err != nil {
			return err
		}
	}
	return nil
}

func ownerOf(path string) string {
	st, err := os.Stat(path)
	if err != nil {
		return ""
	}
	if sys, ok := st.Sys().(*syscall.Stat_t); ok {
		return strconv.FormatUint(uint64(sys.Uid), 10) + ":" + strconv.FormatUint(uint64(sys.Gid), 10)
	}
	return ""
}

func socketGroup(path string) []string {
	st, err := os.Stat(path)
	if err != nil {
		return nil
	}
	if sys, ok := st.Sys().(*syscall.Stat_t); ok && sys.Gid != 0 {
		return []string{strconv.FormatUint(uint64(sys.Gid), 10)}
	}
	return nil
}

// readDotEnv parses KEY=VALUE lines (no quoting, like the installers write).
func readDotEnv(path string) (map[string]string, error) {
	b, err := readLimited(path, 1<<20)
	if err != nil {
		return nil, err
	}
	out := map[string]string{}
	sc := bufio.NewScanner(bytes.NewReader(b))
	for sc.Scan() {
		if m := reEnvLine.FindStringSubmatch(strings.TrimSpace(sc.Text())); m != nil {
			out[m[1]] = m[2]
		}
	}
	return out, sc.Err()
}

// ansiEscape matches terminal control sequences (colours, cursor moves).
var ansiEscape = regexp.MustCompile(`\x1b\[[0-9;?]*[ -/]*[@-~]|\x1b[@-_]`)

func lastLines(s string, n int) string {
	s = ansiEscape.ReplaceAllString(s, "")
	var lines []string
	for l := range strings.SplitSeq(strings.TrimRight(s, "\n"), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			lines = append(lines, l)
		}
	}
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return strings.Join(lines, " | ")
}
