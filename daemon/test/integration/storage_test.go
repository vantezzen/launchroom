//go:build integration

package integration

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"net/netip"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/moby/moby/client"
	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Storages (D170) on small loop disks of this dind's own: every device the
// tests format is a file they created.

// declaredByLabel is a NodeState that declares every service volume there
// is, for tests that create their volumes by hand.
func declaredByLabel(e *docker.Engine) docker.DeclaredVolumes {
	return docker.DeclaredVolumes{NodeState: func() *state.NodeState {
		vols, err := e.ListVolumes(context.Background())
		if err != nil {
			return nil
		}
		ns := &state.NodeState{}
		for _, v := range vols {
			if id := state.VolumeID(v.Labels[names.LabelVolume]); id.Validate() == nil {
				ns.Volumes = append(ns.Volumes, state.VolumeSpec{ID: id, Name: state.HostName(v.Name)})
			}
		}
		return ns
	}}
}

const loopCtlGetFree = 0x4C82 // LOOP_CTL_GET_FREE

// loopDisk is an attached disk backed by a file.
type loopDisk struct {
	file string
	name string // loop3
	dev  state.DeviceNumber
	size int64
	uuid state.FilesystemUUID
}

func newLoopDisk(t *testing.T, size int64) *loopDisk {
	t.Helper()
	f, err := os.CreateTemp("/var/lib/docker", "lr-itest-disk-")
	if err != nil {
		t.Fatal(err)
	}
	if err := f.Truncate(size); err != nil {
		t.Fatal(err)
	}
	_ = f.Close()
	d := &loopDisk{file: f.Name(), size: size}
	t.Cleanup(func() { _ = os.Remove(d.file) })
	d.attach(t)
	t.Cleanup(func() { d.detach(t) })
	return d
}

// attach connects the file to a free loop device of the kernel.
func (d *loopDisk) attach(t *testing.T) {
	t.Helper()
	ctl, err := os.OpenFile("/dev/loop-control", os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = ctl.Close() }()
	file, err := os.OpenFile(d.file, os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = file.Close() }()
	for range 20 {
		n, err := unix.IoctlRetInt(int(ctl.Fd()), loopCtlGetFree)
		if err != nil {
			t.Fatal(err)
		}
		name := "loop" + strconv.Itoa(n)
		if err := unix.Mknod("/dev/"+name, unix.S_IFBLK|0o600, int(unix.Mkdev(7, uint32(n)))); err != nil && !errors.Is(err, unix.EEXIST) { //nolint:gosec // a loop device number is small
			t.Fatal(err)
		}
		loop, err := os.OpenFile("/dev/"+name, os.O_RDWR, 0)
		if err != nil {
			t.Fatal(err)
		}
		err = unix.IoctlSetInt(int(loop.Fd()), unix.LOOP_SET_FD, int(file.Fd()))
		_ = loop.Close()
		if errors.Is(err, unix.EBUSY) {
			continue // somebody else took it
		}
		if err != nil {
			t.Fatal(err)
		}
		d.name, d.dev = name, state.DeviceNumber("7:"+strconv.Itoa(n))
		d.link(t)
		return
	}
	t.Fatal("no free loop device")
}

// link does what udev does on a real server.
func (d *loopDisk) link(t *testing.T) {
	t.Helper()
	if d.uuid == "" {
		return
	}
	if err := os.MkdirAll("/dev/disk/by-uuid", 0o750); err != nil {
		t.Fatal(err)
	}
	l := "/dev/disk/by-uuid/" + string(d.uuid)
	_ = os.Remove(l)
	if err := os.Symlink("../../"+d.name, l); err != nil {
		t.Fatal(err)
	}
}

// udev links the disk by uuid the way the real one does: only once this
// server's own device node was closed after writing, never for a copy of the
// node in a container.
func (d *loopDisk) udev(t *testing.T, uuid state.FilesystemUUID) {
	t.Helper()
	d.uuid = uuid
	want, err := hex.DecodeString(strings.ReplaceAll(string(uuid), "-", ""))
	if err != nil {
		t.Fatal(err)
	}
	fd, err := unix.InotifyInit1(unix.IN_CLOEXEC | unix.IN_NONBLOCK)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := unix.InotifyAddWatch(fd, "/dev/"+d.name, unix.IN_CLOSE_WRITE); err != nil {
		t.Fatal(err)
	}
	events := os.NewFile(uintptr(fd), "inotify") //nolint:gosec // a descriptor
	done := make(chan struct{})
	go func() {
		defer close(done)
		for buf := make([]byte, 4096); ; {
			if _, err := events.Read(buf); err != nil {
				return
			}
			got := make([]byte, len(want))
			node, err := os.Open("/dev/" + d.name)
			if err != nil {
				continue
			}
			_, err = node.ReadAt(got, 1024+0x68) // ext4's s_uuid
			_ = node.Close()
			if err == nil && bytes.Equal(got, want) {
				d.link(t)
				return
			}
		}
	}()
	t.Cleanup(func() { _ = events.Close(); <-done })
}

func (d *loopDisk) detach(t *testing.T) {
	t.Helper()
	if d.name == "" {
		return
	}
	if d.uuid != "" {
		_ = os.Remove("/dev/disk/by-uuid/" + string(d.uuid))
	}
	loop, err := os.OpenFile("/dev/"+d.name, os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = loop.Close() }()
	if err := unix.IoctlSetInt(int(loop.Fd()), unix.LOOP_CLR_FD, 0); err != nil && !errors.Is(err, unix.ENXIO) {
		t.Errorf("detaching %s: %v", d.name, err)
	}
	d.name = ""
}

// testHostDisks is the server's disks, limited to the loop disks of the test: the
// kernel's other devices belong to the machine the dind runs on.
type testHostDisks struct {
	storage.ProcHost
	mine []string // backing files
}

func (h testHostDisks) Disks() ([]hostmounts.Disk, error) {
	all, err := h.ProcHost.Disks()
	return slices.DeleteFunc(all, func(d hostmounts.Disk) bool {
		b, err := os.ReadFile("/sys/block/" + d.Name + "/loop/backing_file")
		return err != nil || !slices.ContainsFunc(h.mine, func(f string) bool { return strings.HasSuffix(strings.TrimSpace(string(b)), filepath.Base(f)) })
	}), err
}

const itestInstall = state.InstallationID("ins_01J9Z8X7W6V5T4S3R2Q1P0N9N1")

// child is everything a launchroomd in a process of its own needs, so it
// can be killed at any moment.
type child struct {
	Host, Server, Dir, Digest, Key string
	Files                          []string
	State                          *state.NodeState
	Copy                           *state.VolumeCopySpec
	Setup                          *state.StorageSetupSpec
	Delete                         *state.VolumeDeletion
	Reconcile                      bool
	// Firewall applies the real one, as network storage needs it. KeepGoing
	// goes on after a failed pass.
	Firewall, KeepGoing bool

	resolve func(context.Context, string) ([]netip.Addr, error)
}

// daemonParts is launchroomd's storage manager and reconciler.
type daemonParts struct {
	m     *storage.Manager
	recon *reconcile.Reconciler
	ns    atomic.Pointer[state.NodeState]
	kick  chan struct{}
}

func newDaemonParts(ctx context.Context, e *docker.Engine, key *ecdh.PrivateKey, c child, level slog.Level) *daemonParts {
	log := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: level}))
	p := &daemonParts{kick: make(chan struct{}, 1)}
	p.ns.Store(c.State)
	server := state.ServerID(c.Server)
	root := func() string { return "/var/lib/docker" }
	kick := func() {
		select {
		case p.kick <- struct{}{}:
		default:
		}
	}
	marks := ""
	var rules func(context.Context) error
	if c.Firewall {
		marks = filepath.Join(c.Dir, "marks.json")
		fw := firewall.New(firewall.Options{
			Backend: firewall.NewBackend(), Networks: e.ListNetworks,
			NetworkStorages: func(ctx context.Context) ([]netip.AddrPort, error) { return p.m.Blocked(ctx) },
		})
		rules = fw.Sync
	}
	p.m = storage.New(storage.Options{
		Firewall: rules, Resolve: c.resolve,
		Docker: e, Tools: &storage.Runner{Docker: e, Server: server, Digest: c.Digest, Log: log},
		Host: testHostDisks{ProcHost: storage.ProcHost{DataRoot: root}, mine: c.Files}, DataRoot: root, Server: server, Dir: c.Dir,
		NodeState: p.ns.Load, OnReady: kick, LoopDisks: true, Log: log,
	})
	pol := policy.DefaultConfig()
	pol.AllowedRegistries = []string{"docker.io/library/"}
	p.recon = reconcile.New(reconcile.Options{
		ServerID: server, Docker: e, Policy: pol, Health: health.NewMonitor(ctx, health.MonitorOptions{}), Storages: p.m, Kick: kick, MarksFile: marks,
		EnvHashKey: docker.EnvHashKey(key.Bytes()),
		OpenEnv: func(s *state.WorkloadSpec) (map[string]secret.Secret, error) {
			return sealed.OpenWorkloadEnv(s.Env, key, server, s.ID)
		},
		StopGrace: 2 * time.Second, Log: log,
	})
	return p
}

