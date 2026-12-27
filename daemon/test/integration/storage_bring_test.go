//go:build integration

package integration

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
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

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Bringing a disk along (contract-2 §3): a loop disk moves between this test
// server and a second one in a container of its own. Both share a kernel, so
// each server's launchroomd is told which loop disks are its own.

// clone is the disk as it is at this moment, services running: what somebody
// has who pulls it, or restores a provider's snapshot. It isn't attached.
func (d *loopDisk) clone(t *testing.T) *loopDisk {
	t.Helper()
	src, err := os.Open(d.file)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = src.Close() }()
	dst, err := os.CreateTemp("/var/lib/docker", "lr-itest-disk-")
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = dst.Close() }()
	c := &loopDisk{file: dst.Name(), size: d.size, uuid: d.uuid}
	t.Cleanup(func() { _ = os.Remove(c.file) })
	if err := unix.IoctlFileClone(int(dst.Fd()), int(src.Fd())); err != nil {
		t.Skipf("the test server's disk can't copy a file at one moment: %v", err)
	}
	return c
}

// own tells launchroomd here which disks it has.
func (s *storageEnv) own(t *testing.T, disks ...*loopDisk) {
	t.Helper()
	s.c.Files = nil
	for _, d := range disks {
		s.c.Files = append(s.c.Files, d.file)
	}
	s.restart(t)
}

