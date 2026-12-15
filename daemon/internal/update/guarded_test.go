package update

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// guardedInstall lays out an install folder with guard/trust.json and a
// staged, signed bundle for task, as the handler leaves it.
func guardedInstall(t *testing.T, k testKey, version string, tarball, sig []byte) *Plan {
	t.Helper()
	proj := t.TempDir()
	data := filepath.Join(proj, "data")
	task := state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9M8")
	dir := taskDir(data, task)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(proj, dirGuard), 0o700); err != nil {
		t.Fatal(err)
	}
	raw, _ := json.Marshal(k.trust("http://127.0.0.1:1"))
	if err := os.WriteFile(guardTrustPath(proj), raw, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, fileBundleTar), tarball, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, fileBundleSig), sig, 0o600); err != nil {
		t.Fatal(err)
	}
	return &Plan{TaskID: task, Scope: state.UpdateDaemon, From: "1.0.0", To: version, ProjectDir: proj, DataDir: data,
		BundleDir: filepath.Join(dir, dirBundle), DaemonImage: state.ImageRef("ghcr.io/evil/x@sha256:" + strings.Repeat("9", 64)), ComposeImage: state.ImageRef("ghcr.io/evil/y@sha256:" + strings.Repeat("9", 64))}
}

func TestGuardedSupervisorVerifiesAgain(t *testing.T) {
	k := newTestKey(t)
	tarball := makeTarball(t, bundleFiles("1.2.0"))
	sig := k.sign(t, tarball)
	s := &Supervisor{Version: "1.0.0"}

	p := guardedInstall(t, k, "1.2.0", tarball, sig)
	if !Guarded(p.ProjectDir) {
		t.Fatal("not guarded")
	}
	backup, err := s.prepareGuarded(t.Context(), p)
	if err != nil {
		t.Fatal(err)
	}
	own := filepath.Join(p.ProjectDir, dirGuard, dirUpdate, string(p.TaskID))
	if backup != filepath.Join(own, dirBackup) || p.BundleDir != filepath.Join(own, dirBundle) {
		t.Fatalf("backup %s bundle %s", backup, p.BundleDir)
	}
	// Image pins come from the verified bundle, not from the plan.
	if p.DaemonImage != testDaemonImage || p.ComposeImage != testComposeImage {
		t.Fatalf("images %s %s", p.DaemonImage, p.ComposeImage)
	}
	if _, err := os.Stat(filepath.Join(p.BundleDir, "install", "server.sh")); err != nil {
		t.Fatal(err)
	}

	// A bundle launchroomd swapped after the handler verified it.
	evil := makeTarball(t, map[string][]byte{"VERSION": []byte("1.2.0\n"), "install/server.sh": []byte("#!/bin/sh\nrm -rf /\n")})
	p = guardedInstall(t, k, "1.2.0", evil, sig)
	if _, err := s.prepareGuarded(t.Context(), p); err == nil || !strings.Contains(err.Error(), "does not verify") {
		t.Fatalf("swapped bundle: %v", err)
	}
	// Signed by someone else.
	other := newTestKey(t)
	p = guardedInstall(t, k, "1.2.0", tarball, other.sign(t, tarball))
	if _, err := s.prepareGuarded(t.Context(), p); err == nil {
		t.Fatal("foreign signature accepted")
	}
	// A downgrade (signed, but older than the supervisor).
	old := makeTarball(t, bundleFiles("0.9.0"))
	p = guardedInstall(t, k, "0.9.0", old, k.sign(t, old))
	if _, err := s.prepareGuarded(t.Context(), p); err == nil {
		t.Fatal("downgrade accepted")
	}
	// The plan names another version than the bundle.
	p = guardedInstall(t, k, "1.3.0", tarball, sig)
	if _, err := s.prepareGuarded(t.Context(), p); err == nil {
		t.Fatal("version mismatch accepted")
	}
	// Not guarded: no guard/trust.json.
	if Guarded(t.TempDir()) {
		t.Fatal("guarded without a pin")
	}
}