const childEnv = "LR_ITEST_STORAGE_CHILD"

// storageChild runs one piece of launchroomd's work in this process and
// reports whether it was asked to.
func storageChild() bool {
	file := os.Getenv(childEnv)
	if file == "" {
		return false
	}
	if err := runChild(file); err != nil {
		fmt.Fprintln(os.Stderr, "child:", err)
		os.Exit(1)
	}
	return true
}

func runChild(file string) error {
	b, err := os.ReadFile(file)
	if err != nil {
		return err
	}
	var c child
	if err := json.Unmarshal(b, &c); err != nil {
		return err
	}
	raw, err := base64.StdEncoding.DecodeString(c.Key)
	if err != nil {
		return err
	}
	key, err := ecdh.X25519().NewPrivateKey(raw)
	if err != nil {
		return err
	}
	e, err := docker.NewEngine(docker.EngineOptions{Host: c.Host, ServerID: c.Server, UserAgent: "launchroom-itest"})
	if err != nil {
		return err
	}
	ctx := context.Background()
	p := newDaemonParts(ctx, e, key, c, slog.LevelWarn)
	switch {
	case c.Copy != nil:
		_, err = p.m.Copy(ctx, c.Copy, func(string, ...any) {}, nil)
	case c.Setup != nil:
		var res *state.StorageSetupResult
		if res, err = p.m.Setup(ctx, c.Setup); res != nil {
			err = nil // a refusal is an answer
			save(c, "setup.json", res)
		}
	case c.Delete != nil:
		if out, msg := p.m.Delete(ctx, *c.Delete); out != state.VolumeDeleted {
			err = fmt.Errorf("%s: %s", out, msg)
		}
	case c.Reconcile:
		go p.m.Run(ctx)
		var reported time.Time
		for err == nil {
			err = p.recon.Reconcile(ctx, c.State)
			if c.KeepGoing && err != nil {
				fmt.Fprintln(os.Stderr, "pass:", err)
				err = nil
			}
			if c.KeepGoing && time.Since(reported) > time.Second {
				reported = time.Now()
				save(c, "report.json", p.m.Report(ctx))
			}
			time.Sleep(50 * time.Millisecond)
		}
	}
	return err
}

// save leaves something for the test in the data folder.
func save(c child, name string, v any) {
	b, err := json.Marshal(v)
	if err == nil {
		err = atomicfile.Write(filepath.Join(c.Dir, name), b, 0o600)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "child:", err)
	}
}

type storageEnv struct {
	*env
	*daemonParts
	c     child
	netID state.NetworkID
	stop  func() // ends the watcher of the current launchroomd
}

// toolsDigest: Docker's classic image store (the default up to 28) knows an
// image by the digest a registry gave it, the newer one by its ID as well.
func toolsDigest(img client.ImageInspectResult) string {
	for _, r := range img.RepoDigests {
		if d, ok := strings.CutPrefix(r, names.StorageToolsImage+"@"); ok {
			return d
		}
	}
	return img.ID
}

func setupStorage(t *testing.T, disks ...*loopDisk) *storageEnv {
	t.Helper()
	e := setup(t)
	ctx := t.Context()
	img, err := e.api.ImageInspect(ctx, "launchroom-dev-storage-tools:dev")
	if err != nil {
		t.Skip("no storage tools image (make storage-tools-image)")
	}
	if _, err := e.api.ImageTag(ctx, client.ImageTagOptions{Source: "launchroom-dev-storage-tools:dev", Target: names.StorageToolsImage + ":dev"}); err != nil {
		t.Fatal(err)
	}
	digest := toolsDigest(img)
	guardAllowSystemDigest(t, names.SystemStorage, digest)
	s := &storageEnv{env: e, netID: state.NetworkID(randomID("net"))}
	s.c = child{Host: engineHost, Server: string(e.serverID), Dir: t.TempDir(), Digest: digest, Key: base64.StdEncoding.EncodeToString(e.key.Bytes())}
	for _, d := range disks {
		s.c.Files = append(s.c.Files, d.file)
	}
	s.c.State = s.state(nil, nil)
	s.restart(t)
	return s
}

// restart is a new launchroomd over the same data folder.
func (s *storageEnv) restart(t *testing.T) {
	t.Helper()
	if s.daemonParts != nil {
		s.recon.StopWatchers()
		s.stop()
	}
	// With its own engine, which remembers no containers (docker.known).
	engine, err := docker.NewEngine(docker.EngineOptions{Host: engineHost, ServerID: string(s.serverID), UserAgent: "launchroom-itest"})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = engine.Close() })
	s.engine = engine
	s.daemonParts = newDaemonParts(t.Context(), s.engine, s.key, s.c, slog.LevelInfo)
	s.rec = s.recon
	ctx, cancel := context.WithCancel(context.Background())
	var wg sync.WaitGroup
	m := s.m
	wg.Go(func() { m.Run(ctx) })
	s.stop = sync.OnceFunc(func() { cancel(); wg.Wait() })
	t.Cleanup(s.stop)
}

func (s *storageEnv) state(storages []state.StorageSpec, vols []state.VolumeSpec, workloads ...state.WorkloadSpec) *state.NodeState {
	return &state.NodeState{
		TypeMeta: state.NewTypeMeta(state.KindNodeState), ServerID: s.serverID, Version: 1, IssuedAt: time.Now().UTC(),
		Networks: []state.NetworkSpec{{ID: s.netID, Name: "lr-e_storage", Subnet: "10.231.252.0/24"}},
		Storages: storages, Volumes: vols, Workloads: workloads, Ambassadors: []state.AmbassadorSpec{}, Routes: []state.RouteSpec{},
		Firewall: state.FirewallSpec{MeshAllow: []state.MeshAllowRule{}},
	}
}

func (s *storageEnv) use(t *testing.T, ns *state.NodeState) {
	t.Helper()
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	s.c.State = ns
	s.ns.Store(ns)
	s.m.NodeStateChanged()
}

// kill runs a piece of work in a launchroomd of its own and kills it as
// soon as now says so. It reports whether the work was still running.
func (s *storageEnv) kill(t *testing.T, c child, now func() bool) bool {
	t.Helper()
	b, err := json.Marshal(c)
	if err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(t.TempDir(), "child.json")
	if err := os.WriteFile(file, b, 0o600); err != nil {
		t.Fatal(err)
	}
	self, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	cmd := exec.CommandContext(t.Context(), self) //nolint:gosec,forbidigo // this test binary
	cmd.Env = append(os.Environ(), childEnv+"="+file)
	cmd.Stderr = os.Stderr
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	deadline := time.After(3 * time.Minute)
	for {
		select {
		case err := <-done:
			t.Logf("the work ended before the kill: %v", err)
			return false
		case <-deadline:
			_ = cmd.Process.Kill()
			t.Fatal("never got to the point of the kill")
		case <-time.After(5 * time.Millisecond):
			if now() {
				_ = cmd.Process.Kill()
				return <-done != nil
			}
		}
	}
}

// helperRuns reports whether a storage helper with the command verb runs.
func (s *storageEnv) helperRuns(verb string) func() bool {
	return func() bool {
		cs, err := s.api.ContainerList(context.Background(), client.ContainerListOptions{})
		if err != nil {
			return false
		}
		for _, c := range cs.Items {
			if strings.HasPrefix(c.Labels[names.LabelHelper], "storage") && strings.Contains(c.Command, verb) {
				return true
			}
		}
		return false
	}
}

