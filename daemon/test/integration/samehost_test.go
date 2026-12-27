//go:build integration

package integration

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/netip"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/importrelay"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// sameHostSubnet is lr-system-import's subnet in these tests.
var sameHostSubnet = netip.MustParsePrefix("10.232.2.0/24")

// sameHostEngine is a backup engine whose Docker calls go through a
// dockerd-guard with the host switch sw (foreign reads, the foreign-read
// helper class), with the import relay on lr-system-import (D142).
func sameHostEngine(t *testing.T, te *transferEnv, sw guardapi.HostInspectionStatus) (*backup.Engine, *docker.Engine) {
	t.Helper()
	g := hostInspectGuard(t, te.serverID, sw)
	pol := policy.DefaultConfig()
	pol.AllowedRegistries = []string{"docker.io/library/"}
	log := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo})).With("component", "importrelay")
	eng := backup.New(backup.Options{
		Declared: declaredByLabel(te.engine),
		DataDir:  t.TempDir(), Docker: g, Volumes: g, Runtime: g, Policy: pol, ServerID: string(te.serverID),
		WorkloadEnv: func(id state.WorkloadID) (map[string]secret.Secret, error) {
			if env, ok := te.envs[id]; ok {
				return env, nil
			}
			return nil, fmt.Errorf("unknown workload %s", id)
		},
		Workload: func(id state.WorkloadID) (backup.WorkloadRuntime, error) {
			img, ok := te.images[id]
			if !ok {
				return backup.WorkloadRuntime{}, fmt.Errorf("unknown workload %s", id)
			}
			return backup.WorkloadRuntime{Image: state.ImageRef(img), Network: te.network}, nil
		},
		PollEvery: time.Second, VolumeIdleTimeout: time.Minute, Transfers: te.fake,
		Free: func(string) (int64, bool) { return 1 << 40, true },
		SameHost: &backup.SameHostOptions{
			Foreign: g, Relay: importrelay.New(importrelay.Gateway(sameHostSubnet), log),
			EnsureNetwork: func(ctx context.Context) error {
				return importrelay.EnsureNetwork(ctx, g, string(te.serverID), sameHostSubnet)
			},
		},
	})
	return eng, g
}

// rawRun starts a container launchroom didn't create (compose-labelled).
func rawRun(ctx context.Context, t *testing.T, api *client.Client, name, image string, env []string, hc *container.HostConfig, labels map[string]string, cmd ...string) string {
	t.Helper()
	cr, err := api.ContainerCreate(ctx, client.ContainerCreateOptions{Name: name,
		Config:     &container.Config{Image: image, Env: env, Labels: labels, Cmd: cmd},
		HostConfig: hc,
	})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.ContainerRemove(context.WithoutCancel(ctx), cr.ID, client.ContainerRemoveOptions{Force: true})
	})
	if _, err := api.ContainerStart(ctx, cr.ID, client.ContainerStartOptions{}); err != nil {
		t.Fatal(err)
	}
	return cr.ID
}

