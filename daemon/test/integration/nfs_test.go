//go:build integration

package integration

import (
	"context"
	"io"
	"net/netip"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/moby/moby/api/pkg/stdcopy"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestNFSSetup(t *testing.T) {
	good := startNFS(t, 2049)
	other := startNFS(t, 12049)
	readOnly := startNFS(t, 2049, "NFS_OPTIONS=ro,no_root_squash")
	squash := startNFS(t, 2049, "NFS_OPTIONS=rw,root_squash")
	old := startNFS(t, 2049, "NFS_VERSIONS=3")
	squash.exec(squash.id, "chmod", "0777", "/export") // else it isn't even writable
	s := nfsEnv(t, good, other, readOnly, squash, old)
	if !serve(t, good.addr(1)+":2050") {
		t.Fatal("can't listen")
	}
	with := func(f func(*state.StorageSpec)) func() state.StorageSpec {
		return func() state.StorageSpec { x := good.spec(); f(&x); return x }
	}
	for name, c := range map[string]struct {
		spec func() state.StorageSpec
		want state.StorageSetupRefusal
	}{
		"4.2": {good.spec, ""},
		"4.1 on another port, over IPv6": {func() state.StorageSpec {
			x := other.spec()
			x.Host, x.NFSVersion = state.NFSHost(other.addr6(2)), state.NFS41
			return x
		}, ""},
		"read-only":      {readOnly.spec, state.SetupNotWritable},
		"root_squash":    {squash.spec, state.SetupOwner},
		"NFS 3 only":     {old.spec, state.SetupVersion},
		"nobody there":   {with(func(x *state.StorageSpec) { x.Host = "10.99.250.9" }), state.SetupUnreachable},
		"closed port":    {with(func(x *state.StorageSpec) { x.Port = 2051 }), state.SetupUnreachable},
		"this server":    {with(func(x *state.StorageSpec) { x.Host, x.Port = state.NFSHost(good.addr(1)), 2050 }), state.SetupAddress},
		"no such folder": {with(func(x *state.StorageSpec) { x.ExportPath = "/nothing" }), state.SetupDenied},
	} {
		t.Run(name, func(t *testing.T) {
			start := time.Now()
			res, err := s.m.Setup(t.Context(), &state.StorageSetupSpec{Action: state.StorageCreate, Storage: c.spec()})
			if (err != nil) != (c.want != "") || res == nil || res.Refusal != c.want || (res.Marker != nil) != (c.want == "") {
				t.Fatalf("%+v %v", res, err)
			}
			t.Logf("%s, address %s, checks %+v", time.Since(start).Round(100*time.Millisecond), res.Address, res.Checks)
			if d := time.Since(start); d > time.Minute {
				t.Errorf("took %s", d)
			}
		})
	}
}