func newUUID() state.FilesystemUUID {
	b := make([]byte, 16)
	_, _ = rand.Read(b)
	b[6], b[8] = b[6]&0x0f|0x40, b[8]&0x3f|0x80
	return state.FilesystemUUID(fmt.Sprintf("%x-%x-%x-%x-%x", b[:4], b[4:6], b[6:8], b[8:10], b[10:]))
}

// formatSpec formats and sets up d as a new storage.
func (d *loopDisk) formatSpec() *state.StorageSetupSpec {
	return &state.StorageSetupSpec{
		Action:  state.StorageFormat,
		Storage: state.StorageSpec{ID: state.StorageID(randomID("sto")), Installation: itestInstall, Kind: state.StorageDisk, Filesystem: "ext4", UUID: newUUID()},
		Disk:    &state.StorageDevice{Device: d.dev, SizeBytes: d.size},
	}
}

func (s *storageEnv) format(t *testing.T, d *loopDisk) state.StorageSpec {
	t.Helper()
	spec := d.formatSpec()
	d.udev(t, spec.Storage.UUID)
	res, err := s.m.Setup(t.Context(), spec)
	if err != nil || res.Marker == nil || res.Marker.Storage != spec.Storage.ID {
		t.Fatalf("format: %+v %v", res, err)
	}
	return spec.Storage
}

func volumeName() state.HostName {
	b := make([]byte, 8)
	_, _ = rand.Read(b)
	return state.HostName(fmt.Sprintf("lr-v_%x", b))
}

func (s *storageEnv) free(t *testing.T, spec state.StorageSpec) int64 {
	t.Helper()
	if st := s.m.Check(t.Context(), spec); st != state.StorageReady {
		t.Fatalf("storage is %s", st)
	}
	n, ok := s.m.Free(spec.ID)
	if !ok {
		t.Fatal("no free space")
	}
	return n
}

// run applies a state in passes until done, like the reconcile loop.
func (s *storageEnv) run(t *testing.T, ns *state.NodeState, done func() bool) {
	t.Helper()
	s.use(t, ns)
	converge(t, s.env, ns, done)
}

const pgPass = "pw-storage-123456"

