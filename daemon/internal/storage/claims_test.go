package storage

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	server2 = "srv_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B"
	server3 = "srv_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8C"
	vol2    = "vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B"
)

func shareSpec() state.StorageSpec {
	return state.StorageSpec{ID: sto1, Installation: install, Kind: state.StorageMount, Filesystem: "nfs4", MountPoint: "/mnt/nas"}
}

func claimed(name string, id state.VolumeID, mode state.ClaimMode, epoch int64, from state.ServerID, database bool) state.VolumeSpec {
	return state.VolumeSpec{ID: id, Name: state.HostName(name), Storage: sto1, Claim: &state.VolumeClaim{Mode: mode, Epoch: epoch, TakeoverFrom: from, Database: database}}
}

// onShare puts a share into the world of one server.
func onShare(w *world, id state.ServerID, d *disk) *world {
	if id != server {
		w.d = dockerfake.New(string(id))
		w.m.o.Docker, w.m.o.Server = w.d, id
	}
	w.d.AddImage("img")
	w.table += "9 1 0:62 / /mnt/nas rw - nfs4 nas:/v rw\n"
	w.disks[device(shareSpec())] = d
	return w
}

func (w *world) labels() map[string]string {
	l := labelsOf(sto1)
	l[names.LabelServer] = string(w.m.o.Server)
	return l
}

// twoServers see the same share.
func twoServers(t *testing.T) (a, b *world, d *disk) {
	t.Helper()
	a = newWorld(t)
	d = a.attach(shareSpec(), true)
	d.dev, d.uuid = "0:62", ""
	onShare(a, server, d)
	b = onShare(newWorld(t), server2, d)
	a.declare([]state.StorageSpec{shareSpec()})
	b.declare([]state.StorageSpec{shareSpec()})
	return a, b, d
}

func (d *disk) serverFile(t *testing.T, id state.ServerID) *state.StorageServerFile {
	t.Helper()
	d.mu.Lock()
	defer d.mu.Unlock()
	return storagevol.ReadServerFile(names.StorageServerFile(id), []byte(d.files[names.StorageServerFile(id)])).File
}

func (d *disk) put(name, content string) {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.files[name] = content
}

func (d *disk) putFile(t *testing.T, id state.ServerID, claims ...state.StorageFileClaim) {
	t.Helper()
	b, err := json.Marshal(state.StorageServerFile{Version: 1, Storage: sto1, Server: id, Claims: claims})
	if err != nil {
		t.Fatal(err)
	}
	d.put(names.StorageServerFile(id), string(b))
}

func TestDecideEveryPair(t *testing.T) {
	const x, s = state.ClaimExclusive, state.ClaimShared
	for _, c := range []struct {
		mine, other  state.ClaimMode
		mineE, their int64
		from         state.ServerID
		gone         bool
		want         string // start, after or refuse
	}{
		{s, s, 1, 1, "", false, "start"},
		{s, s, 1, 2, "", false, "start"},
		{s, s, 2, 1, "", false, "start"},
		{x, x, 1, 2, "", false, "refuse"},
		{x, x, 1, 2, server2, false, "refuse"},
		{x, x, 2, 2, "", false, "refuse"},
		{x, x, 2, 2, server2, false, "refuse"},
		{x, x, 2, 1, "", false, "refuse"},
		{x, x, 2, 1, server2, false, "after"},
		{x, x, 2, 1, server3, false, "refuse"},
		{x, s, 1, 2, "", false, "refuse"},
		{x, s, 2, 1, "", false, "refuse"},
		{x, s, 2, 1, server2, false, "after"},
		{s, x, 1, 2, "", false, "refuse"},
		{s, x, 2, 1, "", false, "refuse"},
		{s, x, 2, 2, "", false, "refuse"},
		{x, x, 1, 2, "", true, "start"},
		{s, x, 1, 2, "", true, "start"},
	} {
		t.Run(fmt.Sprintf("%s %d from %s, other %s %d, gone %t", c.mine, c.mineE, c.from, c.other, c.their, c.gone), func(t *testing.T) {
			files := map[state.ServerID]*state.StorageServerFile{
				server:  {Claims: []state.StorageFileClaim{{Name: name1, Mode: c.mine, Epoch: c.mineE}}},
				server2: {Claims: []state.StorageFileClaim{{Name: name1, Mode: c.other, Epoch: c.their}, {Name: name2, Mode: x, Epoch: 99}}},
			}
			var gone []state.ServerID
			if c.gone {
				gone = []state.ServerID{server2}
			}
			v := decide(server, name1, &state.VolumeClaim{Mode: c.mine, Epoch: c.mineE, TakeoverFrom: c.from}, files, gone)
			got := "start"
			if v.by != "" {
				got = "refuse"
			} else if v.after != "" {
				got = "after"
			}
			if got != c.want {
				t.Fatalf("got %s, want %s", got, c.want)
			}
		})
	}
	// A takeover doesn't cover a third server.
	files := map[state.ServerID]*state.StorageServerFile{
		server2: {Claims: []state.StorageFileClaim{{Name: name1, Mode: x, Epoch: 1}}},
		server3: {Claims: []state.StorageFileClaim{{Name: name1, Mode: x, Epoch: 1}}},
	}
	if v := decide(server, name1, &state.VolumeClaim{Mode: x, Epoch: 2, TakeoverFrom: server2}, files, nil); v.by != server3 {
		t.Fatalf("%+v", v)
	}
}

