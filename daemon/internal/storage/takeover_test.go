package storage

import (
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// runningDatabase is a server with a database on a share that has its claim.
func runningDatabase(t *testing.T, epoch int64) (*world, *disk, state.VolumeSpec, []docker.Volume) {
	t.Helper()
	ctx := t.Context()
	a, _, d := twoServers(t)
	v := claimed(name1, vol1, state.ClaimExclusive, epoch, "", true)
	a.declare([]state.StorageSpec{shareSpec()}, v)
	if err := a.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := a.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	vols, err := a.d.ListVolumes(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if got := a.m.TakenOver(a.ns, vols); len(got) != 0 {
		t.Fatalf("nothing happened yet: %+v", got)
	}
	return a, d, v, vols
}

// Way 2: every condition of contract-2 §3.8 with its opposite.
func TestTakenOverByStorage(t *testing.T) {
	ctx := t.Context()
	good := state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 2, TakeoverFrom: server}
	claim := func(f func(*state.StorageFileClaim)) func(*testing.T, *world, *disk) {
		return func(t *testing.T, _ *world, d *disk) {
			c := good
			f(&c)
			d.putFile(t, server2, c)
		}
	}
	declared := func(f func(*state.VolumeSpec)) func(*testing.T, *world, *disk) {
		return func(t *testing.T, w *world, d *disk) {
			d.putFile(t, server2, good)
			v := w.ns.Volumes[0]
			c := *v.Claim
			v.Claim = &c
			f(&v)
			w.declare(w.ns.Storages, v)
		}
	}
	for name, c := range map[string]struct {
		change func(t *testing.T, w *world, d *disk)
		want   bool
	}{
		"as confirmed":                   {claim(func(*state.StorageFileClaim) {}), true},
		"epoch much higher":              {claim(func(c *state.StorageFileClaim) { c.Epoch = 9 }), true},
		"same epoch":                     {claim(func(c *state.StorageFileClaim) { c.Epoch = 1 }), false},
		"no takeoverFrom":                {claim(func(c *state.StorageFileClaim) { c.TakeoverFrom = "" }), false},
		"taken over from a third server": {claim(func(c *state.StorageFileClaim) { c.TakeoverFrom = server3 }), false},
		"shared claim":                   {claim(func(c *state.StorageFileClaim) { c.Mode, c.TakeoverFrom = state.ClaimShared, "" }), false},
		"another volume, same name":      {claim(func(c *state.StorageFileClaim) { c.Volume = "vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B" }), false},
		"same volume, another name":      {claim(func(c *state.StorageFileClaim) { c.Name = name2 }), false},
		"no file":                        {func(*testing.T, *world, *disk) {}, false},
		"empty file":                     {func(_ *testing.T, _ *world, d *disk) { d.put(names.StorageServerFile(server2), "") }, false},
		"cut off": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			n := names.StorageServerFile(server2)
			d.put(n, d.files[n][:len(d.files[n])-2])
		}, false},
		"an unknown field": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			n := names.StorageServerFile(server2)
			d.put(n, strings.Replace(d.files[n], `{`, `{"new":1,`, 1))
		}, false},
		"another version": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			n := names.StorageServerFile(server2)
			d.put(n, strings.Replace(d.files[n], `"version":1`, `"version":2`, 1))
		}, false},
		"of another storage": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			n := names.StorageServerFile(server2)
			d.put(n, strings.Replace(d.files[n], sto1, sto2, 1))
		}, false},
		"file name of another server": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			d.put(names.StorageServerFile(server3), d.files[names.StorageServerFile(server2)])
			d.mu.Lock()
			delete(d.files, names.StorageServerFile(server2))
			d.mu.Unlock()
		}, false},
		"that server is gone": {func(t *testing.T, w *world, d *disk) {
			d.putFile(t, server2, good)
			w.ns.GoneServers = []state.ServerID{server2}
		}, false},
		"not a database here":   {declared(func(v *state.VolumeSpec) { v.Claim.Database = false }), false},
		"shared here":           {declared(func(v *state.VolumeSpec) { v.Claim.Mode, v.Claim.Database = state.ClaimShared, false }), false},
		"moved back here since": {declared(func(v *state.VolumeSpec) { v.Claim.Epoch = 3 }), false},
		"no claim here":         {declared(func(v *state.VolumeSpec) { v.Claim = nil }), false},
		"another marker":        {func(t *testing.T, _ *world, d *disk) { d.putFile(t, server2, good); swap(d, sto1, sto2) }, false},
		"read-only":             {func(t *testing.T, _ *world, d *disk) { d.putFile(t, server2, good); d.readOnly = true }, false},
		"the share is away":     {func(t *testing.T, w *world, d *disk) { d.putFile(t, server2, good); clear(w.disks) }, false},
		"another storage's owner": {func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, good)
			swap(d, install, "ins_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8C")
		}, false},
	} {
		t.Run(name, func(t *testing.T) {
			w, d, _, vols := runningDatabase(t, 1) //nolint:contextcheck // uses the test's own context
			c.change(t, w, d)
			for range 3 {
				w.advance(takeoverAgain)
				w.m.Check(ctx, shareSpec())
			}
			got := w.m.TakenOver(w.ns, vols)
			if (len(got) == 1) != c.want || len(got) > 1 {
				t.Fatalf("got %+v, want %t", got, c.want)
			}
			if c.want && (got[0].Way != state.TakeoverByStorage || got[0].By != server2 || got[0].Name != name1 || got[0].Epoch < 2) {
				t.Fatalf("%+v", got[0])
			}
		})
	}
}