func (s *storageEnv) postgres(t *testing.T, vol state.VolumeID) state.WorkloadSpec {
	t.Helper()
	wl := state.WorkloadID(randomID("wl"))
	env, err := sealed.SealWorkloadEnv(state.WorkloadEnv{ServerID: s.serverID, WorkloadID: wl, Env: map[string]secret.Secret{
		"POSTGRES_USER": "app", "POSTGRES_PASSWORD": pgPass, "POSTGRES_DB": "app",
	}}, s.key.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return state.WorkloadSpec{
		ID: wl, Service: state.ServiceID(randomID("svc")), Environment: state.EnvironmentID(randomID("env")), Deployment: state.DeploymentID(randomID("dpl")),
		Image: postgresImage, Env: env, Resources: state.Resources{CPUs: 2, MemoryMB: 512, Pids: 512},
		Capabilities: []state.Capability{"CHOWN", "SETUID", "SETGID", "DAC_OVERRIDE", "FOWNER"},
		Networks:     []state.NetworkAttachment{{Network: s.netID, Aliases: []state.Slug{"db"}}},
		Mounts:       []state.Mount{{Volume: vol, Target: "/var/lib/postgresql"}},
		Restart:      state.RestartUnlessStopped, Role: state.RoleServing,
		Stop: &state.StopSpec{Signal: state.SignalInt, Timeout: "60s", NoInit: true},
	}
}

// sql runs a statement in the workload's running container.
func (s *storageEnv) sql(wl state.WorkloadID, q string) (string, error) {
	c, err := docker.WorkloadContainer(context.Background(), s.engine, wl)
	if err != nil || c == nil || !c.Running() {
		return "", fmt.Errorf("not running (%w)", err)
	}
	var out strings.Builder
	res, err := s.engine.ExecStream(context.Background(), c.ID, docker.ExecOptions{
		Argv: []string{"psql", "--host=127.0.0.1", "--username=app", "--dbname=app", "-v", "ON_ERROR_STOP=1", "-qXtA", "-c", q},
		Env:  []string{"PGPASSWORD=" + pgPass}, Stdout: &out,
	})
	if err != nil {
		return "", err
	}
	if res.ExitCode != 0 {
		return "", errors.New(res.Stderr)
	}
	return strings.TrimSpace(out.String()), nil
}

func (s *storageEnv) count(t *testing.T, wl state.WorkloadID) int64 {
	t.Helper()
	out, err := s.sql(wl, "SELECT count(*) FROM load")
	if err != nil {
		t.Fatal(err)
	}
	n, err := strconv.ParseInt(out, 10, 64)
	if err != nil {
		t.Fatal(err)
	}
	return n
}

// checksum reads every row: a hole in a table leaves pages postgres skips
// without an error.
func (s *storageEnv) checksum(t *testing.T, wl state.WorkloadID) string {
	t.Helper()
	out, err := s.sql(wl, "SELECT count(*), sum(hashtextextended(body, id)) FROM load")
	if err != nil {
		t.Fatal(err)
	}
	return out
}

func (s *storageEnv) ready(wl state.WorkloadID) func() bool {
	return func() bool { _, err := s.sql(wl, "SELECT 1"); return err == nil }
}

func (s *storageEnv) gone(wl state.WorkloadID) func() bool {
	return func() bool {
		c, err := docker.WorkloadContainer(context.Background(), s.engine, wl)
		return err == nil && (c == nil || !c.Running())
	}
}

func TestStorageSetup(t *testing.T) {
	d, dirty := newLoopDisk(t, 600<<20), newLoopDisk(t, 600<<20)
	s := setupStorage(t, d, dirty)
	ctx := t.Context()

	// A disk with something on it is never formatted.
	f, err := os.OpenFile("/dev/"+dirty.name, os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := f.WriteAt([]byte("somebody's data"), 600<<20-4096); err != nil {
		t.Fatal(err)
	}
	_ = f.Sync()
	_ = f.Close()
	spec := dirty.formatSpec()
	if res, err := s.m.Setup(ctx, spec); err == nil || res == nil || res.Refusal != state.SetupNotBlank {
		t.Fatalf("%+v %v", res, err)
	}
	spec.Disk.SizeBytes++
	if res, err := s.m.Setup(ctx, spec); err == nil || res == nil || res.Refusal != state.SetupChanged {
		t.Errorf("another disk: %+v %v", res, err)
	}

	sto := s.format(t, d)
	if st := s.m.Check(ctx, sto); st != state.StorageReady {
		t.Fatalf("state %s", st)
	}
	// The same disk again: a repeated task and a second storage.
	if res, err := s.m.Setup(ctx, &state.StorageSetupSpec{Action: state.StorageCreate, Storage: sto}); err != nil {
		t.Errorf("repeated: %+v %v", res, err)
	}
	// A disk that was formatted while the server missed it (up to 0.2.0): the
	// next try only opens it, and that is enough for the server to notice.
	missed := newLoopDisk(t, 600<<20)
	s.c.Files = append(s.c.Files, missed.file)
	s.restart(t)
	old := missed.formatSpec()
	if out, err := exec.CommandContext(ctx, "mkfs.ext4", "-q", "-U", string(old.Storage.UUID), "-L", "launchroom", "/dev/"+missed.name).CombinedOutput(); err != nil { //nolint:gosec,forbidigo // the test's own loop disk
		t.Fatalf("%v %s", err, out)
	}
	missed.udev(t, old.Storage.UUID)
	if res, err := s.m.Setup(ctx, old); err != nil || res.Marker == nil {
		t.Errorf("a disk the server missed: %+v %v", res, err)
	}
	other := sto
	other.ID = state.StorageID(randomID("sto"))
	if res, err := s.m.Setup(ctx, &state.StorageSetupSpec{Action: state.StorageCreate, Storage: other}); err == nil || res == nil || res.Refusal != state.SetupMarkerExists {
		t.Errorf("a second storage on the disk: %+v %v", res, err)
	}
	again := d.formatSpec()
	if res, err := s.m.Setup(ctx, again); err == nil || res == nil || res.Refusal == "" {
		t.Errorf("formatting a storage: %+v %v", res, err)
	}

	// The report offers the other disk, and this one as ready.
	s.use(t, s.state([]state.StorageSpec{sto}, nil))
	deadline := time.Now().Add(time.Minute)
	for {
		r := s.m.Report(ctx)
		if len(r.Storages) == 1 && r.Storages[0].State == state.StorageReady && slices.ContainsFunc(r.Found, func(f state.FoundStorage) bool { return f.Device == dirty.dev }) {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("report %+v", r)
		}
		time.Sleep(200 * time.Millisecond)
	}
	disk, skipped, err := s.m.Speed(ctx, sto.ID)
	if err != nil || (disk == nil) == (skipped == "") {
		t.Errorf("speed: %+v %q %v", disk, skipped, err)
	}
	t.Logf("speed: %+v %q", disk, skipped)
}

// A disk launchroom set up elsewhere is recognized while it isn't mounted.
func TestStorageIdentifyUnmounted(t *testing.T) {
	d := newLoopDisk(t, 600<<20)
	s := setupStorage(t, d)
	sto := s.format(t, d)
	// Another server: it knows nothing of the storage, and no volume has it mounted.
	for _, v := range []string{names.StorageVolume(sto.ID)} {
		_ = s.engine.RemoveVolume(t.Context(), v)
	}
	s.restart(t)
	deadline := time.Now().Add(time.Minute)
	for {
		for _, f := range s.m.Report(t.Context()).Found {
			if f.Device == d.dev && f.Filesystem == "ext4" {
				if f.UUID != sto.UUID || f.Marker == nil || f.Marker.Storage != sto.ID || f.MountPoint != "" {
					t.Fatalf("%+v", f)
				}
				return
			}
		}
		if time.Now().After(deadline) {
			t.Fatalf("%+v", s.m.Report(t.Context()))
		}
		time.Sleep(200 * time.Millisecond)
	}
}

// A guard that was killed leaves its probe behind, created and not started.
// It holds the storage's volume until launchroomd removes it.
func TestStorageLeftoverProbe(t *testing.T) {
	d := newLoopDisk(t, 600<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	sto := s.format(t, d)
	h := storagevol.Helper{
		Image: state.ImageRef(names.StorageToolsImage + "@" + s.c.Digest), Server: s.serverID, Storage: sto.ID,
		Command: storagevol.Command{Verb: storagevol.VerbProbe},
	}
	cfg, hc, err := h.Container()
	if err != nil {
		t.Fatal(err)
	}
	id, err := s.engine.CreateContainer(ctx, &docker.ContainerCreate{Name: h.NewName(), Config: cfg, HostConfig: hc})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = s.engine.RemoveContainer(context.Background(), id) })
	volume := names.StorageVolume(sto.ID)
	if err := s.engine.RemoveVolume(ctx, volume); err == nil {
		t.Fatal("the leftover doesn't hold the volume")
	}
	r := &storage.Runner{Docker: s.engine, Server: s.serverID, Digest: s.c.Digest, Log: slog.New(slog.DiscardHandler), LeftoverAfter: time.Second}
	r.SweepProbes(ctx)
	if _, err := s.engine.InspectContainer(ctx, id); err != nil {
		t.Fatalf("removed at first sight: %v", err)
	}
	time.Sleep(1500 * time.Millisecond)
	r.SweepProbes(ctx)
	if _, err := s.engine.InspectContainer(ctx, id); !errors.Is(err, docker.ErrNotFound) {
		t.Fatalf("still there: %v", err)
	}
	if err := s.engine.RemoveVolume(ctx, volume); err != nil {
		t.Fatalf("the volume can't be removed: %v", err)
	}
}

// A disk with files that isn't mounted: never formatted, and unchanged. A
// disk with something launchroom has no name for isn't offered as new.
func TestStorageNotBlankIsKept(t *testing.T) {
	d, raw := newLoopDisk(t, 600<<20), newLoopDisk(t, 600<<20)
	s := setupStorage(t, d, raw)
	ctx := t.Context()
	s.format(t, d)
	at := t.TempDir()
	mounted := func(work func()) {
		t.Helper()
		if err := unix.Mount("/dev/"+d.name, at, "ext4", 0, ""); err != nil {
			t.Fatal(err)
		}
		work()
		if err := unix.Unmount(at, 0); err != nil {
			t.Fatal(err)
		}
	}
	want := bytes.Repeat([]byte("photo"), 1<<20)
	mounted(func() {
		if err := os.WriteFile(filepath.Join(at, "photo.raw"), want, 0o600); err != nil {
			t.Fatal(err)
		}
	})
	f, err := os.OpenFile("/dev/"+raw.name, os.O_RDWR, 0)
	if err != nil {
		t.Fatal(err)
	}
	_, werr := f.WriteAt([]byte("x"), raw.size-100)
	if err := errors.Join(werr, f.Close()); err != nil {
		t.Fatal(err)
	}
	for _, disk := range []*loopDisk{d, raw} {
		res, err := s.m.Setup(ctx, disk.formatSpec())
		if err == nil || res == nil || res.Refusal != state.SetupNotBlank {
			t.Fatalf("%s: %+v %v", disk.name, res, err)
		}
	}
	mounted(func() {
		if got, err := os.ReadFile(filepath.Join(at, "photo.raw")); err != nil || !bytes.Equal(got, want) {
			t.Fatalf("the file changed: %d bytes, %v", len(got), err)
		}
	})
	s.restart(t)
	eventuallyTrue(t, "the raw disk is reported as not usable", func() bool {
		return slices.ContainsFunc(s.m.Report(ctx).Found, func(f state.FoundStorage) bool {
			return f.Device == raw.dev && f.Filesystem == "" && f.Blocked == state.BlockFilesystem
		})
	})
}

// The dashboard cancels a copy and asks for its target's deletion at once.
func TestStorageCopyCancelledAndDeleted(t *testing.T) {
	d := newLoopDisk(t, 2500<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	sto := s.format(t, d)
	before := s.free(t, sto)
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName()}
	w := s.postgres(t, vol.ID)
	vol.Service = w.Service
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)
	s.run(t, ns, s.ready(w.ID))
	data := make([]byte, 1<<20)
	_, _ = rand.Read(data)
	f, err := os.Create(filepath.Join("/var/lib/docker/volumes", string(vol.Name), "_data", "big"))
	if err != nil {
		t.Fatal(err)
	}
	for range 1200 {
		if _, err := f.Write(data); err != nil {
			t.Fatal(err)
		}
	}
	if err := f.Close(); err != nil {
		t.Fatal(err)
	}
	cs := &state.VolumeCopySpec{
		Volume: vol.ID, Service: vol.Service, Environment: w.Environment, Pass: state.CopyLive,
		Source: state.VolumeLocation{Name: vol.Name}, Target: state.VolumeLocation{Name: volumeName(), Storage: sto.ID},
	}
	cctx, cancel := context.WithCancel(ctx)
	defer cancel()
	ended := make(chan error, 1)
	go func() { _, err := s.m.Copy(cctx, cs, t.Logf, nil); ended <- err }()
	eventuallyTrue(t, "the copy writes", s.helperRuns("copy"))
	time.Sleep(300 * time.Millisecond)

	after := *ns
	after.DeleteVolumes = []state.VolumeDeletion{{
		ID: vol.ID, Name: cs.Target.Name, Service: vol.Service, Environment: w.Environment, Storage: sto.ID, Copy: true, RequestedAt: time.Now().UTC(),
	}}
	s.use(t, &after)
	if err := s.rec.Reconcile(ctx, &after); err != nil {
		t.Fatal(err)
	}
	for _, r := range s.rec.VolumeDeletions() {
		if r.Outcome == state.VolumeDeleted && s.helperRuns("copy")() {
			t.Fatal("deleted while the copy writes")
		}
	}
	cancel()
	s.run(t, &after, func() bool {
		r := s.rec.VolumeDeletions()
		return len(r) == 1 && r[0].Outcome == state.VolumeDeleted
	})
	if err := <-ended; err == nil {
		t.Fatal("the copy finished before it was cancelled")
	}
	if s.helperRuns("copy")() {
		t.Fatal("a copy helper still runs")
	}
	time.Sleep(2 * time.Second)
	if left := before - s.free(t, sto); left > 8<<20 {
		t.Fatalf("%d bytes left on the storage", left)
	}
	if res, err := s.m.Copy(ctx, cs, t.Logf, nil); err == nil || res.Refusal == "" {
		t.Fatalf("a late copy ran: %+v %v", res, err)
	}
	s.run(t, s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}), s.gone(w.ID))
}