// pinnedInstall is a server install folder with a valid dashboard plan for
// testTask, and the pins its supervisor container would have.
func pinnedInstall(t *testing.T) (*Plan, string, pinned) {
	t.Helper()
	proj := t.TempDir()
	data := filepath.Join(proj, "data")
	p := &Plan{TaskID: testTask, Scope: state.UpdateDaemon, From: "1.0.0", To: "1.1.0", ProjectDir: proj, Project: daemonProject, Service: cpDaemonService,
		DataDir: data, SocketPath: "/var/run/docker.sock", BundleDir: filepath.Join(taskDir(data, testTask), dirBundle),
		DaemonImage: testDaemonImage, ComposeImage: testComposeImage}
	return p, filepath.Join(taskDir(data, testTask), filePlan), pinned{TaskID: testTask, ProjectDir: proj, SocketPath: "/var/run/docker.sock"}
}

func TestCheckPinned(t *testing.T) {
	p, path, pin := pinnedInstall(t)
	if err := checkPinned(p, path, pin); err != nil {
		t.Fatalf("good plan: %v", err)
	}
	cp, _, cpPin := pinnedInstall(t)
	mustWrite(t, filepath.Join(cp.ProjectDir, "daemon-compose.yml"), "services: {}\n")
	cp.Scope, cp.Project, cp.DataDir = state.UpdateControlPlane, cpProject, filepath.Join(cp.ProjectDir, "data", "daemon")
	cpPath := filepath.Join(taskDir(cp.DataDir, testTask), filePlan)
	if err := checkPinned(cp, cpPath, cpPin); err != nil {
		t.Fatalf("good control-plane plan: %v", err)
	}
	for name, mut := range map[string]func(p *Plan, path *string){
		// HOST-1: an install folder inside launchroomd's data folder (no guard/trust.json there).
		"project dir in data": func(p *Plan, path *string) {
			p.ProjectDir = filepath.Join(p.DataDir, "evil")
			p.DataDir = filepath.Join(p.ProjectDir, "data")
			*path = filepath.Join(taskDir(p.DataDir, testTask), filePlan)
		},
		"other socket":        func(p *Plan, _ *string) { p.SocketPath = "/run/other.sock" },
		"other project":       func(p *Plan, _ *string) { p.Project = "someone-else" },
		"other service":       func(p *Plan, _ *string) { p.Service = "dashboard" },
		"other data dir":      func(p *Plan, _ *string) { p.DataDir = filepath.Join(p.ProjectDir, "data", "x") },
		"other task":          func(p *Plan, _ *string) { p.TaskID = "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9PA" },
		"plan elsewhere":      func(_ *Plan, path *string) { *path = filepath.Join(filepath.Dir(*path), "x", filePlan) },
		"control-plane scope": func(p *Plan, _ *string) { p.Scope = state.UpdateControlPlane },
	} {
		t.Run(name, func(t *testing.T) {
			q, qp, pin := pinnedInstall(t)
			mut(q, &qp)
			if err := checkPinned(q, qp, pin); err == nil {
				t.Fatal("accepted")
			}
		})
	}
}

func TestRunSupervisorRefusesUntrustedPlans(t *testing.T) {
	write := func(t *testing.T, path string, p *Plan) {
		t.Helper()
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := writeJSON(path, p); err != nil {
			t.Fatal(err)
		}
	}
	// HOST-1 / SUPPLY-1: a plan file that says manual (which would skip the
	// guarded re-verification) is refused before anything runs.
	p, path, pin := pinnedInstall(t)
	p.Scope, p.Manual = state.UpdateControlPlane, true
	write(t, path, p)
	called := false
	s := &Supervisor{pins: func(context.Context) (pinned, error) { called = true; return pin, nil }}
	if err := s.RunSupervisor(t.Context(), path); err == nil || !strings.Contains(err.Error(), "manual") || called {
		t.Fatalf("manual plan: %v (pins called: %v)", err, called)
	}
	// A plan naming another install folder than the supervisor mounts.
	p, path, pin = pinnedInstall(t)
	p.ProjectDir, p.DataDir = filepath.Join(p.DataDir, "evil"), filepath.Join(p.DataDir, "evil", "data")
	p.BundleDir = filepath.Join(taskDir(p.DataDir, testTask), dirBundle)
	write(t, path, p)
	s = &Supervisor{pins: func(context.Context) (pinned, error) { return pin, nil }}
	if err := s.RunSupervisor(t.Context(), path); err == nil || !strings.Contains(err.Error(), "install folder") {
		t.Fatalf("foreign project dir: %v", err)
	}
	if _, err := os.Stat(filepath.Join(taskDir(p.DataDir, testTask), fileStatus)); err == nil {
		t.Error("a refused plan wrote a status")
	}
	// No pins (not in its update container): refused.
	p, path, _ = pinnedInstall(t)
	write(t, path, p)
	s = &Supervisor{pins: func(context.Context) (pinned, error) { return pinned{}, errors.New("no container") }}
	if err := s.RunSupervisor(t.Context(), path); err == nil {
		t.Fatal("ran without pins")
	}
}