// Two servers that add volumes to one share at the same moment lose nothing.
func TestTwoServersAddVolumes(t *testing.T) {
	a, b, d := twoServers(t)
	ctx := context.Background()
	const rounds = 500 // 1000 volumes in all
	name := func(server, i int) string { return fmt.Sprintf("lr-v_%08x%08x", server, i) }
	id := func(i int) state.VolumeID {
		const digits = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"
		return state.VolumeID("vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8" + string([]byte{digits[i>>10&31], digits[i>>5&31], digits[i&31]}))
	}
	var wg sync.WaitGroup
	for s, w := range []*world{a, b} {
		wg.Go(func() {
			for i := range rounds {
				l := w.labels()
				l[names.LabelVolume] = string(id(i))
				if err := w.m.EnsureVolume(ctx, sto1, name(s, i), l); err != nil {
					t.Error(err)
					return
				}
			}
		})
	}
	wg.Wait()
	marker := d.files[storagevol.MarkerFile]
	for _, w := range []*world{a, b} {
		w.m.Check(ctx, shareSpec())
		e := w.m.entry(shareSpec())
		if len(e.known) != 2*rounds {
			t.Errorf("knows %d volumes, want %d", len(e.known), 2*rounds)
		}
		for s := range 2 {
			for i := range rounds {
				if !e.knows(name(s, i)) {
					t.Fatalf("lost %s", name(s, i))
				}
			}
		}
	}
	if strings.Contains(marker, "lr-v_") {
		t.Error("a server wrote into the marker of a shared storage")
	}
}

func TestClaimBeforeAStart(t *testing.T) {
	ctx := context.Background()
	a, b, d := twoServers(t)
	mine := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	a.declare([]state.StorageSpec{shareSpec()}, mine)
	b.declare([]state.StorageSpec{shareSpec()}, mine)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := a.m.Ready(ctx, mine); err != nil {
		t.Fatal(err)
	}
	if f := d.serverFile(t, server); len(f.Claims) != 1 || f.Claims[0].Epoch != 1 {
		t.Fatalf("file %+v", f)
	}

	// The other server waits, and leaves no claim behind.
	if err := b.m.EnsureVolume(ctx, sto1, name1, b.labels()); err != nil {
		t.Fatal(err)
	}
	var nr *NotReadyError
	if err := b.m.Ready(ctx, mine); !errors.As(err, &nr) || nr.Code != state.FailureStorageClaimed || nr.ClaimedBy != server || !strings.Contains(nr.Message, server) {
		t.Fatalf("want storage_claimed, got %v", err)
	}
	if g := b.m.Gate(b.ns, mine); g == nil || g.Code != state.FailureStorageClaimed {
		t.Fatalf("gate %v", g)
	}
	if f := d.serverFile(t, server2); f != nil && len(f.Claims) != 0 {
		t.Fatalf("a refused claim stays: %+v", f)
	}

	// It starts by itself once the first one lets go.
	b.m.tick(ctx, false)
	a.declare([]state.StorageSpec{shareSpec()})
	a.m.tick(ctx, false)
	if f := d.serverFile(t, server); len(f.Claims) != 0 {
		t.Fatalf("not released: %+v", f)
	}
	ready := b.ready
	b.advance(retryEvery)
	b.m.tick(ctx, false)
	if b.ready == ready {
		t.Error("nobody was told that the volume is free")
	}
	if err := b.m.Ready(ctx, mine); err != nil {
		t.Fatal(err)
	}
	r := b.m.Report(ctx)
	if c := r.Storages[0].Claims; len(c) != 1 || c[0].Server != server2 || c[0].Mode != state.ClaimExclusive {
		t.Fatalf("reported claims %+v", c)
	}
	if err := (&state.Report{Storage: r}).Storage.Storages[0].Claims[0].Mode.Validate(); err != nil {
		t.Fatal(err)
	}
}