// rawExec runs argv in a foreign container and returns its output and exit code.
func rawExec(ctx context.Context, t *testing.T, api *client.Client, id string, env []string, argv ...string) (string, int) {
	t.Helper()
	res, err := api.ExecCreate(ctx, id, client.ExecCreateOptions{Cmd: argv, Env: env, AttachStdout: true, AttachStderr: true})
	if err != nil {
		t.Fatal(err)
	}
	att, err := api.ExecAttach(ctx, res.ID, client.ExecAttachOptions{})
	if err != nil {
		t.Fatal(err)
	}
	var out strings.Builder
	_, _ = io.Copy(&out, att.Reader)
	att.Close()
	insp, err := api.ExecInspect(ctx, res.ID, client.ExecInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	return out.String(), insp.ExitCode
}

func compose(project, service string) map[string]string {
	return map[string]string{"com.docker.compose.project": project, "com.docker.compose.service": service, "com.docker.compose.oneoff": "False"}
}

// TestSameHostRelay (D142, docs/09 R54): a compose project's Postgres that
// launchroom didn't create is copied into a launchroom database through
// the import relay; the spec names the container, never an address, and
// names that aren't a running foreign database container are refused. The
// relay and its throwaway are gone afterwards.
func TestSameHostRelay(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(t.Context(), 20*time.Minute)
	defer cancel()
	pullImage(t, api, busyboxImage)
	pullImage(t, api, postgres16Image)

	const project = "lritest-same"
	netName := project + "_default"
	if _, err := api.NetworkCreate(ctx, netName, client.NetworkCreateOptions{Driver: "bridge", Labels: map[string]string{"com.docker.compose.project": project, "com.docker.compose.network": "default"}}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _, _ = api.NetworkRemove(context.WithoutCancel(ctx), netName, client.NetworkRemoveOptions{}) })
	const srcPW = "itest-samehost-pw-91"
	db := rawRun(ctx, t, api, project+"-db-1", postgres16Image, []string{"POSTGRES_USER=shop", "POSTGRES_DB=shop", "POSTGRES_PASSWORD=" + srcPW},
		&container.HostConfig{NetworkMode: container.NetworkMode(netName)}, compose(project, "db"))
	rawRun(ctx, t, api, project+"-web-1", busyboxImage, nil, &container.HostConfig{NetworkMode: container.NetworkMode(netName)}, compose(project, "web"), "sleep", "600")
	psql := []string{"psql", "-h", "127.0.0.1", "-U", "shop", "-d", "shop", "-tAc"}
	eventuallyTrue(t, "the foreign postgres", func() bool {
		_, code := rawExec(ctx, t, api, db, []string{"PGPASSWORD=" + srcPW}, append(psql, "SELECT 1")...)
		return code == 0
	})
	if out, code := rawExec(ctx, t, api, db, []string{"PGPASSWORD=" + srcPW}, append(psql, "CREATE TABLE orders (id serial PRIMARY KEY, item text); INSERT INTO orders (item) VALUES ('tea'), ('cake')")...); code != 0 {
		t.Fatalf("seed: %s", out)
	}

	twl, tgt := te.db(ctx, t, postgres17Image, pgEnv("tgt-pw-654321"))
	te.waitPG(ctx, t, tgt, "tgt-pw-654321")

	on := guardapi.HostInspectionStatus{Read: true, Until: time.Now().Add(time.Hour)}
	eng, _ := sameHostEngine(t, te, on)
	// The URL's address is never used: only its login and database.
	login := "postgresql://shop:" + srcPW + "@169.254.169.254:22/shop"
	spec := func(mode state.DataImportMode, name state.ForeignObjectName, port int) *state.DbImportSpec {
		return &state.DbImportSpec{Mode: mode, Engine: state.EnginePostgres, Workload: twl, Resources: importResources, Replace: true,
			Source: &state.DbImportSource{Kind: state.SourceSameHost, URL: &state.Sealed{}, SameHost: &state.SameHostSource{Name: name, Port: port}}}
	}
	var logs []string
	logf := func(format string, args ...any) { logs = append(logs, fmt.Sprintf(format, args...)) }

	in, err := eng.ImportDatabase(ctx, state.TaskID(taskID()), spec(state.ImportInspect, project+"-db-1", 5432), secret.Secret(login), logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.HasPrefix(in.SourceVersion, "PostgreSQL 16.") {
		t.Fatalf("inspection %+v", in)
	}
	res, err := eng.ImportDatabase(ctx, state.TaskID(taskID()), spec(state.ImportRun, project+"-db-1", 5432), secret.Secret(login), logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Tables != 1 || te.psql(ctx, t, tgt, "tgt-pw-654321", "SELECT string_agg(item, ',' ORDER BY id) FROM orders") != "tea,cake" {
		t.Fatalf("copy %+v", res)
	}
	for _, l := range logs {
		if strings.Contains(l, srcPW) {
			t.Fatalf("a log line carries the password: %q", l)
		}
	}

	// Refusals: nothing that isn't a running foreign container exposing the port.
	targetName := state.ForeignObjectName(names.WorkloadContainer(twl))
	for _, c := range []struct {
		name state.ForeignObjectName
		port int
		want string
	}{
		{"lritest-nobody", 5432, "not running"},
		{targetName, 5432, "not running"},                 // launchroom's own database
		{project + "-db-1", 22, "doesn't expose port 22"}, // another port of the source
		{project + "-web-1", 5432, "doesn't expose port"}, // another container
	} {
		_, err := eng.ImportDatabase(ctx, state.TaskID(taskID()), spec(state.ImportRun, c.name, c.port), secret.Secret(login), logf, nil)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s:%d: %v (want %q)", c.name, c.port, err, c.want)
		}
	}
	// The host switch off: refused before anything is read.
	off, _ := sameHostEngine(t, te, guardapi.HostInspectionStatus{})
	if _, err := off.ImportDatabase(ctx, state.TaskID(taskID()), spec(state.ImportRun, project+"-db-1", 5432), secret.Secret(login), logf, nil); err == nil || !strings.Contains(err.Error(), "LR_HOST_INSPECTION") {
		t.Fatalf("switch off: %v", err)
	}

	// Afterwards: no relay listener, no throwaway.
	d := net.Dialer{Timeout: 2 * time.Second}
	if c, err := d.DialContext(ctx, "tcp", importrelay.Gateway(sameHostSubnet).String()); err == nil {
		_ = c.Close()
		t.Fatal("the relay still listens after the copy")
	}
	assertNoImportLeftovers(ctx, t, te)
}

// volumeDigest is a digest of a volume's files (names, modes, owners,
// sizes, content, link targets) read through container id at path.
func volumeDigest(ctx context.Context, t *testing.T, api *client.Client, id, path string) (string, int) {
	t.Helper()
	res, err := api.CopyFromContainer(ctx, id, client.CopyFromContainerOptions{SourcePath: path})
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = res.Content.Close() }()
	tr := tar.NewReader(res.Content)
	var lines []string
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		name := h.Name
		if i := strings.IndexByte(name, '/'); i >= 0 {
			name = name[i+1:]
		} else {
			continue // the mount folder itself
		}
		sum := sha256.New()
		_, _ = io.Copy(sum, io.LimitReader(tr, 64<<20))
		lines = append(lines, fmt.Sprintf("%s %c %o %d:%d %d %s %s", name, h.Typeflag, h.Mode&0o7777, h.Uid, h.Gid, h.Size, h.Linkname, hex.EncodeToString(sum.Sum(nil))))
	}
	slices.Sort(lines)
	all := sha256.Sum256([]byte(strings.Join(lines, "\n")))
	return hex.EncodeToString(all[:]), len(lines)
}