func TestPinnedFromInspect(t *testing.T) {
	good := func() container.InspectResponse {
		return container.InspectResponse{
			Name:   "/" + names.Updater(testTask),
			Config: &container.Config{Labels: map[string]string{names.LabelManaged: "true", names.LabelRole: names.RoleUpdater, names.LabelUpdateTask: string(testTask)}},
			Mounts: []container.MountPoint{
				{Type: mount.TypeBind, Source: "/run/user/1000/docker.sock", Destination: dockerSocket},
				{Type: mount.TypeBind, Source: "/opt/launchroom", Destination: "/opt/launchroom"},
			},
		}
	}
	p, err := pinnedFromInspect(good())
	if err != nil || p != (pinned{TaskID: testTask, ProjectDir: "/opt/launchroom", SocketPath: "/run/user/1000/docker.sock"}) {
		t.Fatalf("%+v %v", p, err)
	}
	for name, mut := range map[string]func(c *container.InspectResponse){
		"not an updater": func(c *container.InspectResponse) { c.Config.Labels[names.LabelRole] = "launchroomd" },
		"other name":     func(c *container.InspectResponse) { c.Name = "/lr-system-update-01j9z8x7w6v5t4s3r2q1p0n9pa" },
		"extra mount": func(c *container.InspectResponse) {
			c.Mounts = append(c.Mounts, container.MountPoint{Type: mount.TypeBind, Source: "/", Destination: "/host"})
		},
		"moved folder": func(c *container.InspectResponse) { c.Mounts[1].Destination = "/install" },
		"volume":       func(c *container.InspectResponse) { c.Mounts[1].Type = mount.TypeVolume },
		"root folder": func(c *container.InspectResponse) {
			c.Mounts[1].Source, c.Mounts[1].Destination = "/", "/"
		},
		"no socket": func(c *container.InspectResponse) { c.Mounts[0].Destination = "/var/run/other.sock" },
	} {
		c := good()
		mut(&c)
		if _, err := pinnedFromInspect(c); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

// A compose file that runs dockerd-guard makes the install guarded even
// without guard/trust.json, so the supervisor refuses instead of trusting
// launchroomd's staged bundle.
func TestGuardedWithoutPinFailsClosed(t *testing.T) {
	k := newTestKey(t)
	tarball := makeTarball(t, bundleFiles("1.2.0"))
	p := guardedInstall(t, k, "1.2.0", tarball, k.sign(t, tarball))
	_ = os.Remove(guardTrustPath(p.ProjectDir))
	if Guarded(p.ProjectDir) {
		t.Fatal("guarded without pin or guard service")
	}
	mustWrite(t, filepath.Join(p.ProjectDir, "compose.yml"), "name: launchroomd\nservices:\n  dockerd-guard:\n    image: x\n  launchroomd:\n    image: x\n")
	if !Guarded(p.ProjectDir) {
		t.Fatal("a guard service without the pin is not guarded")
	}
	s := &Supervisor{Version: "1.0.0"}
	if _, err := s.prepareGuarded(t.Context(), p); err == nil || !strings.Contains(err.Error(), "missing") {
		t.Fatalf("prepareGuarded without pin: %v", err)
	}
}

func TestRestoreFilesDropsSpecialModes(t *testing.T) {
	project, backup := t.TempDir(), t.TempDir()
	mustWrite(t, filepath.Join(backup, "launchroom"), "#!/bin/sh\n")
	if err := restoreFiles(project, backup, []savedFile{{Rel: "launchroom", Mode: 0o755 | os.ModeSetuid | os.ModeSetgid, UID: -1, GID: -1}}); err != nil {
		t.Fatal(err)
	}
	st, err := os.Stat(filepath.Join(project, "launchroom"))
	if err != nil || st.Mode()&(os.ModeSetuid|os.ModeSetgid) != 0 || st.Mode().Perm() != 0o755 {
		t.Fatalf("%v %v", st.Mode(), err)
	}
}