// The share goes silent under Postgres, then its server crashes. Other
// services keep deploying, nothing is stopped or restarted, and every
// confirmed row is there afterwards.
func TestNFSSilentShare(t *testing.T) {
	nfs := startNFS(t, 2049)
	s := nfsEnv(t, nfs)
	ctx := t.Context()
	sto := nfs.spec()
	s.create(t, sto)
	vol, vol1, vol2 := newVolume(sto.ID), newVolume(sto.ID), newVolume(sto.ID)
	db := s.postgres(t, vol.ID)
	vol.Service = db.Service
	w1, w2 := s.worker(t, &vol1), s.worker(t, &vol2)
	all := []state.VolumeSpec{vol, vol1, vol2}
	ns := s.state([]state.StorageSpec{sto}, all, db, w1, w2)
	s.run(t, ns, func() bool { return s.ready(db.ID)() && s.running(t, w1.ID)() && s.running(t, w2.ID)() })
	if _, err := s.sql(db.ID, "CREATE TABLE load (id bigint, body text)"); err != nil {
		t.Fatal(err)
	}
	version, err := s.api.ServerVersion(ctx, client.ServerVersionOptions{})
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("Docker %s", version.Version)
	before := s.container(t, db.ID).ID
	idle := s.container(t, w2.ID).ID
	if _, err := s.api.ContainerStop(ctx, idle, client.ContainerStopOptions{}); err != nil {
		t.Fatal(err)
	}
	l := s.load(db.ID)
	time.Sleep(3 * time.Second)

	nfs.silent()
	silentSince := time.Now()
	started := make(chan struct{})
	go func() { // a start Docker is stuck on
		defer close(started)
		c, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
		defer cancel()
		_, err := s.api.ContainerStart(c, idle, client.ContainerStartOptions{})
		t.Logf("the start on the silent share: %v after %s", err, time.Since(silentSince).Round(time.Second))
	}()
	time.Sleep(5 * time.Second)

	// w1 is removed while it waits for the share, and a service on this
	// server's own disk is new.
	local := newVolume("")
	fresh := s.worker(t, &local)
	ns = s.state([]state.StorageSpec{sto}, append(all, local), db, w2, fresh)
	s.use(t, ns)
	deadline := time.Now().Add(100 * time.Second)
	var slowest, deployed time.Duration
	for time.Now().Before(deadline) {
		slowest = max(slowest, s.pass(t, ns))
		if deployed == 0 && s.running(t, fresh.ID)() {
			deployed = time.Since(silentSince)
		}
		time.Sleep(2 * time.Second)
	}
	t.Logf("slowest pass %s, the new service ran after %s", slowest.Round(100*time.Millisecond), deployed.Round(time.Second))
	if deployed == 0 || slowest > 40*time.Second {
		t.Errorf("deployed after %s, slowest pass %s", deployed, slowest)
	}
	if st := s.reported(t, sto.ID); st.State != state.StorageMissing {
		t.Errorf("reported as %+v", st)
	}
	if c := s.container(t, db.ID); c == nil || c.ID != before || !c.Running() {
		t.Errorf("the database's container: %+v", c)
	}

	nfs.back()
	back := time.Now()
	<-started
	s.run(t, ns, func() bool {
		return s.ready(db.ID)() && s.container(t, w1.ID) == nil && s.running(t, w2.ID)() && s.reported(t, sto.ID).State == state.StorageReady
	})
	t.Logf("everything is as wanted %s after the share came back", time.Since(back).Round(time.Second))
	time.Sleep(2 * time.Second)

	// And the server itself crashes.
	nfs.crash()
	time.Sleep(10 * time.Second)
	nfs.start()
	time.Sleep(20 * time.Second)
	close(l.stop)
	l.wg.Wait()
	if c := s.container(t, db.ID); c == nil || c.ID != before || !c.Running() {
		t.Fatalf("the database was restarted: %+v", c)
	}
	if got := s.count(t, db.ID); got < l.confirmed.Load() || got%batch != 0 || got == 0 {
		// Lost, or read wrongly once?
		time.Sleep(5 * time.Second)
		again := s.count(t, db.ID)
		if _, err := s.api.ContainerRestart(ctx, before, client.ContainerRestartOptions{}); err != nil {
			t.Error(err)
		}
		converge(t, s.env, ns, s.ready(db.ID))
		t.Fatalf("%d rows, %d confirmed; counted again: %d, after a restart: %d", got, l.confirmed.Load(), again, s.count(t, db.ID))
	}
	if _, err := s.sql(db.ID, "CHECKPOINT"); err != nil {
		t.Fatal(err)
	}
	sum := s.checksum(t, db.ID)
	// Read again from the files.
	if _, err := s.api.ContainerRestart(ctx, before, client.ContainerRestartOptions{}); err != nil {
		t.Fatal(err)
	}
	converge(t, s.env, ns, s.ready(db.ID))
	if got := s.checksum(t, db.ID); got != sum {
		t.Fatalf("%s, before %s", got, sum)
	}
}