// Whatever order two servers start in, never both do.
func TestTwoServersStartAtOnce(t *testing.T) {
	ctx := context.Background()
	for range 200 {
		a, b, _ := twoServers(t)
		mine := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
		var started [2]bool
		var wg sync.WaitGroup
		for _, w := range []*world{a, b} {
			w.declare([]state.StorageSpec{shareSpec()}, mine)
			if err := w.m.EnsureVolume(ctx, sto1, name1, w.labels()); err != nil {
				t.Fatal(err)
			}
		}
		for i, w := range []*world{a, b} {
			wg.Go(func() { started[i] = w.m.Ready(ctx, mine) == nil })
		}
		wg.Wait()
		if started[0] && started[1] {
			t.Fatal("both servers may start")
		}
	}
}

func TestSharedClaims(t *testing.T) {
	ctx := context.Background()
	a, b, d := twoServers(t)
	for i, w := range []*world{a, b} {
		v := claimed(name1, vol1, state.ClaimShared, int64(1+i), "", false)
		w.declare([]state.StorageSpec{shareSpec()}, v)
		if err := w.m.EnsureVolume(ctx, sto1, name1, w.labels()); err != nil {
			t.Fatal(err)
		}
		if err := w.m.Ready(ctx, v); err != nil {
			t.Fatal(err)
		}
	}
	if len(d.serverFile(t, server).Claims) != 1 || len(d.serverFile(t, server2).Claims) != 1 {
		t.Fatal("claims missing")
	}
}

func TestTakeoverOfADatabaseWaits(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	d.putFile(t, server2, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 1})
	v := claimed(name1, vol1, state.ClaimExclusive, 2, server2, true)
	a.declare([]state.StorageSpec{shareSpec()}, v)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	waits := func(want bool) {
		t.Helper()
		var nr *NotReadyError
		if err := a.m.Ready(ctx, v); want != (errors.As(err, &nr) && nr.Code == state.FailureStorageClaimed) || !want && err != nil {
			t.Fatalf("waiting=%t, got %v", want, err)
		}
	}
	waits(true)
	if f := d.serverFile(t, server); len(f.Claims) != 1 || f.Claims[0].TakeoverFrom != server2 {
		t.Fatalf("the claim has to be there while it waits: %+v", f)
	}
	a.advance(takeoverWait - time.Second)
	waits(true)
	if a.m.Gate(a.ns, v) == nil {
		t.Error("the gate is open too early")
	}
	a.advance(time.Second)
	if g := a.m.Gate(a.ns, v); g != nil {
		t.Errorf("gate %v", g)
	}
	waits(false)

	// A restarted launchroomd remembers that the wait is over.
	again := New(a.m.o)
	if err := again.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	// A server that is gone for good isn't waited for.
	d.putFile(t, server2, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 2})
	v.Claim.Epoch = 3
	a.declare([]state.StorageSpec{shareSpec()}, v)
	a.ns.GoneServers = []state.ServerID{server2}
	waits(false)
}