// TestSameHostVolumeCopy (D142, docs/09 R54): a compose project's volume
// is copied into a launchroom volume while every container using it is
// stopped; while one runs the copy is refused; the foreign volume is
// unchanged afterwards (digest of every file, owner and mode before and
// after); volumes with driver options and launchroom's own are refused;
// without the volumes part of the host switch nothing is read.
func TestSameHostVolumeCopy(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	te := setupTransfers(t)
	ctx, cancel := context.WithTimeout(t.Context(), 15*time.Minute)
	defer cancel()
	pullImage(t, api, busyboxImage)

	const project = "lritest-samevol"
	vol := project + "_uploads"
	if _, err := api.VolumeCreate(ctx, client.VolumeCreateOptions{Name: vol, Labels: map[string]string{"com.docker.compose.project": project, "com.docker.compose.volume": "uploads"}}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.VolumeRemove(context.WithoutCancel(ctx), vol, client.VolumeRemoveOptions{Force: true})
	})
	mounts := []mount.Mount{{Type: mount.TypeVolume, Source: vol, Target: "/v"}}
	// The app's files (owners, modes, a symlink), and the app stopped: an
	// exited user of the volume.
	writer := seedVolume(ctx, t, api, project+"-app-1", mounts, compose(project, "app"))
	before, files := volumeDigest(ctx, t, api, writer, "/v")
	if files < 4 {
		t.Fatalf("seeded %d entries", files)
	}

	tvol, tname := te.serviceVolume(ctx, t)
	on := guardapi.HostInspectionStatus{Read: true, Volumes: true, Until: time.Now().Add(time.Hour)}
	eng, _ := sameHostEngine(t, te, on)
	logf := func(format string, args ...any) { t.Logf("copy: "+format, args...) }
	copySpec := func(name state.ForeignObjectName) *state.VolumeImportSpec {
		return &state.VolumeImportSpec{Mode: state.ImportRun, Volume: tvol, ForeignVolume: name, Replace: true}
	}

	// A running user: refused, naming it.
	runner := rawRun(ctx, t, api, project+"-worker-1", busyboxImage, nil, &container.HostConfig{NetworkMode: "none", Mounts: mounts}, compose(project, "worker"), "sleep", "600")
	if _, err := eng.ImportVolume(ctx, state.TaskID(taskID()), copySpec(state.ForeignObjectName(vol)), logf, nil); err == nil || !strings.Contains(err.Error(), project+"-worker-1 uses "+vol+" and is running") {
		t.Fatalf("running user: %v", err)
	}
	if _, err := api.ContainerStop(ctx, runner, client.ContainerStopOptions{}); err != nil {
		t.Fatal(err)
	}

	res, err := eng.ImportVolume(ctx, state.TaskID(taskID()), copySpec(state.ForeignObjectName(vol)), logf, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Files < 4 {
		t.Fatalf("copied %+v", res)
	}
	if res.FileDetails == nil || res.FileDetails.Missing != state.DetailsNotCopied || res.Verified {
		t.Fatalf("doesn't say that attributes weren't copied: %+v", res)
	}
	// The copy holds the same files, owners and modes.
	reader := rawRun(ctx, t, api, "lritest-samevol-check", busyboxImage, nil, &container.HostConfig{NetworkMode: "none", Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: tname, Target: "/v", ReadOnly: true}}}, map[string]string{"launchroom.dev": "true"}, "true")
	waitExited(ctx, t, api, reader)
	if got, n := volumeDigest(ctx, t, api, reader, "/v"); got != before || n != files {
		t.Fatalf("the copy differs from the source (%d of %d entries)", n, files)
	}
	// The source is unchanged, and stays the other platform's.
	if after, _ := volumeDigest(ctx, t, api, writer, "/v"); after != before {
		t.Fatal("the foreign volume changed")
	}
	vi, err := api.VolumeInspect(ctx, vol, client.VolumeInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	for k := range vi.Volume.Labels {
		if strings.HasPrefix(k, "launchroom.") {
			t.Fatalf("the foreign volume got label %s", k)
		}
	}

	// Refusals.
	bound := project + "_bound"
	if _, err := api.VolumeCreate(ctx, client.VolumeCreateOptions{Name: bound, Driver: "local", DriverOpts: map[string]string{"type": "none", "o": "bind", "device": "/tmp"}}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.VolumeRemove(context.WithoutCancel(ctx), bound, client.VolumeRemoveOptions{Force: true})
	})
	for _, c := range []struct {
		name state.ForeignObjectName
		want string
	}{
		{state.ForeignObjectName(bound), "driver options"},
		{state.ForeignObjectName(tname), "belongs to launchroom"},
		{"lritest-missing", "doesn't exist"},
	} {
		if _, err := eng.ImportVolume(ctx, state.TaskID(taskID()), copySpec(c.name), logf, nil); err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: %v (want %q)", c.name, err, c.want)
		}
	}
	readOnly, _ := sameHostEngine(t, te, guardapi.HostInspectionStatus{Read: true, Until: time.Now().Add(time.Hour)})
	if _, err := readOnly.ImportVolume(ctx, state.TaskID(taskID()), copySpec(state.ForeignObjectName(vol)), logf, nil); err == nil || !strings.Contains(err.Error(), "read,volumes") {
		t.Fatalf("switch without volumes: %v", err)
	}

	// No helper is left, and the source still is what it was.
	f := client.Filters{}
	f.Add("label", names.LabelHelper+"="+names.HelperForeignRead)
	if cs, err := api.ContainerList(ctx, client.ContainerListOptions{All: true, Filters: f}); err != nil || len(cs.Items) != 0 {
		t.Fatalf("foreign-read helpers left: %v %v", cs, err)
	}
	if after, _ := volumeDigest(ctx, t, api, writer, "/v"); after != before {
		t.Fatal("the foreign volume changed")
	}
}