// Another port than 2049, after the connection was lost.
func TestNFSOtherPortReconnects(t *testing.T) {
	nfs := startNFS(t, 12049)
	s := nfsEnv(t, nfs)
	sto := nfs.spec()
	s.create(t, sto)
	vol := newVolume(sto.ID)
	w := s.worker(t, &vol)
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)
	s.run(t, ns, s.running(t, w.ID))
	id := s.container(t, w.ID).ID
	lines := func() string { return nfs.exec(nfs.id, "wc", "-l", "/export/launchroom/"+string(vol.Name)+"/log") }
	time.Sleep(3 * time.Second)
	nfs.crash()
	time.Sleep(5 * time.Second)
	nfs.start()
	was := lines()
	start := time.Now()
	for lines() == was {
		if time.Since(start) > 2*time.Minute {
			t.Fatal("doesn't write again")
		}
		time.Sleep(time.Second)
	}
	t.Logf("writes again after %s", time.Since(start).Round(time.Second))
	if c := s.container(t, w.ID); c == nil || c.ID != id || !c.Running() {
		t.Fatalf("%+v", c)
	}
}

// The address behind a name changes. While the old one is dead, the kernel
// sends mounts through the new one over its connection to the old one, so
// nothing starts, nothing is stopped, and the report says why. Once the old
// address is back, the next deployment gets an entry with the new one.
func TestNFSAddressChanges(t *testing.T) {
	nfs := startNFS(t, 2049)
	s := nfsEnv(t, nfs)
	var answer atomic.Pointer[string]
	set := func(a string) { answer.Store(&a) }
	set(nfs.addr(2))
	s.c.resolve = func(context.Context, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr(*answer.Load())}, nil
	}
	s.restart(t)
	sto := nfs.spec()
	sto.Host = "nas.example.com"
	s.create(t, sto)
	vol, vol2 := newVolume(sto.ID), newVolume(sto.ID)
	w, w2 := s.worker(t, &vol), s.worker(t, &vol2)
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol}, w)
	s.run(t, ns, s.running(t, w.ID))
	id := s.container(t, w.ID).ID
	time.Sleep(3 * time.Second)

	nfs.drop(2)
	set(nfs.addr(3))
	ns = s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol, vol2}, w, w2)
	s.use(t, ns)
	start := time.Now()
	for !strings.Contains(s.reported(t, sto.ID).Message, "it moved from "+nfs.addr(2)+" to "+nfs.addr(3)) {
		if time.Since(start) > 3*time.Minute {
			t.Fatalf("%+v", s.reported(t, sto.ID))
		}
		s.m.Check(t.Context(), sto)
		s.pass(t, ns)
		time.Sleep(5 * time.Second)
	}
	t.Logf("said after %s", time.Since(start).Round(time.Second))
	if r := s.reported(t, sto.ID); r.Moved == nil || string(r.Moved.From) != nfs.addr(2) || string(r.Moved.To) != nfs.addr(3) || string(r.Address) != nfs.addr(2) {
		t.Fatalf("%+v", r)
	}
	if c := s.container(t, w.ID); c == nil || c.ID != id || !c.Running() {
		t.Fatalf("the running service: %+v", c)
	}
	if st := status(s.rec, w2.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMissing {
		t.Fatalf("a new service: %+v", st)
	}

	nfs.back()
	start = time.Now()
	next := s.worker(t, &vol)
	next.Service, next.Environment, vol.Service = w.Service, w.Environment, w.Service
	ns = s.state([]state.StorageSpec{sto}, []state.VolumeSpec{vol, vol2}, next, w2)
	s.run(t, ns, func() bool { return s.running(t, next.ID)() && s.running(t, w2.ID)() })
	t.Logf("both run %s after the old address came back", time.Since(start).Round(time.Second))
	v, err := s.api.VolumeInspect(t.Context(), string(vol.Name), client.VolumeInspectOptions{})
	if err != nil || !strings.Contains(v.Volume.Options["o"], nfs.addr(3)) {
		t.Fatalf("still the old address: %+v %v", v.Volume.Options, err)
	}
	log := "/export/launchroom/" + string(vol.Name) + "/log"
	if r := s.reported(t, sto.ID); r.Moved != nil || string(r.Address) != nfs.addr(3) {
		t.Fatalf("%+v", r)
	}
	was := nfs.exec(nfs.id, "wc", "-l", log)
	eventuallyTrue(t, "it writes to the same file", func() bool { return nfs.exec(nfs.id, "wc", "-l", log) != was })
}