func TestUnreadableServerFile(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	broken := names.StorageServerFile(server2)
	for what, content := range map[string]string{
		"empty": "", "cut off": `{"version":1,"stor`, "other version": `{"version":2,"storage":"` + sto1 + `","server":"` + server2 + `"}`,
		"another server's": `{"version":1,"storage":"` + sto1 + `","server":"` + server3 + `"}`,
	} {
		t.Run(what, func(t *testing.T) {
			d.put(broken, content)
			v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
			a.declare([]state.StorageSpec{shareSpec()}, v)
			if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
				t.Fatal(err)
			}
			var nr *NotReadyError
			if err := a.m.Ready(ctx, v); !errors.As(err, &nr) || nr.State != state.StorageMismatch {
				t.Fatalf("an exclusive claim: %v", err)
			}
			if st := a.m.Check(ctx, shareSpec()); st != state.StorageReady {
				t.Fatalf("the storage itself is %s", st)
			}
			s := claimed(name1, vol1, state.ClaimShared, 1, "", false)
			if err := a.m.Ready(ctx, s); err != nil {
				t.Fatalf("a shared claim: %v", err)
			}
			a.ns.GoneServers = []state.ServerID{server2}
			if err := a.m.Ready(ctx, v); err != nil {
				t.Fatalf("the file of a server that is gone: %v", err)
			}
		})
	}
}

// The claim arrived, but launchroomd never heard so.
func TestLostAnswer(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	a.declare([]state.StorageSpec{shareSpec()}, v)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	a.after = func() error { return errors.New("connection reset") }
	if err := a.m.Ready(ctx, v); err == nil {
		t.Fatal("started without an answer")
	}
	a.after = nil
	if err := a.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	if n := len(d.serverFile(t, server).Claims); n != 1 {
		t.Fatalf("%d claims", n)
	}
}

// A write that was cut off destroys the server's own file. Its copy brings
// the volumes back, so no missing folder is ever made anew.
func TestOwnFileLost(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	a.declare([]state.StorageSpec{shareSpec()}, v)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := a.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	own := names.StorageServerFile(server)
	for _, content := range []string{"", `{"version":1,`} {
		d.put(own, content)
		m := New(a.m.o) // restarted
		m.Check(ctx, shareSpec())
		if !m.entry(shareSpec()).knows(name1) {
			t.Fatal("the volume is forgotten")
		}
		if c := m.entry(shareSpec()).claimsOf(server); len(c) != 0 {
			t.Fatalf("reports a claim that isn't on the storage: %+v", c)
		}
		m.tick(ctx, false)
		if f := d.serverFile(t, server); f == nil || len(f.Volumes) != 1 || len(f.Claims) != 1 {
			t.Fatalf("not repaired: %+v", f)
		}
	}
	delete(d.folders, name1)
	_ = a.d.RemoveVolume(ctx, name1)
	delete(d.files, own)
	m := New(a.m.o)
	if err := m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err == nil {
		t.Fatal("made an empty folder for a volume that was there before")
	}
}

func TestReleaseWaitsForContainersAndTheShare(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	a.declare([]state.StorageSpec{shareSpec()}, v)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := a.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	id, err := a.d.CreateContainer(ctx, workload(name1)) // stopped
	if err != nil {
		t.Fatal(err)
	}
	claims := func() int { return len(d.serverFile(t, server).Claims) }
	a.declare(nil) // the storage leaves together with the volume
	a.m.tick(ctx, false)
	if claims() != 1 {
		t.Fatal("released while a stopped container has the volume")
	}
	if err := a.d.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	delete(a.disks, device(shareSpec())) // the share is away
	a.advance(probeEvery)
	a.m.tick(ctx, false)
	a.disks[device(shareSpec())] = d
	a.advance(probeEvery)
	a.m.tick(ctx, false)
	if claims() != 0 {
		t.Fatal("not released")
	}
	a.m.tick(ctx, false)
	if left, _ := os.ReadDir(a.m.copyDir()); len(left) != 0 {
		t.Errorf("copies left: %v", left)
	}
}

