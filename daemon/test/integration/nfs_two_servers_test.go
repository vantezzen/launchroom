//go:build integration

package integration

import (
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const dindImage = "launchroom-dev-dind:dev"

// secondServer is another server: its own Docker in its own container and
// network, with launchroomd as a process there (runChild).
type secondServer struct {
	t      *testing.T
	outer  *client.Client
	id     string // its container
	dir    string // both sides see it
	engine *docker.Engine
	env    *storageEnv // for its specs and its containers
	runs   int
}

func newSecondServer(t *testing.T, a *storageEnv) *secondServer {
	t.Helper()
	ctx := t.Context()
	if _, err := a.api.ImageInspect(ctx, dindImage); err != nil {
		t.Skip("no fake server image in here (docker save launchroom-dev-dind:dev | docker load)")
	}
	mine, err := a.api.ImageInspect(ctx, names.StorageToolsImage+":dev")
	if err != nil {
		t.Fatal(err)
	}
	b := &secondServer{t: t, outer: a.api, dir: t.TempDir()}
	run := []string{"dockerd-entrypoint.sh", "dockerd", "--host=unix:///shared/docker.sock"}
	var hosts []string
	// Docker's classic image store has no digest for an image that was loaded.
	// The registry that gave this server's copy its digest gives it there too.
	digest := toolsDigest(mine)
	classic := digest != mine.ID
	if classic {
		run, hosts = append(run, "--insecure-registry=ghcr.io"), []string{"ghcr.io:host-gateway"}
	}
	b.id = devContainer(t, a.api, &container.Config{Image: dindImage, Entrypoint: run, Healthcheck: &container.HealthConfig{Test: []string{"NONE"}}},
		&container.HostConfig{Privileged: true, ExtraHosts: hosts, Mounts: []mount.Mount{
			{Type: mount.TypeBind, Source: b.dir, Target: "/shared"},
			{Type: mount.TypeBind, Source: "/opt/launchroom/bin", Target: "/opt/launchroom/bin", ReadOnly: true},
			{Type: mount.TypeVolume, Target: "/var/lib/docker"},
		}})
	host := "unix://" + filepath.Join(b.dir, "docker.sock")
	api, err := client.New(client.WithHost(host))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		b.stop()
		sweep(t, api) // unmounts the share before its Docker goes
		_ = api.Close()
		if _, err := a.api.ContainerRemove(context.Background(), b.id, client.ContainerRemoveOptions{Force: true, RemoveVolumes: true}); err != nil {
			t.Errorf("remove the second server: %v", err)
		}
	})
	eventuallyTrue(t, "the second server's Docker", func() bool { _, err := api.Ping(ctx, client.PingOptions{}); return err == nil })
	if classic {
		res, err := api.ImagePull(ctx, names.StorageToolsImage+"@"+digest, client.ImagePullOptions{})
		if err != nil {
			t.Fatal(err)
		}
		if err := res.Wait(ctx); err != nil {
			t.Fatal(err)
		}
	} else {
		img, err := a.api.ImageSave(ctx, []string{names.StorageToolsImage + ":dev"})
		if err != nil {
			t.Fatal(err)
		}
		res, err := api.ImageLoad(ctx, img)
		if err != nil {
			t.Fatal(err)
		}
		_, err = io.Copy(io.Discard, res) // it ends when the image is there
		_ = res.Close()
		_ = img.Close()
		if err != nil {
			t.Fatal(err)
		}
		tools, err := api.ImageInspect(ctx, names.StorageToolsImage+":dev")
		if err != nil {
			t.Fatal(err)
		}
		digest = tools.ID
	}
	e := &env{serverID: state.ServerID(randomID("srv")), api: api}
	if e.key, err = ecdh.X25519().GenerateKey(rand.Reader); err != nil {
		t.Fatal(err)
	}
	if e.engine, err = docker.NewEngine(docker.EngineOptions{Host: host, ServerID: string(e.serverID), UserAgent: "launchroom-itest"}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = e.engine.Close() })
	b.engine = e.engine
	b.env = &storageEnv{env: e, netID: state.NetworkID(randomID("net"))}
	b.env.c = child{
		Host: "unix:///shared/docker.sock", Server: string(e.serverID), Dir: "/shared/data", Digest: digest, Key: base64.StdEncoding.EncodeToString(e.key.Bytes()),
		Reconcile: true, Firewall: true, KeepGoing: true,
	}
	if err := os.MkdirAll(filepath.Join(b.dir, "data"), 0o750); err != nil {
		t.Fatal(err)
	}
	return b
}

