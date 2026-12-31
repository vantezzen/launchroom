package update

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// guardTrustPath is where the installer pins the release identity on a
// guarded install, outside launchroomd's data directory.
func guardTrustPath(projectDir string) string {
	return filepath.Join(projectDir, dirGuard, TrustFile)
}

// Guarded reports whether the install in projectDir runs launchroomd behind
// dockerd-guard: the installer wrote guard/trust.json, or a managed compose
// file runs the guard. The second keeps a guarded install whose pin is
// missing guarded (fail closed: the supervisor then refuses to update it)
// instead of treating it like one where launchroomd has the socket anyway.
// projectDir must be a trusted path (the admin's --dir, or the supervisor's
// own mount), never one from a plan.
func Guarded(projectDir string) bool {
	if _, err := os.Stat(guardTrustPath(projectDir)); err == nil {
		return true
	}
	for _, f := range []string{"compose.yml", "daemon-compose.yml"} {
		if b, err := readLimited(filepath.Join(projectDir, f), 4<<20); err == nil && reGuardService.Match(b) {
			return true
		}
	}
	return false
}

// reGuardService is the dockerd-guard service in a compose file.
var reGuardService = regexp.MustCompile(`(?m)^[ \t]+dockerd-guard:[ \t]*$`)

// pinned is what the supervisor takes from its own container instead of
// from the plan launchroomd wrote: its task, the install folder and the
// Docker socket it was started with. On a guarded install dockerd-guard
// allows a supervisor exactly these two mounts, from its own compose
// working dir and socket (internal/guard checkUpdater); launchroomd cannot
// set the supervisor's hostname, which is how it finds its own container.
type pinned struct {
	TaskID     state.TaskID
	ProjectDir string
	SocketPath string
}

// ownMounts inspects the supervisor's own container.
func (s *Supervisor) ownMounts(ctx context.Context) (pinned, error) {
	host, err := os.Hostname()
	if err != nil {
		return pinned{}, err
	}
	res, err := s.API.ContainerInspect(ctx, host, client.ContainerInspectOptions{})
	if err != nil {
		return pinned{}, fmt.Errorf("the supervisor's own container: %w", err)
	}
	return pinnedFromInspect(res.Container)
}

func pinnedFromInspect(c container.InspectResponse) (pinned, error) {
	if c.Config == nil {
		return pinned{}, errors.New("the supervisor's container has no config")
	}
	l := c.Config.Labels
	p := pinned{TaskID: state.TaskID(l[names.LabelUpdateTask])}
	if l[names.LabelRole] != names.RoleUpdater || p.TaskID.Validate() != nil || strings.TrimPrefix(c.Name, "/") != names.Updater(p.TaskID) {
		return pinned{}, errors.New("the supervisor does not run in its update container")
	}
	if len(c.Mounts) != 2 {
		return pinned{}, errors.New("the supervisor must mount exactly the Docker socket and the install folder")
	}
	for _, m := range c.Mounts {
		switch {
		case m.Type != mount.TypeBind:
			return pinned{}, errors.New("the supervisor's mounts must be bind mounts")
		case m.Destination == dockerSocket:
			p.SocketPath = m.Source
		case m.Source == m.Destination:
			p.ProjectDir = m.Source
		default:
			return pinned{}, fmt.Errorf("unexpected supervisor mount %s", m.Destination)
		}
	}
	for _, v := range []string{p.ProjectDir, p.SocketPath} {
		if v == "" || !filepath.IsAbs(v) || filepath.Clean(v) != v || v == "/" {
			return pinned{}, errors.New("the supervisor must mount exactly the Docker socket and the install folder")
		}
	}
	return p, nil
}

// checkPinned refuses a plan that names another install folder, socket,
// data directory, compose project or task than the supervisor was started
// with: launchroomd writes the plan, so on a guarded install none of these
// may come from it.
func checkPinned(p *Plan, planPath string, pin pinned) error {
	if p.TaskID != pin.TaskID {
		return fmt.Errorf("plan: task %s, but the supervisor was started for %s", p.TaskID, pin.TaskID)
	}
	if p.ProjectDir != pin.ProjectDir || p.SocketPath != pin.SocketPath {
		return errors.New("plan: the install folder and Docker socket must be the ones the supervisor mounts")
	}
	scope, project, data := state.UpdateDaemon, daemonProject, filepath.Join(pin.ProjectDir, "data")
	if isControlPlaneDir(pin.ProjectDir) {
		scope, project, data = state.UpdateControlPlane, cpProject, filepath.Join(pin.ProjectDir, "data", "daemon")
	}
	if p.Scope != scope {
		return fmt.Errorf("plan: scope %s does not fit the install folder", p.Scope)
	}
	if p.Project != project || p.Service != cpDaemonService || p.DataDir != data {
		return errors.New("plan: compose project, service and data directory must be the install's own")
	}
	if filepath.Clean(planPath) != filepath.Join(taskDir(p.DataDir, p.TaskID), filePlan) {
		return errors.New("plan: not in its task's directory")
	}
	return nil
}