// A service that runs since before claims existed gets one and is never
// stopped, whatever the others have.
func TestRunningServiceGetsItsClaim(t *testing.T) {
	ctx := context.Background()
	a, _, d := twoServers(t)
	v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	plain := v
	plain.Claim = nil
	a.declare([]state.StorageSpec{shareSpec()}, plain)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	id, err := a.d.CreateContainer(ctx, workload(name1))
	if err != nil {
		t.Fatal(err)
	}
	if err := a.d.StartContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	d.putFile(t, server2, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 5})
	a.declare([]state.StorageSpec{shareSpec()}, v)
	a.m.tick(ctx, true)
	if f := d.serverFile(t, server); len(f.Claims) != 1 {
		t.Fatalf("no claim: %+v", f)
	}
	if err := a.m.Ready(ctx, v); err == nil {
		t.Fatal("a second start isn't refused")
	}
	if f := d.serverFile(t, server); len(f.Claims) != 1 {
		t.Fatal("the claim of a running container was taken back")
	}
	cs, _ := a.d.ListContainers(ctx, nil)
	if !slices.ContainsFunc(cs, func(c docker.Container) bool { return c.ID == id && c.Running() }) {
		t.Fatal("the container was stopped")
	}
}

// One-server disks keep their folders in the marker.
func TestLocalDiskKeepsTheMarker(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	d := w.attach(diskSpec(sto1), true)
	v := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	w.declare([]state.StorageSpec{diskSpec(sto1)}, v)
	if err := w.m.EnsureVolume(ctx, sto1, name1, w.labels()); err != nil {
		t.Fatal(err)
	}
	w.m.tick(ctx, true)
	if !strings.Contains(d.files[storagevol.MarkerFile], name1) || d.files[names.StorageServerFile(server)] != "" {
		t.Fatalf("files %v", d.files)
	}
	if err := w.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	if f := d.serverFile(t, server); f == nil || len(f.Claims) != 1 {
		t.Fatalf("a claim belongs into the server's file: %+v", f)
	}
}

func TestJoinAShare(t *testing.T) {
	ctx := context.Background()
	a, b, d := twoServers(t)
	d.has, d.files = false, map[string]string{}
	a.declare(nil)
	b.declare(nil)
	if _, err := a.m.Setup(ctx, &state.StorageSetupSpec{Storage: shareSpec(), Action: state.StorageCreate}); err != nil {
		t.Fatal(err)
	}
	a.declare([]state.StorageSpec{shareSpec()})
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	marker := d.files[storagevol.MarkerFile]
	res, err := b.m.Setup(ctx, &state.StorageSetupSpec{Storage: shareSpec(), Action: state.StorageAdopt, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install}})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Marker.Volumes) != 1 || res.Marker.Volumes[0].Name != name1 {
		t.Errorf("the other server's volume is missing: %+v", res.Marker)
	}
	if d.files[storagevol.MarkerFile] != marker {
		t.Error("the second server wrote the marker again")
	}
	if d.serverFile(t, server) == nil || d.serverFile(t, server2) == nil {
		t.Error("a server has no file")
	}
	delete(d.files, storagevol.MarkerFile)
	delete(d.files, storagevol.MarkerPreviousFile)
	clear(d.folders)
	var r *setupRefusal
	if _, err := b.m.Setup(ctx, &state.StorageSetupSpec{Storage: shareSpec(), Action: state.StorageCreate}); !errors.As(err, &r) || r.r != state.SetupFolderExists {
		t.Errorf("a folder with servers' files counts as empty: %v", err)
	}
}

func TestDeleteOnAShare(t *testing.T) {
	ctx := context.Background()
	a, b, d := twoServers(t)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["f"] = "x"
	// The other server never made this volume, but knows it.
	del := state.VolumeDeletion{ID: vol1, Name: name1, Service: svc1, Environment: env1, Storage: sto1}
	other := del
	other.ID = vol2
	if out, _ := b.m.Delete(ctx, other); out != state.VolumeRefused {
		t.Fatalf("another volume's folder: %s", out)
	}
	if out, msg := a.m.Delete(ctx, del); out != state.VolumeDeleted {
		t.Fatalf("%s %s", out, msg)
	}
	if f := d.serverFile(t, server); len(f.Volumes) != 0 || len(d.folders[name1]) != 0 {
		t.Fatalf("left: %+v %v", f, d.folders[name1])
	}
}