// A database on a storage: it waits for its disk after a reboot and when
// the disk is pulled, never starts on an empty folder, and deleting its
// volume frees the space.
func TestStorageServiceDiskMissingAndDelete(t *testing.T) {
	d := newLoopDisk(t, 1200<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	sto := s.format(t, d)
	before := s.free(t, sto)
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Storage: sto.ID}
	w := s.postgres(t, vol.ID)
	vol.Service = w.Service
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)
	s.run(t, ns, s.ready(w.ID))
	if _, err := s.sql(w.ID, "CREATE TABLE load (id bigint, body text); INSERT INTO load SELECT g, repeat('x', 500) FROM generate_series(1, 200000) g; CHECKPOINT"); err != nil {
		t.Fatal(err)
	}
	if used := before - s.free(t, sto); used < 100<<20 {
		t.Fatalf("only %d bytes used on the disk", used)
	}
	info, err := s.api.ContainerInspect(ctx, containerID(t, s, w.ID), client.ContainerInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if m := info.Container.Mounts; len(m) != 1 || m[0].Name != string(vol.Name) {
		t.Fatalf("mounts %+v", m)
	}

	// The disk is pulled while the server is off. After the boot Docker
	// can't start the container; launchroomd holds it.
	stop := func() {
		t.Helper()
		if err := s.engine.StopContainer(ctx, containerID(t, s, w.ID), 60*time.Second); err != nil { //nolint:contextcheck // containerID bounds itself
			t.Fatal(err)
		}
	}
	stop()
	d.detach(t)
	s.restart(t)
	s.use(t, ns)
	for range 3 {
		if err := s.rec.Reconcile(ctx, ns); err != nil {
			t.Logf("reconcile: %v", err)
		}
	}
	if st := status(s.rec, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMissing {
		t.Fatalf("without its disk: %+v", st)
	}
	del := state.VolumeDeletion{ID: vol.ID, Name: vol.Name, Service: vol.Service, Environment: w.Environment, Storage: sto.ID, RequestedAt: time.Now().UTC()}
	if out, _ := s.m.Delete(ctx, del); out != state.VolumeRefused {
		t.Fatalf("deletion without the disk: %s", out)
	}
	// Back, on another device number.
	filler := newLoopDisk(t, 1<<20)
	d.attach(t)
	_ = filler
	s.m.Check(ctx, sto)
	converge(t, s.env, ns, s.ready(w.ID))
	if n := s.count(t, w.ID); n != 200000 {
		t.Fatalf("%d rows", n)
	}

	// An empty disk in its place: refused, even with the right UUID.
	stop()
	d.detach(t)
	blank := newLoopDisk(t, 600<<20)
	s.c.Files = append(s.c.Files, blank.file)
	s.restart(t)
	fresh := blank.formatSpec()
	fresh.Storage.UUID = sto.UUID
	blank.uuid = sto.UUID
	blank.link(t)
	if _, err := s.m.Setup(ctx, fresh); err != nil {
		t.Fatal(err)
	}
	_ = s.engine.RemoveVolume(ctx, names.StorageVolume(fresh.Storage.ID))
	s.restart(t)
	s.use(t, ns)
	s.m.Check(ctx, sto)
	for range 2 {
		_ = s.rec.Reconcile(ctx, ns)
	}
	if st := status(s.rec, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMismatch {
		t.Fatalf("with another disk: %+v", st)
	}
	blank.detach(t)
	d.attach(t)
	s.m.Check(ctx, sto)
	converge(t, s.env, ns, s.ready(w.ID))
	if n := s.count(t, w.ID); n != 200000 {
		t.Fatalf("%d rows", n)
	}

	// Gone from the state, then deleted.
	s.run(t, s.state([]state.StorageSpec{sto}, nil), s.gone(w.ID))
	ns = s.state([]state.StorageSpec{sto}, nil)
	ns.DeleteVolumes = []state.VolumeDeletion{del}
	s.run(t, ns, func() bool { return len(s.rec.VolumeDeletions()) == 1 })
	if got := s.rec.VolumeDeletions()[0]; got.Outcome != state.VolumeDeleted {
		t.Fatalf("%+v", got)
	}
	if after := s.free(t, sto); before-after > 8<<20 {
		t.Fatalf("%d bytes still used", before-after)
	}
}

// A filesystem the server mounted: launchroomd restarts its containers
// itself, and nothing starts on the bare folder once the mount is gone.
func TestStorageMountPoint(t *testing.T) {
	d := newLoopDisk(t, 1200<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	disk := s.format(t, d)
	at := "/mnt/lr-itest-" + randomID("m")[2:10]
	if err := os.MkdirAll(at, 0o750); err != nil {
		t.Fatal(err)
	}
	mount := func() {
		t.Helper()
		if err := unix.Mount("/dev/"+d.name, at, "ext4", 0, ""); err != nil {
			t.Fatal(err)
		}
	}
	mount()
	t.Cleanup(func() { _ = unix.Unmount(at, unix.MNT_DETACH); _ = os.Remove(at) })
	sto := state.StorageSpec{ID: disk.ID, Installation: disk.Installation, Kind: state.StorageMount, Filesystem: "ext4", MountPoint: state.HostMountPath(at)}
	res, err := s.m.Setup(ctx, &state.StorageSetupSpec{Action: state.StorageAdopt, Storage: sto, Expect: &state.StorageMarkerRef{Storage: sto.ID, Installation: sto.Installation}})
	if err != nil || res.Refusal != "" {
		t.Fatalf("%+v %v", res, err)
	}
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Storage: sto.ID}
	w := s.postgres(t, vol.ID)
	vol.Service = w.Service
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)
	s.run(t, ns, s.ready(w.ID))
	if _, err := s.sql(w.ID, "CREATE TABLE load AS SELECT generate_series(1, 1000) AS id"); err != nil {
		t.Fatal(err)
	}
	if e, err := os.ReadDir(filepath.Join(at, names.StorageFolder, string(vol.Name))); err != nil || len(e) == 0 {
		t.Fatalf("no data at the mount point: %v", err)
	}
	info, err := s.api.ContainerInspect(ctx, containerID(t, s, w.ID), client.ContainerInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if p := info.Container.HostConfig.RestartPolicy.Name; p != "" && p != "no" {
		t.Fatalf("Docker restarts it (%s), also without the mount", p)
	}

	// It crashes and comes back.
	crash := func() {
		t.Helper()
		if _, err := s.api.ContainerKill(ctx, containerID(t, s, w.ID), client.ContainerKillOptions{Signal: "KILL"}); err != nil { //nolint:contextcheck // containerID bounds itself
			t.Fatal(err)
		}
		eventuallyTrue(t, "the container is stopped", s.gone(w.ID)) //nolint:contextcheck // asks on its own
	}
	crash()
	converge(t, s.env, ns, s.ready(w.ID))

	// The mount goes away with it.
	crash()
	if err := unix.Unmount(at, 0); err != nil {
		t.Fatal(err)
	}
	s.m.Check(ctx, sto)
	for range 3 {
		_ = s.rec.Reconcile(ctx, ns)
		time.Sleep(time.Second)
	}
	if st := status(s.rec, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMissing {
		t.Fatalf("without its mount: %+v", st)
	}
	if e, err := os.ReadDir(at); err != nil || len(e) != 0 {
		t.Fatalf("something was written below the mount point: %v %v", e, err)
	}
	mount()
	s.m.Check(ctx, sto)
	converge(t, s.env, ns, s.ready(w.ID))
	if n := s.count(t, w.ID); n != 1000 {
		t.Fatalf("%d rows", n)
	}
	s.run(t, s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}), s.gone(w.ID))
}

func containerID(t *testing.T, s *storageEnv, wl state.WorkloadID) string {
	t.Helper()
	c, err := docker.WorkloadContainer(context.Background(), s.engine, wl)
	if err != nil || c == nil {
		t.Fatalf("container of %s: %v", wl, err)
	}
	return c.ID
}

// load writes batches until stop, and counts what the database confirmed.
type load struct {
	confirmed atomic.Int64
	started   atomic.Int64
	stop      chan struct{}
	wg        sync.WaitGroup
}

const batch = 1000

func (s *storageEnv) load(wl state.WorkloadID) *load {
	l := &load{stop: make(chan struct{})}
	l.wg.Go(func() {
		for {
			select {
			case <-l.stop:
				return
			default:
			}
			l.started.Add(batch)
			if _, err := s.sql(wl, fmt.Sprintf("INSERT INTO load SELECT g, repeat(md5(g::text), 16) FROM generate_series(1, %d) g", batch)); err == nil {
				l.confirmed.Add(batch)
			} else {
				l.started.Add(-batch)
				time.Sleep(20 * time.Millisecond)
			}
		}
	})
	return l
}

// Postgres under write load moves from Docker's own disk to a storage, with
// launchroomd killed in every step, and back to the old copy.
func TestStorageMovePostgresUnderLoad(t *testing.T) {
	d := newLoopDisk(t, 3<<30)
	s := setupStorage(t, d)
	ctx := t.Context()
	sto := s.format(t, d)
	disks := []state.StorageSpec{sto}
	s.use(t, s.state(disks, nil))
	if disk, skipped, err := s.m.Speed(ctx, sto.ID); err != nil || disk == nil {
		t.Errorf("speed: %q %v", skipped, err)
	} else {
		t.Logf("speed: %+v", *disk)
	}
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName()}
	w := s.postgres(t, vol.ID)
	vol.Service = w.Service
	source := s.state(disks, []state.VolumeSpec{vol}, w)
	s.run(t, source, s.ready(w.ID))
	if _, err := s.sql(w.ID, "CREATE TABLE load (id bigint, body text); INSERT INTO load SELECT g, repeat(md5(g::text), 16) FROM generate_series(1, 700000) g"); err != nil {
		t.Fatal(err)
	}
	base := s.count(t, w.ID)
	l := s.load(w.ID)
	stopLoad := sync.OnceFunc(func() { close(l.stop); l.wg.Wait() })
	defer stopLoad()

	target := volumeName()
	copySpec := func(p state.VolumeCopyPass) *state.VolumeCopySpec {
		return &state.VolumeCopySpec{Volume: vol.ID, Service: vol.Service, Environment: w.Environment, Pass: p,
			Source: state.VolumeLocation{Name: vol.Name}, Target: state.VolumeLocation{Name: target, Storage: sto.ID}}
	}
	logf := func(f string, a ...any) { t.Logf("copy: "+f, a...) }

	// copying: killed in the first pass, then two passes while it runs.
	c := s.c
	c.Copy = copySpec(state.CopyLive)
	if !s.kill(t, c, s.helperRuns("copy")) {
		t.Error("the live pass wasn't killed")
	}
	s.restart(t)
	for range 2 {
		start := time.Now()
		res, err := s.m.Copy(ctx, copySpec(state.CopyLive), logf, nil)
		if err != nil {
			t.Fatalf("%+v %v", res, err)
		}
		t.Logf("live pass: %+v in %s", res, time.Since(start))
	}
	// A final pass while it runs is refused.
	if res, err := s.m.Copy(ctx, copySpec(state.CopyFinal), logf, nil); err == nil || res.Refusal != state.CopySourceInUse {
		t.Fatalf("%+v %v", res, err)
	}

	// stopping: launchroomd is killed while the containers stop.
	stopped := s.state(disks, []state.VolumeSpec{vol})
	if err := stopped.Validate(); err != nil {
		t.Fatal(err)
	}
	c = s.c
	c.State, c.Reconcile = stopped, true
	began := time.Now()
	s.kill(t, c, func() bool { return time.Since(began) > 700*time.Millisecond })
	s.restart(t)
	s.run(t, stopped, s.gone(w.ID))
	stopLoad()
	confirmed := base + l.confirmed.Load()

	// finishing: killed in the final pass, then done.
	c = s.c
	c.Copy = copySpec(state.CopyFinal)
	if !s.kill(t, c, s.helperRuns("copy")) {
		t.Error("the final pass wasn't killed")
	}
	s.restart(t)
	start := time.Now()
	res, err := s.m.Copy(ctx, copySpec(state.CopyFinal), logf, nil)
	if err != nil || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	t.Logf("final pass: %+v in %s", res, time.Since(start))

	// switching: the new state, killed a few times on the way.
	moved := vol
	moved.Name, moved.Storage = target, sto.ID
	after := s.state(disks, []state.VolumeSpec{moved}, w)
	if err := after.Validate(); err != nil {
		t.Fatal(err)
	}
	for _, wait := range []time.Duration{150 * time.Millisecond, 500 * time.Millisecond, 1200 * time.Millisecond} {
		c = s.c
		c.State, c.Reconcile = after, true
		began := time.Now()
		s.kill(t, c, func() bool { return time.Since(began) > wait })
	}
	s.restart(t)
	s.run(t, after, s.ready(w.ID))
	got, sum := s.count(t, w.ID), s.checksum(t, w.ID)
	if got < confirmed || got > confirmed+batch {
		t.Fatalf("%d rows after the move, %d were confirmed", got, confirmed)
	}
	t.Logf("%d rows moved, %d of them written during the copy", got, got-base)
	if _, err := s.sql(w.ID, "INSERT INTO load VALUES (-1, 'after the move')"); err != nil {
		t.Fatal(err)
	}

	// A copy onto the declared volume is refused now.
	if res, err := s.m.Copy(ctx, copySpec(state.CopyFinal), logf, nil); err == nil || res.Refusal == "" {
		t.Fatalf("copied over the running database: %+v %v", res, err)
	}

	// Use the old copy again: untouched by everything above.
	s.run(t, stopped, s.gone(w.ID))
	s.run(t, source, s.ready(w.ID))
	if old, oldSum := s.count(t, w.ID), s.checksum(t, w.ID); old != got || oldSum != sum {
		t.Fatalf("the old copy has %d rows (%s), the moved one had %d (%s)", old, oldSum, got, sum)
	}

	// Deleting the location that isn't used, killed halfway, by name while
	// the volume id is still declared.
	used := s.free(t, sto)
	del := state.VolumeDeletion{ID: vol.ID, Name: target, Service: vol.Service, Environment: w.Environment, Storage: sto.ID, Copy: true, RequestedAt: time.Now().UTC()}
	c = s.c
	c.Delete = &del
	s.kill(t, c, s.helperRuns("empty"))
	s.restart(t)
	del2 := s.state(disks, []state.VolumeSpec{vol}, w)
	del2.DeleteVolumes = []state.VolumeDeletion{del}
	s.run(t, del2, func() bool { return len(s.rec.VolumeDeletions()) == 1 })
	if out := s.rec.VolumeDeletions()[0]; out.Outcome != state.VolumeDeleted && out.Outcome != state.VolumeAbsent {
		t.Fatalf("%+v", out)
	}
	if freed := s.free(t, sto) - used; freed < 300<<20 {
		t.Fatalf("only %d bytes freed", freed)
	}
	if n := s.count(t, w.ID); n != got {
		t.Fatalf("the running database has %d rows", n)
	}
}