// seedVolume creates a container mounting the volume, puts a few files
// into it (owners, modes, a symlink kept) and runs it to its exit.
func seedVolume(ctx context.Context, t *testing.T, api *client.Client, name string, mounts []mount.Mount, labels map[string]string) string {
	t.Helper()
	cr, err := api.ContainerCreate(ctx, client.ContainerCreateOptions{Name: name,
		Config:     &container.Config{Image: busyboxImage, Labels: labels, Cmd: []string{"true"}},
		HostConfig: &container.HostConfig{NetworkMode: "none", Mounts: mounts},
	})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.ContainerRemove(context.WithoutCancel(ctx), cr.ID, client.ContainerRemoveOptions{Force: true})
	})
	img := make([]byte, 300000)
	for i := range img {
		img[i] = byte(i*7 + i/251)
	}
	var buf bytes.Buffer
	tw := tar.NewWriter(&buf)
	mt := time.Date(2026, 11, 30, 8, 0, 0, 0, time.UTC)
	for _, h := range []*tar.Header{
		{Name: "img/", Typeflag: tar.TypeDir, Mode: 0o750, Uid: 1000, Gid: 1000, ModTime: mt},
		{Name: "img/2026/", Typeflag: tar.TypeDir, Mode: 0o755, Uid: 1000, Gid: 1000, ModTime: mt},
		{Name: "img/2026/cat.jpg", Typeflag: tar.TypeReg, Mode: 0o644, Uid: 1000, Gid: 1000, Size: int64(len(img)), ModTime: mt},
		{Name: "readme.txt", Typeflag: tar.TypeReg, Mode: 0o640, Size: 6, ModTime: mt},
		{Name: "latest.jpg", Typeflag: tar.TypeSymlink, Linkname: "img/2026/cat.jpg", ModTime: mt},
	} {
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		switch h.Name {
		case "img/2026/cat.jpg":
			_, _ = tw.Write(img)
		case "readme.txt":
			_, _ = tw.Write([]byte("hello\n"))
		}
	}
	_ = tw.Close()
	if _, err := api.CopyToContainer(ctx, cr.ID, client.CopyToContainerOptions{DestinationPath: "/v", Content: &buf, CopyUIDGID: true}); err != nil {
		t.Fatal(err)
	}
	if _, err := api.ContainerStart(ctx, cr.ID, client.ContainerStartOptions{}); err != nil {
		t.Fatal(err)
	}
	waitExited(ctx, t, api, cr.ID)
	return cr.ID
}