func (b *secondServer) exec(argv ...string) {
	b.t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	ex, err := b.outer.ExecCreate(ctx, b.id, client.ExecCreateOptions{Cmd: argv})
	if err != nil {
		b.t.Fatal(err)
	}
	if _, err := b.outer.ExecStart(ctx, ex.ID, client.ExecStartOptions{}); err != nil {
		b.t.Fatal(err)
	}
	for {
		st, err := b.outer.ExecInspect(ctx, ex.ID, client.ExecInspectOptions{})
		if err != nil {
			b.t.Fatal(err)
		}
		if !st.Running {
			if st.ExitCode != 0 {
				b.t.Fatalf("%v ended with %d", argv, st.ExitCode)
			}
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
}

// attach puts the disk into the second server and only there.
func (b *secondServer) attach(d *loopDisk) {
	b.t.Helper()
	d.attach(b.t)
	_ = os.Remove("/dev/disk/by-uuid/" + string(d.uuid))
	b.exec("rm", "-f", "/dev/"+d.name)
	b.exec("mknod", "/dev/"+d.name, "b", "7", strings.TrimPrefix(d.name, "loop"))
	b.exec("mkdir", "-p", "/dev/disk/by-uuid")
	b.exec("ln", "-sfn", "../../"+d.name, "/dev/disk/by-uuid/"+string(d.uuid))
	b.env.c.Files = []string{d.file}
}

func (b *secondServer) detach(d *loopDisk) {
	b.t.Helper()
	b.exec("rm", "-f", "/dev/disk/by-uuid/"+string(d.uuid))
	d.detach(b.t)
}

func (b *secondServer) read(name string, v any) bool {
	raw, err := os.ReadFile(filepath.Join(b.dir, "data", name)) //nolint:gosec // the test's own folder
	return err == nil && json.Unmarshal(raw, v) == nil
}

// setup carries out one setup task there.
func (b *secondServer) setup(s *state.StorageSetupSpec) *state.StorageSetupResult {
	b.t.Helper()
	if err := s.Validate(); err != nil {
		b.t.Fatal(err)
	}
	file := filepath.Join(b.dir, "data", "setup.json")
	_ = os.Remove(file)
	keep := b.env.c
	b.env.c.Setup, b.env.c.Reconcile = s, false
	b.use(b.env.state(nil, nil))
	b.env.c = keep
	var res state.StorageSetupResult
	for start := time.Now(); !b.read("setup.json", &res); time.Sleep(100 * time.Millisecond) {
		if time.Since(start) > time.Minute {
			b.t.Fatalf("no answer to the setup\n%s", b.log())
		}
	}
	return &res
}

// status is the storage as launchroomd there reported it since a moment ago.
func (b *secondServer) status(id state.StorageID) *state.StorageStatus {
	var r state.StorageReport
	if !b.read("report.json", &r) {
		return nil
	}
	if i := slices.IndexFunc(r.Storages, func(s state.StorageStatus) bool { return s.ID == id }); i >= 0 {
		return &r.Storages[i]
	}
	return nil
}

func (b *secondServer) wait(what string, limit time.Duration, f func() bool) {
	b.t.Helper()
	for start := time.Now(); !f(); time.Sleep(200 * time.Millisecond) {
		if time.Since(start) > limit {
			b.t.Fatalf("%s never happened there\n%s", what, b.log())
		}
	}
}

// released: no service's entry is left in Docker. launchroomd's own entry for
// the storage may stay a while; it is mounted only while a helper runs.
func (s *storageEnv) released(ctx context.Context) bool {
	vs, err := s.engine.ListVolumes(ctx)
	return err == nil && !slices.ContainsFunc(vs, func(v docker.Volume) bool { return names.ReServiceVolume.MatchString(v.Name) })
}

func takeOverSpec(sto state.StorageSpec, from state.ServerID) *state.StorageSetupSpec {
	return &state.StorageSetupSpec{Storage: sto, Action: state.StorageTakeOver, Expect: &state.StorageMarkerRef{Storage: sto.ID, Installation: sto.Installation, Server: from}}
}

// sameService gives another server's workload the same service and data.
func sameService(w, from state.WorkloadSpec) state.WorkloadSpec {
	w.Service, w.Environment, w.Mounts = from.Service, from.Environment, from.Mounts
	return w
}

// sums has a checksum over the rows up to id, whatever came later.
func (s *storageEnv) sums(t *testing.T, wl state.WorkloadID, id int64) string {
	t.Helper()
	out, err := s.sql(wl, "SELECT count(*), sum(hashtextextended(body, id)) FROM load WHERE id <= "+strconv.FormatInt(id, 10))
	if err != nil {
		t.Fatal(err)
	}
	return out
}

const insertRows = "INSERT INTO load SELECT g, repeat(md5(g::text), 16) FROM generate_series(%d, %d) g"

func TestStorageDiskMovesToAnotherServer(t *testing.T) {
	d := newLoopDisk(t, 3<<30)
	a := setupStorage(t, d)
	b := newSecondServer(t, a)
	ctx := t.Context()
	for _, e := range []*storageEnv{a, b.env} {
		if err := e.engine.PullImage(ctx, postgresImage); err != nil {
			t.Fatal(err)
		}
	}
	sto := a.format(t, d)
	stos := []state.StorageSpec{sto}
	vol := newVolume(sto.ID)
	wa := a.postgres(t, vol.ID)
	vol.Service = wa.Service
	vols := []state.VolumeSpec{vol}
	before := a.state(stos, vols, wa)
	a.run(t, before, a.ready(wa.ID))
	const first = 300000
	if _, err := a.sql(wa.ID, "CREATE TABLE load (id bigint PRIMARY KEY, body text); "+fmt.Sprintf(insertRows, 1, first)); err != nil {
		t.Fatal(err)
	}
	want := a.sums(t, wa.ID, first)

	// ---- planned ----

	a.run(t, a.state(stos, vols), a.gone(wa.ID))
	released := a.state(nil, nil)
	a.run(t, released, func() bool {
		if !a.released(ctx) {
			return false
		}
		r := a.m.Report(ctx)
		i := slices.IndexFunc(r.Found, func(f state.FoundStorage) bool { return f.Device == d.dev })
		return len(r.Storages) == 0 && i >= 0 && r.Found[i].Blocked == "" && r.Found[i].Marker != nil && r.Found[i].Marker.Server == a.serverID
	})
	d.detach(t)
	a.own(t)
	b.attach(d)

	if res := b.setup(takeOverSpec(sto, "")); res.Refusal != state.SetupOtherServer || res.Marker == nil || res.Marker.Server != a.serverID {
		t.Fatalf("without naming its server: %+v", res)
	}
	res := b.setup(takeOverSpec(sto, a.serverID))
	if res.Refusal != "" || res.Marker == nil || res.Marker.Server != b.env.serverID ||
		!slices.Contains(res.Marker.Volumes, state.StorageMarkerVolume{Volume: vol.ID, Name: vol.Name}) {
		t.Fatalf("%+v\n%s", res, b.log())
	}
	wb := sameService(b.env.postgres(t, vol.ID), wa)
	there := b.env.state(stos, vols, wb)
	b.use(there)
	b.wait("Postgres", 3*time.Minute, b.env.ready(wb.ID))
	if got := b.env.sums(t, wb.ID, first); got != want {
		t.Fatalf("after the planned move: %s, want %s", got, want)
	}

	// ---- that server dies while its database writes ----

	last, stop := atomic.Int64{}, make(chan struct{})
	last.Store(first)
	var wg sync.WaitGroup
	wg.Go(func() {
		for {
			select {
			case <-stop:
				return
			default:
			}
			n := last.Load()
			if _, err := b.env.sql(wb.ID, fmt.Sprintf(insertRows, n+1, n+500)); err == nil {
				last.Store(n + 500)
			}
		}
	})
	stopLoad := sync.OnceFunc(func() { close(stop); wg.Wait() })
	defer stopLoad()
	time.Sleep(5 * time.Second)
	confirmed := last.Load()
	pulled := d.clone(t)
	t.Logf("%d rows were confirmed when the disk was pulled", confirmed)
	stopLoad()
	b.stop()
	wantAll := b.env.sums(t, wb.ID, confirmed)
	sweep(t, b.env.api) // off: nothing runs there any more
	b.detach(d)

	pulled.attach(t)
	t.Cleanup(func() { pulled.detach(t) })
	a.own(t, pulled)
	if res, err := a.m.Setup(ctx, takeOverSpec(sto, a.serverIDOf(b))); err != nil || res.Marker.Server != a.serverID {
		t.Fatalf("%+v %v", res, err)
	}
	wa2 := sameService(a.postgres(t, vol.ID), wa)
	a.run(t, a.state(stos, vols, wa2), a.ready(wa2.ID))
	if got := a.sums(t, wa2.ID, confirmed); got != wantAll {
		t.Fatalf("after the disk was pulled: %s, want %s", got, wantAll)
	}
	if n := a.count(t, wa2.ID); n < confirmed {
		t.Fatalf("%d of %d rows", n, confirmed)
	}

	// ---- the dead server comes back with its old state and gets the disk ----

	a.run(t, a.state(stos, vols), a.gone(wa2.ID))
	a.run(t, released, func() bool { return a.released(ctx) })
	pulled.detach(t)
	a.own(t)
	b.attach(pulled)
	_ = os.Remove(filepath.Join(b.dir, "data", "report.json"))
	b.use(there)
	b.wait("the mismatch", time.Minute, func() bool {
		s := b.status(sto.ID)
		return s != nil && s.State == state.StorageMismatch && s.Marker != nil && s.Marker.Server == a.serverID
	})
	for end := time.Now().Add(15 * time.Second); time.Now().Before(end); time.Sleep(200 * time.Millisecond) {
		if isRunning(b.env.container(t, wb.ID)) {
			t.Fatal("the database started on a disk that belongs to another server")
		}
	}
	b.stop()
	sweep(t, b.env.api)
	b.detach(pulled)
}

func (*storageEnv) serverIDOf(b *secondServer) state.ServerID { return b.env.serverID }

// A disk that was pulled wasn't unmounted. Every filesystem has to come back
// from that by itself: nothing is repaired.
func TestStoragePulledDiskMounts(t *testing.T) {
	for _, fs := range []state.FilesystemType{"ext4", "xfs", "btrfs"} {
		t.Run(string(fs), func(t *testing.T) {
			d := newLoopDisk(t, 2<<30)
			s := setupStorage(t, d)
			ctx := t.Context()
			sto := s.mkfs(t, d, fs)
			stos := []state.StorageSpec{sto}
			vol := newVolume(sto.ID)
			w := s.postgres(t, vol.ID)
			vol.Service = w.Service
			vols := []state.VolumeSpec{vol}
			s.run(t, s.state(stos, vols, w), s.ready(w.ID))
			if _, err := s.sql(w.ID, "CREATE TABLE load (id bigint, body text); "+fmt.Sprintf(insertRows, 1, 50000)); err != nil {
				t.Fatal(err)
			}
			l := s.load(w.ID)
			time.Sleep(3 * time.Second)
			confirmed := 50000 + l.confirmed.Load()
			pulled := d.clone(t)
			close(l.stop)
			l.wg.Wait()

			s.run(t, s.state(stos, vols), s.gone(w.ID))
			s.run(t, s.state(nil, nil), func() bool { return s.released(ctx) })
			d.detach(t)
			pulled.attach(t)
			t.Cleanup(func() { pulled.detach(t) })
			s.own(t, pulled)
			s.use(t, s.state(nil, nil))
			eventuallyTrue(t, "the disk is found", func() bool {
				return slices.ContainsFunc(s.m.Report(ctx).Found, func(f state.FoundStorage) bool {
					if f.Device == pulled.dev && f.UUID == sto.UUID && f.Blocked == "" {
						t.Logf("found without mounting it: marker %t", f.Marker != nil)
						return true
					}
					return false
				})
			})
			if res, err := s.m.Setup(ctx, takeOverSpec(sto, "")); err != nil || len(res.Marker.Volumes) != 1 {
				t.Fatalf("%+v %v", res, err)
			}
			w2 := sameService(s.postgres(t, vol.ID), w)
			s.run(t, s.state(stos, vols, w2), s.ready(w2.ID))
			if n := s.count(t, w2.ID); n < confirmed {
				t.Fatalf("%d of %d rows", n, confirmed)
			}
			_ = s.checksum(t, w2.ID) // reads every row
		})
	}
}

// A provider's snapshot: first attached beside the original, then on another
// server, where it becomes a storage of its own.
func TestStorageCopiedDisk(t *testing.T) {
	for _, fs := range []state.FilesystemType{"ext4", "xfs", "btrfs"} {
		t.Run(string(fs), func(t *testing.T) { copiedDisk(t, fs) })
	}
}

func copiedDisk(t *testing.T, fs state.FilesystemType) {
	d := newLoopDisk(t, 1<<30)
	s := setupStorage(t, d)
	b := newSecondServer(t, s)
	ctx := t.Context()
	for _, e := range []*storageEnv{s, b.env} {
		if err := e.engine.PullImage(ctx, busyboxImage); err != nil {
			t.Fatal(err)
		}
	}
	sto := s.mkfs(t, d, fs)
	stos := []state.StorageSpec{sto}
	vol, late := newVolume(sto.ID), newVolume(sto.ID)
	w, wl := s.worker(t, &vol), s.worker(t, &late)
	one := s.state(stos, []state.VolumeSpec{vol}, w)
	s.run(t, one, s.running(t, w.ID))
	time.Sleep(3 * time.Second)
	started := s.container(t, w.ID)
	snapshot := d.clone(t)

	snapshot.attach(t) // the server's link by UUID now leads to the copy
	t.Cleanup(func() { snapshot.detach(t) })
	s.own(t, d, snapshot)
	two := s.state(stos, []state.VolumeSpec{vol, late}, w, wl)
	s.use(t, two)
	for _, link := range []*loopDisk{snapshot, d} {
		link.link(t)
		for range 5 {
			_ = s.rec.Reconcile(ctx, two)
			time.Sleep(time.Second)
		}
		if isRunning(s.container(t, wl.ID)) {
			t.Fatal("a new service started while the disk has a copy")
		}
		if st := s.reported(t, sto.ID); st.State != state.StorageMismatch {
			t.Fatalf("%+v", st)
		}
		if c := s.container(t, w.ID); !isRunning(c) || c.ID != started.ID || !c.StartedAt.Equal(started.StartedAt) {
			t.Fatal("the running service was touched")
		}
		eventuallyTrue(t, "the copy is shown", func() bool {
			return slices.ContainsFunc(s.m.Report(ctx).Found, func(f state.FoundStorage) bool { return f.Blocked == state.BlockDuplicate })
		})
	}
	snapshot.detach(t)
	d.link(t)
	s.own(t, d)
	s.run(t, two, s.running(t, wl.ID))

	// On the other server. Both share a kernel, which holds one xfs or btrfs
	// with this UUID at a time, so the original is detached meanwhile.
	s.run(t, s.state(stos, []state.VolumeSpec{vol, late}), func() bool { return s.container(t, w.ID) == nil && s.container(t, wl.ID) == nil })
	d.detach(t)
	s.own(t)
	b.attach(snapshot)
	copyOf := sto
	copyOf.ID = state.StorageID(randomID("sto"))
	res := b.setup(&state.StorageSetupSpec{Storage: copyOf, Action: state.StorageFork, Expect: &state.StorageMarkerRef{Storage: sto.ID, Installation: sto.Installation}})
	if res.Refusal != "" || res.Marker == nil || res.Marker.Storage != copyOf.ID || res.Marker.Server != b.env.serverID || len(res.Marker.Volumes) != 0 {
		t.Fatalf("%+v\n%s", res, b.log())
	}
	fresh := newVolume(copyOf.ID)
	wb := b.env.worker(t, &fresh)
	b.use(b.env.state([]state.StorageSpec{copyOf}, []state.VolumeSpec{fresh}, wb))
	b.wait("the service on the copy", 2*time.Minute, b.env.running(t, wb.ID))
	b.wait("the old folder", time.Minute, func() bool {
		s := b.status(copyOf.ID)
		return s != nil && slices.ContainsFunc(s.Folders, func(f state.StorageFolder) bool { return f.Name == vol.Name && f.Volume == "" })
	})
	b.stop()
	sweep(t, b.env.api)
	b.detach(snapshot)
	d.attach(t)
	s.own(t, d)
	s.run(t, two, func() bool { return s.running(t, w.ID)() && s.running(t, wl.ID)() })
}

// Two servers use one app volume, take turns in turning it on and off, and
// nothing that needs the data at rest runs while one of them still has it.
func TestNFSVolumeOnTwoServers(t *testing.T) {
	nfs := startNFS(t, 2049)
	a := nfsEnv(t, nfs)
	b := newSecondServer(t, a)
	ctx := t.Context()
	for _, e := range []*storageEnv{a, b.env} {
		if err := e.engine.PullImage(ctx, busyboxImage); err != nil {
			t.Fatal(err)
		}
	}
	sto := nfs.spec()
	a.create(t, sto)
	stos := []state.StorageSpec{sto}
	claim := func(v state.VolumeSpec, mode state.ClaimMode, epoch int64) []state.VolumeSpec {
		v.Claim = &state.VolumeClaim{Mode: mode, Epoch: epoch}
		return []state.VolumeSpec{v}
	}
	v := newVolume(sto.ID)
	wa := a.worker(t, &v)
	wb := sameService(b.env.worker(t, &v), wa)
	v.Service = wa.Service
	a.run(t, a.state(stos, claim(v, state.ClaimExclusive, 1), wa), a.running(t, wa.ID))
	started := a.container(t, wa.ID)

	// The second server is early and waits.
	b.use(b.env.state(stos, claim(v, state.ClaimShared, 2), wb))
	b.wait("a look at the share", time.Minute, func() bool { return b.status(sto.ID) != nil })
	time.Sleep(10 * time.Second)
	if isRunning(b.env.container(t, wb.ID)) {
		t.Fatal("it started beside an exclusive claim")
	}
	both := a.state(stos, claim(v, state.ClaimShared, 2), wa)
	a.run(t, both, a.running(t, wa.ID))
	b.wait("the second instance", 2*time.Minute, b.env.running(t, wb.ID))
	if c := a.container(t, wa.ID); !isRunning(c) || c.ID != started.ID || !c.StartedAt.Equal(started.StartedAt) {
		t.Fatal("turning it on restarted the service")
	}

	// Off here, still on there.
	a.run(t, a.state(stos, claim(v, state.ClaimShared, 2)), a.gone(wa.ID))
	res, err := a.m.Copy(ctx, &state.VolumeCopySpec{
		Volume: v.ID, Service: v.Service, Environment: wa.Environment, Pass: state.CopyFinal,
		Source: state.VolumeLocation{Name: v.Name, Storage: sto.ID}, Target: state.VolumeLocation{Name: volumeName()},
	}, t.Logf, nil)
	if err == nil || res == nil || res.Refusal != state.CopySourceInUse {
		t.Errorf("a final copy while the other server runs: %+v %v", res, err)
	}
	a.use(t, a.state(stos, nil))
	del := state.VolumeDeletion{ID: v.ID, Name: v.Name, Service: v.Service, Environment: wa.Environment, Storage: sto.ID, RequestedAt: time.Now().UTC()}
	if out, msg := a.m.Delete(ctx, del); out != state.VolumeRefused || !strings.Contains(msg, string(b.env.serverID)) {
		t.Fatalf("a deletion while the other server runs: %s %s", out, msg)
	}
	if log := nfs.exec(nfs.id, "wc", "-c", "/export/"+names.StorageFolder+"/"+string(v.Name)+"/log"); strings.HasPrefix(log, "0 ") {
		t.Fatal("the file is empty")
	}
	b.use(b.env.state(stos, nil))
	b.wait("the end of the claim", 2*time.Minute, func() bool {
		out, _ := a.m.Delete(ctx, del)
		return out == state.VolumeDeleted
	})
	b.stop()
}