// launchroomd killed while it formats and while it sets up a disk.
func TestStorageSetupKilled(t *testing.T) {
	d := newLoopDisk(t, 4<<30)
	s := setupStorage(t, d)
	spec := d.formatSpec()
	d.udev(t, spec.Storage.UUID)
	c := s.c
	c.Setup = spec
	killed := s.kill(t, c, s.helperRuns("format"))
	t.Logf("killed while formatting: %t", killed)
	time.Sleep(2 * time.Second) // the helper may still finish
	s.restart(t)
	res, err := s.m.Setup(t.Context(), spec)
	t.Logf("second try: %+v %v", res, err)
	if err != nil {
		if res == nil || (res.Refusal != state.SetupInterrupted && res.Refusal != state.SetupInUse) {
			t.Fatalf("%+v %v", res, err)
		}
		create := &state.StorageSetupSpec{Action: state.StorageCreate, Storage: spec.Storage}
		if res, err := s.m.Setup(t.Context(), create); err != nil {
			t.Fatalf("setting up the filesystem that was made: %+v %v", res, err)
		}
	}
	if st := s.m.Check(t.Context(), spec.Storage); st != state.StorageReady {
		t.Fatalf("state %s", st)
	}
}

// Backup and restore of a volume on a storage, with an old copy present.
func TestStorageVolumeBackup(t *testing.T) {
	d := newLoopDisk(t, 2500<<20)
	s := setupStorage(t, d)
	ctx := t.Context()
	sto := s.format(t, d)
	b := &backupEnv{env: s.env, envs: map[state.WorkloadID]map[string]secret.Secret{}}
	s3id := b.run(ctx, t, state.WorkloadID(randomID("wl")), s3Image, map[string]secret.Secret{"ROOT_ACCESS_KEY": s3Access, "ROOT_SECRET_KEY": s3Secret}, []string{"posix", "/tmp"})
	info, err := s.engine.InspectContainer(ctx, s3id)
	if err != nil {
		t.Fatal(err)
	}
	var ip string
	for _, a := range info.Networks {
		ip = a.String()
	}
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Storage: sto.ID, Service: state.ServiceID(randomID("svc"))}
	envID := state.EnvironmentID(randomID("env"))
	old := string(volumeName())
	if err := s.engine.CreateVolume(ctx, docker.VolumeCreate{Name: old, Labels: storage.Labels(s.serverID, "", vol.ID, vol.Service, envID)}); err != nil {
		t.Fatal(err)
	}
	s.use(t, s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}))
	if err := s.m.EnsureVolume(ctx, sto.ID, string(vol.Name), storage.Labels(s.serverID, sto.ID, vol.ID, vol.Service, envID)); err != nil {
		t.Fatal(err)
	}
	eng := backup.New(backup.Options{
		ResticBinary: backup.LookupBinary(""), DataDir: t.TempDir(), InsecureHosts: []string{ip}, Docker: s.engine, ServerID: string(s.serverID),
		Volumes: s.engine, VolumeIdleTimeout: 30 * time.Second, PollEvery: 500 * time.Millisecond,
		Declared: docker.DeclaredVolumes{NodeState: s.ns.Load, Ready: s.m.Ready}, Storages: s.m,
	})
	creds := backup.Credentials{AccessKeyID: s3Access, SecretAccessKey: s3Secret, ResticPassword: "repo-password-123"}
	dest := state.BackupDestination{Kind: state.DestinationS3, Endpoint: state.S3Endpoint("http://" + ip + ":7070"), Bucket: "launchroom-sto-itest"}
	logf := func(f string, a ...any) { t.Logf("backup: "+f, a...) }

	write := func(content string) {
		t.Helper()
		// Straight onto the disk, through the whole-storage folder Docker mounted.
		folder := filepath.Join("/var/lib/docker/volumes", names.StorageVolume(sto.ID), "_data")
		if err := os.MkdirAll(folder, 0o755); err != nil { //nolint:gosec // a volume folder
			t.Fatal(err)
		}
		err := unix.Mount("/dev/"+d.name, folder, "ext4", 0, "")
		for i := 0; i < 20 && errors.Is(err, unix.EBUSY); i++ { // launchroomd looks at the disk read-only
			time.Sleep(250 * time.Millisecond)
			err = unix.Mount("/dev/"+d.name, folder, "ext4", 0, "")
		}
		if err != nil {
			t.Fatal(err)
		}
		defer func() { _ = unix.Unmount(folder, 0) }()
		if err := os.WriteFile(filepath.Join(folder, names.StorageFolder, string(vol.Name), "notes.txt"), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
		unix.Sync()
	}
	read := func() string {
		t.Helper()
		folder := t.TempDir()
		if err := unix.Mount("/dev/"+d.name, folder, "ext4", unix.MS_RDONLY, ""); err != nil {
			t.Fatal(err)
		}
		defer func() { _ = unix.Unmount(folder, 0) }()
		b, _ := os.ReadFile(filepath.Join(folder, names.StorageFolder, string(vol.Name), "notes.txt"))
		return string(b)
	}
	write("kept on the storage")
	res, err := eng.Backup(ctx, &state.BackupSpec{Kind: state.BackupVolume, Target: state.BackupTarget{Volume: vol.ID, Consistency: state.ConsistencyLive}, Destination: dest,
		Tags: []state.BackupTag{"kind:volume", state.BackupTag("volume:" + string(vol.ID))}}, creds, logf)
	if err != nil {
		t.Fatal(err)
	}
	if res.LiveBytes == nil || *res.LiveBytes < 10 {
		t.Errorf("live bytes %v", res.LiveBytes)
	}
	write("overwritten")
	if _, err := eng.Restore(ctx, &state.RestoreSpec{Kind: state.BackupVolume, Snapshot: res.SnapshotID, Mode: state.RestoreInPlace, Target: state.BackupTarget{Volume: vol.ID}, Destination: dest}, creds, logf); err != nil {
		t.Fatal(err)
	}
	if got := read(); got != "kept on the storage" {
		t.Fatalf("restored %q", got)
	}
	if files := volumeFiles(ctx, t, s.env, old); len(files) != 0 {
		t.Fatalf("the old copy was written: %+v", files)
	}
}