// use (re)starts launchroomd there with ns.
func (b *secondServer) use(ns *state.NodeState) {
	b.t.Helper()
	b.stop()
	if err := ns.Validate(); err != nil {
		b.t.Fatal(err)
	}
	b.runs++
	c := b.env.c
	c.State = ns
	raw, err := json.Marshal(c)
	if err != nil {
		b.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(b.dir, "child.json"), raw, 0o600); err != nil {
		b.t.Fatal(err)
	}
	ex, err := b.outer.ExecCreate(context.Background(), b.id, client.ExecCreateOptions{
		Env: []string{childEnv + "=/shared/child.json"}, AttachStderr: true, AttachStdout: true, Cmd: []string{"/opt/launchroom/bin/integration.test"},
	})
	if err != nil {
		b.t.Fatal(err)
	}
	hr, err := b.outer.ExecAttach(context.Background(), ex.ID, client.ExecAttachOptions{})
	if err != nil {
		b.t.Fatal(err)
	}
	log, err := os.Create(filepath.Join(b.dir, "launchroomd.log")) //nolint:gosec // the test's own folder
	if err != nil {
		b.t.Fatal(err)
	}
	go func() { defer hr.Close(); defer func() { _ = log.Close() }(); _, _ = log.ReadFrom(hr.Reader) }()
}

// stop kills launchroomd there; its containers keep running.
func (b *secondServer) stop() {
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	ex, err := b.outer.ExecCreate(ctx, b.id, client.ExecCreateOptions{Cmd: []string{"killall", "-9", "integration.test"}})
	if err != nil {
		return
	}
	_, _ = b.outer.ExecStart(ctx, ex.ID, client.ExecStartOptions{})
	time.Sleep(time.Second)
}

func (b *secondServer) log() string {
	raw, _ := os.ReadFile(filepath.Join(b.dir, "launchroomd.log")) //nolint:gosec // the test's own folder
	return string(raw[max(0, len(raw)-4000):])
}

func isRunning(c *docker.Container) bool { return c != nil && c.Running() }