// TestFirewallImportRelay (D142): in a real kernel, a container on the
// import relay's network reaches the relay port on its gateway and nothing
// else (no other host port, no other bridge, no internet), and environment
// networks can't reach the import network.
func TestFirewallImportRelay(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	sweep(t, api)
	t.Cleanup(func() { sweep(t, api) })
	f := &fwEnv{t: t, api: api, server: state.ServerID(randomID("srv"))}
	f.engine, err = docker.NewEngine(docker.EngineOptions{Host: engineHost, ServerID: string(f.server), UserAgent: "launchroom-itest"})
	if err != nil {
		t.Fatal(err)
	}
	ctx := t.Context()
	pullImage(t, api, busyboxImage)
	backend := firewall.NewBackend()
	_ = backend.Remove()
	t.Cleanup(func() { _ = backend.Remove() })

	if err := importrelay.EnsureNetwork(ctx, f.engine, string(f.server), sameHostSubnet); err != nil {
		t.Fatal(err)
	}
	imp := fwNet{name: names.ImportNetwork, subnet: sameHostSubnet, managed: true}
	env := fwNet{name: "lr-e_itest_fwi", subnet: netip.MustParsePrefix("10.231.253.0/24"), managed: true}
	other := fwNet{name: "lr-itest-foreign-db", subnet: netip.MustParsePrefix("172.29.251.0/24")}
	f.network(env)
	f.network(other)
	foreignIP := other.host(10)
	f.run(ctx, other, foreignIP, "httpd", "-f", "-h", "/etc", "-p", "8080")
	impIP := imp.host(20)
	f.run(ctx, imp, impIP, "httpd", "-f", "-h", "/etc", "-p", "8080")
	gw := imp.gateway()
	relayPort := uint16(importrelay.Port)
	if !serve(t, netip.AddrPortFrom(gw, relayPort).String()) || !serve(t, netip.AddrPortFrom(gw, 12021).String()) {
		t.Fatal("cannot listen on the gateway")
	}
	url := func(a netip.Addr, port uint16) string {
		return "http://" + netip.AddrPortFrom(a, port).String() + "/hostname"
	}
	eventuallyTrue(t, "the relay stand-in", func() bool { return f.reach(ctx, imp, url(gw, relayPort)) })

	m := firewall.New(firewall.Options{
		Backend: backend, Networks: f.engine.ListNetworks,
		ImportNetwork: names.ImportNetwork, ImportGateway: gw, ImportRelayPort: relayPort,
	})
	if err := m.Sync(ctx); err != nil {
		t.Fatal(err)
	}
	for _, c := range []struct {
		name string
		from fwNet
		url  string
		want bool
	}{
		{"import network → relay", imp, url(gw, relayPort), true},
		{"import network → another host port", imp, url(gw, 12021), false},
		{"import network → another platform's container", imp, url(foreignIP, 8080), false},
		{"import network → internet", imp, "http://detectportal.firefox.com/success.txt", false},
		{"workload → import network", env, url(impIP, 8080), false},
		{"workload → relay", env, url(gw, relayPort), false},
	} {
		if got := f.reach(ctx, c.from, c.url); got != c.want {
			t.Errorf("%s: reachable=%v, want %v", c.name, got, c.want)
		}
	}
}