// Disks that come formatted as xfs or btrfs: found with type and UUID, set
// up without formatting, and a database moved to them starts from there.
func TestStorageOnXFSAndBtrfs(t *testing.T) {
	for fs, mkfs := range map[state.FilesystemType]func(uuid, dev string) []string{
		"xfs":   func(uuid, dev string) []string { return []string{"mkfs.xfs", "-q", "-m", "uuid=" + uuid, dev} },
		"btrfs": func(uuid, dev string) []string { return []string{"mkfs.btrfs", "-q", "-U", uuid, dev} },
	} {
		t.Run(string(fs), func(t *testing.T) {
			d := newLoopDisk(t, 3<<30)
			argv := mkfs(string(newUUID()), "/dev/"+d.name)
			if _, err := exec.LookPath(argv[0]); err != nil {
				t.Skipf("the test server has no %s (dev/dind/Dockerfile)", argv[0])
			}
			d.uuid = state.FilesystemUUID(argv[len(argv)-2])
			if fs == "xfs" {
				d.uuid = state.FilesystemUUID(strings.TrimPrefix(argv[len(argv)-2], "uuid="))
			}
			if out, err := exec.CommandContext(t.Context(), argv[0], argv[1:]...).CombinedOutput(); err != nil { //nolint:forbidigo,gosec // test fixture: fixed argv, no shell
				t.Fatalf("%v: %s", err, out)
			}
			d.link(t)
			s := setupStorage(t, d)
			ctx := t.Context()
			eventuallyTrue(t, "the disk is found", func() bool {
				return slices.ContainsFunc(s.m.Report(ctx).Found, func(f state.FoundStorage) bool {
					return f.Device == d.dev && f.Filesystem == fs && f.UUID == d.uuid
				})
			})

			sto := state.StorageSpec{ID: state.StorageID(randomID("sto")), Installation: itestInstall, Kind: state.StorageDisk, Filesystem: fs, UUID: d.uuid}
			if res, err := s.m.Setup(ctx, &state.StorageSetupSpec{Action: state.StorageCreate, Storage: sto}); err != nil || res.Marker == nil {
				t.Fatalf("%+v %v", res, err)
			}
			disks := []state.StorageSpec{sto}
			s.use(t, s.state(disks, nil))
			if st := s.m.Check(ctx, sto); st != state.StorageReady {
				t.Fatalf("state %s", st)
			}
			if disk, skipped, err := s.m.Speed(ctx, sto.ID); err != nil {
				t.Errorf("speed: %+v %q %v", disk, skipped, err)
			}

			vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName()}
			w := s.postgres(t, vol.ID)
			vol.Service = w.Service
			s.run(t, s.state(disks, []state.VolumeSpec{vol}, w), s.ready(w.ID))
			if _, err := s.sql(w.ID, "CREATE TABLE load (id bigint, body text); INSERT INTO load SELECT g, repeat(md5(g::text), 4) FROM generate_series(1, 700000) g"); err != nil {
				t.Fatal(err)
			}
			want := s.checksum(t, w.ID)
			// To the disk, back to the server's own and to the disk again.
			var moved state.VolumeSpec
			for i, to := range []state.StorageID{sto.ID, "", sto.ID} {
				moved = vol
				moved.Name, moved.Storage = volumeName(), to
				for _, p := range []state.VolumeCopyPass{state.CopyLive, state.CopyFinal} {
					if p == state.CopyFinal {
						s.run(t, s.state(disks, []state.VolumeSpec{vol}), s.gone(w.ID))
					}
					res, err := s.m.Copy(ctx, &state.VolumeCopySpec{
						Volume: vol.ID, Service: vol.Service, Environment: w.Environment, Pass: p,
						Source: state.VolumeLocation{Name: vol.Name, Storage: vol.Storage}, Target: state.VolumeLocation{Name: moved.Name, Storage: to},
					}, t.Logf, nil)
					if err != nil || p == state.CopyFinal && !res.Verified {
						t.Fatalf("%s: %+v %v", p, res, err)
					}
				}
				vol = moved
				s.run(t, s.state(disks, []state.VolumeSpec{vol}, w), s.ready(w.ID))
				if got := s.checksum(t, w.ID); got != want {
					t.Fatalf("move %d: %q, want %q", i+1, got, want)
				}
			}

			// Deleting it frees the space.
			s.run(t, s.state(disks, nil), s.gone(w.ID))
			used := s.free(t, sto)
			del := s.state(disks, nil)
			del.DeleteVolumes = []state.VolumeDeletion{{ID: vol.ID, Name: moved.Name, Service: vol.Service, Environment: w.Environment, Storage: sto.ID, RequestedAt: time.Now().UTC()}}
			s.run(t, del, func() bool {
				r := s.rec.VolumeDeletions()
				return len(r) == 1 && r[0].Outcome == state.VolumeDeleted
			})
			eventuallyTrue(t, "the space is free again", func() bool { return s.free(t, sto)-used > 60<<20 })
		})
	}
}