func TestTakenOverNeedsTwoFreshLooks(t *testing.T) {
	ctx := t.Context()
	w, d, v, vols := runningDatabase(t, 1)
	good := state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 2, TakeoverFrom: server}
	taken := func(step string, want bool) {
		t.Helper()
		if got := w.m.TakenOver(w.ns, vols); (len(got) == 1) != want {
			t.Fatalf("%s: %+v", step, got)
		}
	}
	look := func(d time.Duration) { w.advance(d); w.m.Check(ctx, shareSpec()) }
	d.putFile(t, server2, good)
	look(time.Second)
	taken("one look", false)
	look(takeoverAgain - time.Second)
	taken("a second one too soon", false)
	other := good
	other.Epoch = 3
	d.putFile(t, server2, other)
	look(time.Second)
	taken("the second look says something else", false)
	look(takeoverAgain)
	taken("the same twice", true)
	w.advance(takeoverFresh + time.Second)
	taken("an old look", false)
	look(0)
	taken("looked again", true)
	bad := vols[:0:0]
	for _, x := range vols {
		if x.Name != name1 {
			bad = append(bad, x)
		}
	}
	if got := w.m.TakenOver(w.ns, bad); len(got) != 0 {
		t.Fatalf("no such volume here: %+v", got)
	}

	// The claim is given back once no container refers to the volume.
	id, err := w.d.CreateContainer(ctx, workload(name1))
	if err != nil {
		t.Fatal(err)
	}
	w.m.tick(ctx, false)
	if claimOn(d.serverFile(t, server), name1) == nil {
		t.Fatal("released while a container is there")
	}
	if err := w.d.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	w.m.tick(ctx, false)
	if claimOn(d.serverFile(t, server), name1) != nil {
		t.Fatal("not released")
	}
	if g := w.m.Gate(w.ns, v); g == nil || g.Code != state.FailureStorageClaimed {
		t.Fatalf("it must not start again: %v", g)
	}
}

func TestOthersFilesAreReadEveryMinute(t *testing.T) {
	ctx := t.Context()
	w, d, _, _ := runningDatabase(t, 1)
	d.putFile(t, server2, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 2, TakeoverFrom: server})
	w.advance(takeoverEvery - time.Second)
	n := len(w.runs)
	w.m.tick(ctx, false)
	if len(w.runs) != n {
		t.Fatal("looked too early")
	}
	w.advance(time.Second)
	w.m.tick(ctx, false)
	w.advance(takeoverAgain)
	ready := w.ready
	w.m.tick(ctx, false)
	if w.m.TakenOver(w.ns, must(w.d.ListVolumes(ctx))) == nil || w.ready == ready {
		t.Fatal("not seen after two ticks, or no pass was asked for")
	}
}