// An app can't reach the share, not even over a connection from before the
// rule, while this server's own mount goes on.
func TestNFSFirewallOpenConnection(t *testing.T) {
	nfs := startNFS(t, 2049)
	s := nfsEnv(t, nfs)
	ctx := t.Context()
	pullImage(t, s.api, busyboxImage)
	f := &fwEnv{t: t, api: s.api, engine: s.engine, server: s.serverID}
	// The app is a container in a declared environment network.
	local := newVolume("")
	plain := s.worker(t, &local)
	s.run(t, s.state(nil, []state.VolumeSpec{local}, plain), s.running(t, plain.ID))
	app := fwNet{name: "lr-e_storage", subnet: netip.MustParsePrefix("10.231.252.0/24")}
	// Private networks are allowed for apps here, else the app never gets
	// there in the first place.
	private := []netip.Prefix{netip.MustParsePrefix("10.99.0.0/16")}
	if err := firewall.New(firewall.Options{Backend: firewall.NewBackend(), Networks: s.engine.ListNetworks, AllowPrivate: private}).Sync(ctx); err != nil {
		t.Fatal(err)
	}
	// An NFS NULL call now and one later, over one connection. Each answer
	// is 28 bytes.
	null := `printf '\200\000\000\050\000\000\000\001\000\000\000\000\000\000\000\002\000\001\206\243\000\000\000\004\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000\000'`
	probe := func(wait string) func() string {
		id := f.run(ctx, app, netip.Addr{}, crashShell, "-c", "{ "+null+"; sleep "+wait+"; "+null+"; sleep 5; } | timeout 60 nc "+nfs.addr(2)+" 2049 | wc -c")
		return func() string {
			t.Helper()
			for range 180 {
				info, err := s.api.ContainerInspect(ctx, id, client.ContainerInspectOptions{})
				if err != nil {
					t.Fatal(err)
				}
				if !info.Container.State.Running {
					break
				}
				time.Sleep(500 * time.Millisecond)
			}
			logs, err := s.api.ContainerLogs(ctx, id, client.ContainerLogsOptions{ShowStdout: true})
			if err != nil {
				t.Fatal(err)
			}
			defer func() { _ = logs.Close() }()
			var out strings.Builder
			if _, err := stdcopy.StdCopy(&out, io.Discard, logs); err != nil {
				t.Fatal(err)
			}
			return strings.TrimSpace(out.String())
		}
	}
	if got := probe("1")(); got != "56" {
		t.Fatalf("without a storage the app gets %q bytes, want 56: the test proves nothing", got)
	}
	open := probe("30")
	time.Sleep(3 * time.Second)

	sto := nfs.spec()
	rules := firewall.New(firewall.Options{Backend: firewall.NewBackend(), Networks: s.engine.ListNetworks, AllowPrivate: private, NetworkStorages: s.m.Blocked})
	s.create(t, sto)
	vol := newVolume(sto.ID)
	w := s.worker(t, &vol)
	ns := s.state([]state.StorageSpec{sto}, []state.VolumeSpec{local, vol}, plain, w)
	s.run(t, ns, s.running(t, w.ID))
	if err := rules.Sync(ctx); err != nil { // private networks stay allowed
		t.Fatal(err)
	}
	if got := open(); got != "28" {
		t.Errorf("over the open connection the app got %q bytes, want only the first 28", got)
	}
	if got := probe("1")(); got != "0" {
		t.Errorf("over a new connection the app got %q bytes", got)
	}
	log := "/export/launchroom/" + string(vol.Name) + "/log"
	was := nfs.exec(nfs.id, "wc", "-l", log)
	eventuallyTrue(t, "the server's own mount goes on", func() bool { return nfs.exec(nfs.id, "wc", "-l", log) != was })
}