// privateTaskDir creates guard/update/<task> (0700, owned like the install
// folder so the installer's helper, which runs as that owner, reads the
// bundle there). launchroomd never has the guard directory mounted.
func privateTaskDir(projectDir string, id state.TaskID) (string, error) {
	dir := guardTaskDir(projectDir, id)
	uid, gid := -1, -1
	if st, err := os.Stat(projectDir); err == nil {
		if sys, ok := st.Sys().(*syscall.Stat_t); ok {
			uid, gid = int(sys.Uid), int(sys.Gid)
		}
	}
	for i, d := range []string{filepath.Join(projectDir, dirGuard), filepath.Dir(dir), dir} {
		if err := os.Mkdir(d, 0o700); err != nil && !errors.Is(err, fs.ErrExist) {
			return "", err
		}
		if st, err := os.Lstat(d); err != nil || !st.IsDir() {
			return "", fmt.Errorf("%s is not a directory", d)
		}
		if i > 0 {
			if err := os.Chmod(d, 0o700); err != nil { //nolint:gosec // a directory: the owner must be able to enter it
				return "", err
			}
		}
		if uid >= 0 {
			_ = os.Lchown(d, uid, gid)
		}
	}
	return dir, nil
}

// prepareGuarded is the supervisor's own verification on a guarded install
// (D49). launchroomd cannot reach the Docker socket there, but it writes the
// plan and the staged bundle: a compromised launchroomd must not be able to
// hand the supervisor (which has the socket) an installer of its own. So the
// supervisor, running launchroomd's previous (known-good) image:
//
//   - verifies the signed tarball again against guard/trust.json, which
//     launchroomd cannot write, with the embedded Sigstore root (it has no
//     network),
//   - requires the plan's target version to be the bundle's and newer than
//     its own version,
//   - extracts the bundle into guard/update/<task>/bundle and takes the
//     image pins from it (not from the plan),
//   - keeps the backup of the managed files there too, so a rollback never
//     restores files launchroomd could have changed.
//
// It returns the backup directory to use.
func (s *Supervisor) prepareGuarded(ctx context.Context, p *Plan) (string, error) {
	trust, err := loadTrustFile(guardTrustPath(p.ProjectDir))
	if err != nil {
		return "", fmt.Errorf("guarded install: %w", err)
	}
	trust.OfflineOnly = true
	v, err := NewVerifier(ctx, trust, VerifierOptions{TrustedRootJSON: s.TrustedRootJSON, Log: s.Log})
	if err != nil {
		return "", fmt.Errorf("guarded install: %w", err)
	}
	dir := taskDir(p.DataDir, p.TaskID)
	tarball, err := readLimited(filepath.Join(dir, fileBundleTar), maxBundleBytes)
	if err != nil {
		return "", fmt.Errorf("guarded install: the staged bundle: %w", err)
	}
	sig, err := readLimited(filepath.Join(dir, fileBundleSig), maxSigBundleBytes)
	if err != nil {
		return "", fmt.Errorf("guarded install: the staged signature: %w", err)
	}
	if err := v.Verify(tarball, sig, p.To); err != nil {
		return "", fmt.Errorf("guarded install: the staged bundle does not verify: %w", err)
	}
	b, err := ParseBundle(tarball)
	if err != nil {
		return "", fmt.Errorf("guarded install: %w", err)
	}
	if b.Version != p.To {
		return "", fmt.Errorf("guarded install: the signed bundle is version %q, the plan says %q", b.Version, p.To)
	}
	if s.Version != "" {
		if err := CheckNewer(s.Version, b.Version); err != nil {
			return "", fmt.Errorf("guarded install: %w", err)
		}
	}
	// An interrupted run's backup is the only copy of the previous version:
	// then only the bundle is unpacked again.
	stale := guardTaskDir(p.ProjectDir, p.TaskID)
	if pr, err := readProgress(filepath.Join(stale, dirBackup)); err != nil {
		return "", fmt.Errorf("guarded install: %w", err)
	} else if pr != nil {
		stale = filepath.Join(stale, dirBundle)
	}
	if err := os.RemoveAll(stale); err != nil {
		return "", err
	}
	own, err := privateTaskDir(p.ProjectDir, p.TaskID)
	if err != nil {
		return "", err
	}
	if err := b.Extract(filepath.Join(own, dirBundle)); err != nil {
		return "", err
	}
	p.BundleDir = filepath.Join(own, dirBundle)
	p.DaemonImage, p.ComposeImage = b.DaemonImage(), b.ComposeImage()
	if err := p.ComposeImage.Validate(); err != nil {
		return "", fmt.Errorf("guarded install: %w", err)
	}
	return filepath.Join(own, dirBackup), nil
}

func loadTrustFile(path string) (Trust, error) {
	t, err := LoadTrust(filepath.Dir(path))
	if errors.Is(err, fs.ErrNotExist) || errors.Is(err, ErrNoTrust) {
		return Trust{}, fmt.Errorf("%s is missing", path)
	}
	return t, err
}