// mkfs formats an attached disk without launchroom; ext4 goes through it.
func (s *storageEnv) mkfs(t *testing.T, d *loopDisk, fs state.FilesystemType) state.StorageSpec {
	t.Helper()
	if fs == "ext4" {
		return s.format(t, d)
	}
	argv := []string{"mkfs.btrfs", "-q", "-U", string(newUUID()), "/dev/" + d.name}
	d.uuid = state.FilesystemUUID(argv[3])
	if fs == "xfs" {
		argv = []string{"mkfs.xfs", "-q", "-m", "uuid=" + string(d.uuid), "/dev/" + d.name}
	}
	if out, err := exec.CommandContext(t.Context(), argv[0], argv[1:]...).CombinedOutput(); err != nil { //nolint:forbidigo,gosec // test fixture: fixed argv, no shell
		t.Fatalf("%v: %s", err, out)
	}
	d.link(t)
	sto := state.StorageSpec{ID: state.StorageID(randomID("sto")), Installation: itestInstall, Kind: state.StorageDisk, Filesystem: fs, UUID: d.uuid}
	if res, err := s.m.Setup(t.Context(), &state.StorageSetupSpec{Action: state.StorageCreate, Storage: sto}); err != nil || res.Marker == nil {
		t.Fatalf("%+v %v", res, err)
	}
	return sto
}

// fileSums reads every file below dir from its disk.
func fileSums(t *testing.T, dir string) map[string]string {
	t.Helper()
	out := map[string]string{}
	err := filepath.WalkDir(dir, func(p string, e fs.DirEntry, err error) error {
		if err != nil || !e.Type().IsRegular() {
			return err
		}
		f, err := os.Open(p) //nolint:gosec // the test's own files
		if err != nil {
			return err
		}
		defer func() { _ = f.Close() }()
		if err := errors.Join(unix.Fdatasync(int(f.Fd())), unix.Fadvise(int(f.Fd()), 0, 0, unix.FADV_DONTNEED)); err != nil {
			return err
		}
		h := sha256.New()
		if _, err := io.Copy(h, f); err != nil {
			return err
		}
		rel, _ := filepath.Rel(dir, p)
		out[rel] = hex.EncodeToString(h.Sum(nil))
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return out
}

// Data like a database's goes from Docker's own disk (btrfs in development)
// over every filesystem and back. Each copy is compared by what its disk
// holds. The end of the large file was lost on btrfs once.
func TestStorageCopyContent(t *testing.T) {
	filesystems := []state.FilesystemType{"ext4", "btrfs", "xfs"}
	var disks []*loopDisk
	for range filesystems {
		disks = append(disks, newLoopDisk(t, 1<<30))
	}
	s := setupStorage(t, disks...)
	ctx := t.Context()
	var storages []state.StorageSpec
	for i, f := range filesystems {
		storages = append(storages, s.mkfs(t, disks[i], f))
	}
	vol := state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Service: state.ServiceID(randomID("svc"))}
	env := state.EnvironmentID(randomID("env"))
	if err := s.engine.CreateVolume(ctx, docker.VolumeCreate{Name: string(vol.Name), Labels: storage.Labels(s.serverID, "", vol.ID, vol.Service, env)}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = s.engine.RemoveVolume(context.WithoutCancel(ctx), string(vol.Name)) })
	data := func(name state.HostName) string {
		return filepath.Join("/var/lib/docker/volumes", string(name), "_data")
	}

	dir := filepath.Join(data(vol.Name), "base/16384")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	big := make([]byte, 102400000)
	_, _ = rand.Read(big)
	for i := range 1280 {
		if err := os.WriteFile(filepath.Join(dir, strconv.Itoa(1000+i*20)), big[i:i+8192*(1+i%14)], 0o600); err != nil {
			t.Fatal(err)
		}
	}
	table := filepath.Join(dir, "16389")
	if err := errors.Join(os.WriteFile(table, big, 0o600), os.Truncate(table, 102760448)); err != nil {
		t.Fatal(err)
	}
	want := fileSums(t, data(vol.Name))

	for i := range len(storages) + 1 {
		target, fs := state.VolumeLocation{Name: volumeName()}, state.FilesystemType("own disk")
		if i < len(storages) {
			target.Storage, fs = storages[i].ID, storages[i].Filesystem
		}
		s.use(t, s.state(storages, []state.VolumeSpec{vol}))
		for _, pass := range []state.VolumeCopyPass{state.CopyLive, state.CopyFinal} {
			res, err := s.m.Copy(ctx, &state.VolumeCopySpec{
				Volume: vol.ID, Service: vol.Service, Environment: env, Pass: pass,
				Source: state.VolumeLocation{Name: vol.Name, Storage: vol.Storage}, Target: target,
			}, t.Logf, nil)
			if err != nil || res.Verified != (pass == state.CopyFinal) {
				t.Fatalf("to %s, %s: %+v %v", fs, pass, res, err)
			}
			t.Logf("to %s, %s: %d MB written in %d ms", fs, pass, res.CopiedBytes>>20, res.DurationMs)
		}
		at := data(target.Name)
		if target.Storage != "" {
			mnt := t.TempDir()
			if err := unix.Mount("/dev/"+disks[i].name, mnt, string(fs), 0, ""); err != nil {
				t.Fatal(err)
			}
			at = filepath.Join(mnt, "launchroom", string(target.Name))
		}
		got := fileSums(t, at)
		if target.Storage != "" {
			if err := unix.Unmount(filepath.Dir(filepath.Dir(at)), 0); err != nil {
				t.Fatal(err)
			}
		} else {
			t.Cleanup(func() { _ = s.engine.RemoveVolume(context.WithoutCancel(ctx), string(target.Name)) })
		}
		if len(got) != len(want) {
			t.Fatalf("%s has %d files, want %d", fs, len(got), len(want))
		}
		for f, sum := range want {
			if got[f] != sum {
				t.Errorf("%s: %s differs", fs, f)
			}
		}
		vol.Name, vol.Storage = target.Name, target.Storage
	}
}