// Two servers with one share: starting at once, and a take-over while the
// old server still runs the database and hears nothing from the dashboard.
func TestNFSTwoServers(t *testing.T) {
	nfs := startNFS(t, 2049)
	a := nfsEnv(t, nfs)
	b := newSecondServer(t, a)
	ctx := t.Context()
	sto := nfs.spec()
	a.create(t, sto)
	stos := []state.StorageSpec{sto}
	claim := func(v state.VolumeSpec, mode state.ClaimMode, epoch int64, from state.ServerID, database bool) state.VolumeSpec {
		v.Claim = &state.VolumeClaim{Mode: mode, Epoch: epoch, TakeoverFrom: from, Database: database}
		return v
	}
	file := func(id state.ServerID) *state.StorageServerFile {
		raw := nfs.exec(nfs.id, "cat", "/export/launchroom/"+names.StorageServerFile(id))
		return storagevol.ReadServerFile(names.StorageServerFile(id), []byte(raw)).File
	}
	// loop runs launchroomd's passes here until stopped.
	loop := func(ns *state.NodeState) func() {
		t.Helper()
		a.use(t, ns)
		done, ended := make(chan struct{}), make(chan struct{})
		go func() {
			defer close(ended)
			for {
				select {
				case <-done:
					return
				default:
				}
				_ = a.rec.Reconcile(context.Background(), ns)
				time.Sleep(50 * time.Millisecond)
			}
		}()
		return func() { close(done); <-ended }
	}
	// Pull there first, so that both start at the same moment later.
	for _, ref := range []string{busyboxImage, postgresImage} {
		if err := b.engine.PullImage(ctx, ref); err != nil {
			t.Fatal(err)
		}
		if err := a.engine.PullImage(ctx, ref); err != nil {
			t.Fatal(err)
		}
	}

	t.Run("both add ten services at once", func(t *testing.T) {
		var vols [2][]state.VolumeSpec
		var wls [2][]state.WorkloadSpec
		for i, e := range []*storageEnv{a, b.env} {
			for range 10 {
				v := newVolume(sto.ID)
				w := e.worker(t, &v)
				vols[i], wls[i] = append(vols[i], claim(v, state.ClaimExclusive, 1, "", false)), append(wls[i], w)
			}
		}
		b.use(b.env.state(stos, vols[1], wls[1]...))
		stop := loop(a.state(stos, vols[0], wls[0]...))
		defer stop()
		deadline := time.Now().Add(3 * time.Minute)
		count := func(e *storageEnv, wls []state.WorkloadSpec) int {
			n := 0
			for _, w := range wls {
				if isRunning(e.container(t, w.ID)) {
					n++
				}
			}
			return n
		}
		for count(a, wls[0]) != 10 || count(b.env, wls[1]) != 10 {
			if time.Now().After(deadline) {
				t.Fatalf("%d here, %d there\n%s", count(a, wls[0]), count(b.env, wls[1]), b.log())
			}
			time.Sleep(time.Second)
		}
		for i, e := range []*storageEnv{a, b.env} {
			f := file(e.serverID)
			if f == nil || len(f.Volumes) != 10 || len(f.Claims) != 10 {
				t.Fatalf("server %d's file lost entries: %+v", i+1, f)
			}
		}
	})

	t.Run("both start one database at once", func(t *testing.T) {
		v := newVolume(sto.ID)
		wa, wb := a.postgres(t, v.ID), b.env.postgres(t, v.ID)
		wb.Service, v.Service = wa.Service, wa.Service
		v = claim(v, state.ClaimExclusive, 1, "", true)
		b.use(b.env.state(stos, []state.VolumeSpec{v}, wb))
		stop := loop(a.state(stos, []state.VolumeSpec{v}, wa))
		defer stop()
		here, there := 0, 0
		for end := time.Now().Add(time.Minute); time.Now().Before(end); time.Sleep(100 * time.Millisecond) {
			ra, rb := isRunning(a.container(t, wa.ID)), isRunning(b.env.container(t, wb.ID))
			if ra && rb {
				t.Fatal("both servers run the database")
			}
			if ra {
				here++
			}
			if rb {
				there++
			}
		}
		t.Logf("seen running %d times here, %d times there", here, there)
	})

	t.Run("take-over without the dashboard", func(t *testing.T) {
		v, other := newVolume(sto.ID), newVolume(sto.ID)
		wb, bystander := b.env.postgres(t, v.ID), b.env.worker(t, &other)
		v.Service = wb.Service
		// No database, although another server claims it just the same.
		other = claim(other, state.ClaimExclusive, 1, "", false)
		b.use(b.env.state(stos, []state.VolumeSpec{claim(v, state.ClaimExclusive, 1, "", true), other}, wb, bystander))
		for start := time.Now(); !b.env.ready(wb.ID)() || !isRunning(b.env.container(t, bystander.ID)); time.Sleep(time.Second) {
			if time.Since(start) > 3*time.Minute {
				t.Fatalf("the database doesn't start there\n%s", b.log())
			}
		}
		if _, err := b.env.sql(wb.ID, "CREATE TABLE load AS SELECT g::bigint AS id, md5(g::text) AS body FROM generate_series(1, 50000) g"); err != nil {
			t.Fatal(err)
		}
		// Not told: its launchroomd goes on with the old state.
		wa, wo := a.postgres(t, v.ID), a.worker(t, &other)
		wa.Service, wo.Service = wb.Service, bystander.Service
		other.Service = bystander.Service
		stop := loop(a.state(stos, []state.VolumeSpec{
			claim(v, state.ClaimExclusive, 2, b.env.serverID, true), claim(other, state.ClaimExclusive, 2, b.env.serverID, false),
		}, wa, wo))
		start := time.Now()
		var killed, started time.Duration
		for started == 0 {
			ra, rb := isRunning(a.container(t, wa.ID)), isRunning(b.env.container(t, wb.ID))
			if ra && rb {
				t.Fatalf("both servers run the database after %s", time.Since(start))
			}
			if !rb && killed == 0 {
				killed = time.Since(start)
			}
			if ra {
				started = time.Since(start)
			}
			if time.Since(start) > 5*time.Minute {
				t.Fatalf("killed after %s, started after %s\n%s", killed, started, b.log())
			}
			time.Sleep(200 * time.Millisecond)
		}
		t.Logf("killed there after %s, started here after %s", killed.Round(time.Second), started.Round(time.Second))
		for start := time.Now(); !a.ready(wa.ID)(); time.Sleep(time.Second) {
			if time.Since(start) > 2*time.Minute {
				t.Fatal("the database doesn't start here")
			}
		}
		if n := a.count(t, wa.ID); n != 50000 {
			t.Fatalf("%d rows", n)
		}
		if !isRunning(b.env.container(t, bystander.ID)) {
			t.Fatal("a service that isn't a database was stopped there")
		}
		raw, err := os.ReadFile(filepath.Join(b.dir, "data", "takeovers.json")) //nolint:gosec // the test's own folder
		if err != nil || !strings.Contains(string(raw), string(state.TakeoverByStorage)) || !strings.Contains(string(raw), `"output"`) {
			t.Errorf("the event there: %s %v", raw, err)
		}
		if f := file(b.env.serverID); f == nil || slices.ContainsFunc(f.Claims, func(c state.StorageFileClaim) bool { return c.Volume == v.ID }) {
			t.Errorf("its claim is still there: %+v", f)
		}

		// Restarted, still with the old state: nothing starts again.
		b.use(b.env.state(stos, []state.VolumeSpec{claim(v, state.ClaimExclusive, 1, "", true), other}, wb, bystander))
		for end := time.Now().Add(20 * time.Second); time.Now().Before(end); time.Sleep(200 * time.Millisecond) {
			if isRunning(b.env.container(t, wb.ID)) {
				t.Fatal("the database started again there")
			}
		}
		if !a.ready(wa.ID)() {
			t.Fatal("the database here went away")
		}
		stop()
	})
}