func must[T any](v T, _ error) T { return v }

// Way 1: every condition with its opposite.
func TestTakenOverByDashboard(t *testing.T) {
	good := state.VolumeTakeover{Volume: vol1, Name: name1, Storage: sto1, Epoch: 3, By: server2}
	for name, c := range map[string]struct {
		change func(w *world, ns *state.NodeState, tk *state.VolumeTakeover)
		want   bool
	}{
		"as confirmed":   {func(*world, *state.NodeState, *state.VolumeTakeover) {}, true},
		"same epoch":     {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) { tk.Epoch = 2 }, false},
		"lower epoch":    {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) { tk.Epoch = 1 }, false},
		"by this server": {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) { tk.By = server }, false},
		"another volume": {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) {
			tk.Volume = "vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B"
		}, false},
		"another name":          {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) { tk.Name = name2 }, false},
		"another storage":       {func(_ *world, _ *state.NodeState, tk *state.VolumeTakeover) { tk.Storage = sto2 }, false},
		"storage of one server": {func(_ *world, ns *state.NodeState, _ *state.VolumeTakeover) { ns.Storages[0].Filesystem = "ext4" }, false},
		"still declared": {func(_ *world, ns *state.NodeState, _ *state.VolumeTakeover) {
			ns.Volumes = []state.VolumeSpec{claimed(name1, vol1, state.ClaimExclusive, 2, "", true)}
		}, false},
		"after a restart":          {func(w *world, _ *state.NodeState, _ *state.VolumeTakeover) { w.m = New(w.m.o) }, true},
		"epoch not known any more": {func(w *world, _ *state.NodeState, _ *state.VolumeTakeover) { w.m.o.Dir = t.TempDir(); w.m = New(w.m.o) }, false},
	} {
		t.Run(name, func(t *testing.T) {
			w, _, _, vols := runningDatabase(t, 2)
			tk := good
			ns := &state.NodeState{ServerID: server, Storages: []state.StorageSpec{shareSpec()}}
			c.change(w, ns, &tk)
			ns.TakenOver = []state.VolumeTakeover{tk}
			got := w.m.TakenOver(ns, vols)
			if (len(got) == 1) != c.want || c.want && (got[0].Way != state.TakeoverByDashboard || got[0].VolumeTakeover != good) {
				t.Fatalf("got %+v, want %t", got, c.want)
			}
		})
	}
	// A service that isn't a managed database is stopped like any other.
	w, _, v, vols := runningDatabase(t, 2)
	c := *v.Claim
	c.Database = false
	v.Claim = &c
	w.m.TakenOver(&state.NodeState{ServerID: server, Storages: []state.StorageSpec{shareSpec()}, Volumes: []state.VolumeSpec{v}}, vols)
	if got := w.m.TakenOver(&state.NodeState{ServerID: server, Storages: []state.StorageSpec{shareSpec()}, TakenOver: []state.VolumeTakeover{good}}, vols); len(got) != 0 {
		t.Fatalf("%+v", got)
	}
}

// A dashboard restored from a backup sends lower epochs. A claim left over
// from an earlier takeover must not count again then.
func TestRestoredDashboardKillsNothing(t *testing.T) {
	ctx := t.Context()
	w, d, _, vols := runningDatabase(t, 3)
	d.putFile(t, server2, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 2, TakeoverFrom: server})
	w.declare([]state.StorageSpec{shareSpec()}, claimed(name1, vol1, state.ClaimExclusive, 1, "", true))
	for range 3 {
		w.advance(takeoverAgain)
		w.m.Check(ctx, shareSpec())
	}
	if got := w.m.TakenOver(w.ns, vols); len(got) != 0 {
		t.Fatalf("%+v", got)
	}
}
