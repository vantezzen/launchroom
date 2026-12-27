package storage

import (
	"context"
	"encoding/json"
	"errors"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	otherInstall = "ins_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B"
	uuid2        = "22222222-2222-3333-4444-555555555555"
)

func markerOf(server state.ServerID) *state.StorageMarker {
	return &state.StorageMarker{
		Version: 1, Storage: sto1, Installation: install, Server: server,
		Volumes: []state.StorageMarkerVolume{{Volume: vol1, Name: name1}},
	}
}

func (d *disk) mark(t *testing.T, file string, m *state.StorageMarker) {
	t.Helper()
	b, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}
	d.put(file, string(b))
}

func (d *disk) marked(t *testing.T) *state.StorageMarker {
	t.Helper()
	m, ok := (&storagevol.Probe{Marker: d.files[storagevol.MarkerFile], MarkerPrevious: d.files[storagevol.MarkerPreviousFile]}).ReadMarker()
	if !ok {
		t.Fatalf("no marker: %v", d.files)
	}
	return m
}

// moved is a disk from another server with a service's data on it.
func moved(t *testing.T, from state.ServerID) (*world, *disk) {
	t.Helper()
	w := newWorld(t)
	d := w.attach(diskSpec(sto1), true)
	d.mark(t, storagevol.MarkerFile, markerOf(from))
	d.folders[name1] = map[string]string{"data": "x"}
	return w, d
}

func takeOver(from state.ServerID) *state.StorageSetupSpec {
	return &state.StorageSetupSpec{Storage: diskSpec(sto1), Action: state.StorageTakeOver, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install, Server: from}}
}

func fork() *state.StorageSetupSpec {
	return &state.StorageSetupSpec{Storage: diskSpec(sto2), Action: state.StorageFork, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install}}
}

func TestTakeOver(t *testing.T) {
	ctx := context.Background()
	w, d := moved(t, server2)
	// Here first, with the desired state of before: nothing starts.
	w.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
	if st := w.m.Check(ctx, diskSpec(sto1)); st != state.StorageMismatch {
		t.Fatalf("another server's disk is %s", st)
	}
	if r := w.m.Report(ctx); r.Storages[0].Marker == nil || r.Storages[0].Marker.Server != server2 {
		t.Fatalf("the report doesn't name the server: %+v", r.Storages[0])
	}
	w.declare(nil)
	res, err := w.m.Setup(ctx, takeOver(server2))
	if err != nil || res.Marker == nil || res.Marker.Server != server || len(res.Marker.Volumes) != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	if m := d.marked(t); m.Server != server || m.Storage != sto1 || d.folders[name1]["data"] != "x" {
		t.Fatalf("%+v %v", m, d.folders)
	}
	if d.files[storagevol.MarkerFile] != d.files[storagevol.MarkerPreviousFile] {
		t.Error("the previous marker still names the other server")
	}
	// The volume is known with its folder: only Docker's entry is made.
	w.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
	before := d.files[storagevol.MarkerFile]
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil || d.files[storagevol.MarkerFile] != before {
		t.Fatalf("%v", err)
	}
	// The server it came from finds itself with the disk again.
	old := newWorld(t)
	old.d = dockerfake.New(server2)
	old.m.o.Server, old.m.o.Docker = server2, old.d
	old.disks = w.disks
	old.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
	var nr *NotReadyError
	if err := old.m.Ready(ctx, volumeSpec(name1, sto1)); !errors.As(err, &nr) || nr.Code != state.FailureStorageMismatch {
		t.Fatalf("the old server would start: %v", err)
	}
}

func TestTakeOverAndForkRefusals(t *testing.T) {
	gone := func(w *world) { w.ns.GoneServers = []state.ServerID{server3} }
	file := func(t *testing.T, d *disk, id state.ServerID) {
		d.putFile(t, id, state.StorageFileClaim{Volume: vol1, Name: name1, Mode: state.ClaimExclusive, Epoch: 1})
	}
	for name, c := range map[string]struct {
		task   *state.StorageSetupSpec
		change func(t *testing.T, w *world, d *disk)
		want   state.StorageSetupRefusal
	}{
		"take over":            {takeOver(server2), nil, ""},
		"without a server":     {takeOver(""), func(t *testing.T, _ *world, d *disk) { d.mark(t, storagevol.MarkerFile, markerOf("")) }, ""},
		"back to its server":   {takeOver(""), func(t *testing.T, _ *world, d *disk) { d.mark(t, storagevol.MarkerFile, markerOf(server)) }, ""},
		"from a gone server":   {takeOver(server2), func(t *testing.T, w *world, d *disk) { d.mark(t, storagevol.MarkerFile, markerOf(server3)); gone(w) }, ""},
		"from a third server":  {takeOver(server2), func(t *testing.T, _ *world, d *disk) { d.mark(t, storagevol.MarkerFile, markerOf(server3)) }, state.SetupOtherServer},
		"from nobody expected": {takeOver(""), nil, state.SetupOtherServer},
		"another launchroom": {takeOver(server2), func(t *testing.T, _ *world, d *disk) {
			m := markerOf(server2)
			m.Installation = otherInstall
			d.mark(t, storagevol.MarkerFile, m)
		}, state.SetupOtherInstallation},
		"another storage": {takeOver(server2), func(t *testing.T, _ *world, d *disk) {
			m := markerOf(server2)
			m.Storage = sto2
			d.mark(t, storagevol.MarkerFile, m)
		}, state.SetupMarkerMismatch},
		"no marker": {takeOver(server2), func(_ *testing.T, _ *world, d *disk) { clear(d.files) }, state.SetupMarkerMismatch},
		// The older marker beside it must not count then.
		"newer marker": {takeOver(server2), func(t *testing.T, _ *world, d *disk) {
			d.mark(t, storagevol.MarkerPreviousFile, markerOf(server2))
			d.put(storagevol.MarkerFile, `{"version":2,"storage":"`+sto1+`","installation":"`+install+`"}`)
		}, state.SetupMarkerVersion},
		"claim of a third server": {takeOver(server2), func(t *testing.T, _ *world, d *disk) { file(t, d, server3) }, state.SetupClaimed},
		"claim of its server":     {takeOver(server2), func(t *testing.T, _ *world, d *disk) { file(t, d, server2) }, ""},
		"claim of a gone server":  {takeOver(server2), func(t *testing.T, w *world, d *disk) { file(t, d, server3); gone(w) }, ""},
		"unreadable file":         {takeOver(server2), func(_ *testing.T, _ *world, d *disk) { d.put(names.StorageServerFile(server3), "{") }, state.SetupClaimed},
		"unreadable, but gone":    {takeOver(server2), func(_ *testing.T, w *world, d *disk) { d.put(names.StorageServerFile(server3), "{"); gone(w) }, ""},
		"read-only":               {takeOver(server2), func(_ *testing.T, _ *world, d *disk) { d.readOnly = true }, state.SetupReadOnly},
		"not there":               {takeOver(server2), func(_ *testing.T, w *world, _ *disk) { clear(w.disks) }, state.SetupMissing},

		"fork":                   {fork(), nil, ""},
		"fork the original here": {fork(), func(_ *testing.T, w *world, _ *disk) { w.ns.Storages = []state.StorageSpec{{ID: sto1}} }, state.SetupInUse},
		"fork with claims":       {fork(), func(t *testing.T, w *world, d *disk) { file(t, d, server3); gone(w) }, state.SetupClaimed},
		"fork another launchroom": {fork(), func(t *testing.T, _ *world, d *disk) {
			m := markerOf(server2)
			m.Installation = otherInstall
			d.mark(t, storagevol.MarkerFile, m)
		}, state.SetupOtherInstallation},
		"fork a third storage": {fork(), func(t *testing.T, _ *world, d *disk) {
			m := markerOf(server2)
			m.Storage = "sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8C"
			d.mark(t, storagevol.MarkerFile, m)
		}, state.SetupMarkerMismatch},
		"adopt from another server": {&state.StorageSetupSpec{Storage: diskSpec(sto1), Action: state.StorageAdopt, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install}}, nil, state.SetupOtherServer},
	} {
		t.Run(name, func(t *testing.T) {
			if err := c.task.Validate(); err != nil {
				t.Fatal(err)
			}
			w, d := moved(t, server2)
			if c.change != nil {
				c.change(t, w, d)
			}
			before := map[string]string{}
			for n, s := range d.files {
				before[n] = s
			}
			res, err := w.m.Setup(context.Background(), c.task)
			if c.want == "" {
				if err != nil || res.Marker.Server != server {
					t.Fatalf("%+v %v", res, err)
				}
				return
			}
			if err == nil || res == nil || res.Refusal != c.want {
				t.Fatalf("%+v %v, want %s", res, err, c.want)
			}
			for n, s := range d.files {
				if before[n] != s {
					t.Errorf("%s was written: %s", n, s)
				}
			}
		})
	}
}

// Each step can be the last one before a crash, and each file can be cut off
// while it is written. The disk is then still the old storage or already the
// new one, and the same task finishes the work.
func TestMarkerIsReplacedInSteps(t *testing.T) {
	crash := errors.New("crash")
	for name, task := range map[string]*state.StorageSetupSpec{"take over": takeOver(server2), "fork": fork()} {
		for _, torn := range []bool{false, true} {
			for step := 1; step <= 3; step++ {
				w, d := moved(t, server2)
				n := 0
				after := func() error {
					if n++; n != step {
						return nil
					}
					if torn { // the file of this step only got half way
						f := storagevol.MarkerPreviousFile
						if step == 2 {
							f = storagevol.MarkerFile
						}
						d.files[f] = d.files[f][:20]
					}
					return crash
				}
				w.after = after
				if _, err := w.m.Setup(context.Background(), task); !errors.Is(err, crash) {
					t.Fatalf("%s %d: %v", name, step, err)
				}
				isNew := step == 3 || step == 2 && !torn
				if m := d.marked(t); (m.Server == server) != isNew || (m.Storage == task.Storage.ID && m.Server == server) != isNew {
					t.Errorf("%s, step %d, torn %t: %+v", name, step, torn, m)
				}
				w.after = nil
				res, err := w.m.Setup(context.Background(), task)
				if err != nil || res.Marker.Server != server || res.Marker.Storage != task.Storage.ID {
					t.Fatalf("%s, step %d, torn %t, repeated: %+v %v", name, step, torn, res, err)
				}
				if d.files[storagevol.MarkerFile] != d.files[storagevol.MarkerPreviousFile] || d.folders[name1]["data"] != "x" {
					t.Errorf("%s, step %d: %v", name, step, d.files)
				}
			}
		}
	}
}

func TestForkKeepsFilesNobodyUses(t *testing.T) {
	ctx := context.Background()
	w, d := moved(t, server2)
	res, err := w.m.Setup(ctx, fork())
	if err != nil || len(res.Marker.Volumes) != 0 || res.Marker.Storage != sto2 {
		t.Fatalf("%+v %v", res, err)
	}
	w.declare([]state.StorageSpec{diskSpec(sto2)})
	w.m.Check(ctx, diskSpec(sto2))
	if f := w.m.Report(ctx).Storages[0].Folders; len(f) != 1 || f[0].Name != name1 || f[0].Volume != "" {
		t.Fatalf("%+v", f)
	}
	// Not even a volume of the same name gets them.
	if err := w.m.EnsureVolume(ctx, sto2, name1, labelsOf(sto2)); err == nil || d.folders[name1]["data"] != "x" {
		t.Fatalf("%v", err)
	}
}

// A marker the disk had before it carried a server still counts.
func TestMarkerServer(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	d := w.attach(diskSpec(sto1), true)
	if st := w.m.Check(ctx, diskSpec(sto1)); st != state.StorageReady {
		t.Fatalf("%s", st)
	}
	d.put(storagevol.MarkerFile, `{"version":2}`)
	if st := w.m.Check(ctx, diskSpec(sto1)); st != state.StorageMismatch {
		t.Fatalf("a newer marker: %s", st)
	}
	clear(d.files)
	d.has = false
	if res, err := w.m.Setup(ctx, &state.StorageSetupSpec{Storage: diskSpec(sto1), Action: state.StorageCreate}); err != nil || res.Marker.Server != server {
		t.Fatalf("%+v %v", res, err)
	}
	w.declare([]state.StorageSpec{diskSpec(sto1)})
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil || d.marked(t).Server != server {
		t.Fatalf("a new volume lost the server: %v", err)
	}

	share := newWorld(t)
	s := share.attach(shareSpec(), false)
	s.dev, s.uuid = "0:62", ""
	onShare(share, server, s)
	if res, err := share.m.Setup(ctx, &state.StorageSetupSpec{Storage: shareSpec(), Action: state.StorageCreate}); err != nil || res.Marker.Server != "" {
		t.Fatalf("a share belongs to no server: %+v %v", res, err)
	}
}

// identities makes the identify helper answer.
func (w *world) identities(ids map[string]*storagevol.Identity) {
	w.hook = func(_ context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		if h.Command.Verb != storagevol.VerbIdentify {
			return storagevol.Line{}, nil, false
		}
		if id := ids[strings.TrimPrefix(h.HostDevice, "/dev/")]; id != nil {
			return storagevol.Line{Identity: id}, nil, true
		}
		return storagevol.Line{}, errors.New("i/o error"), true
	}
}

func TestTwoDisksWithOneUUID(t *testing.T) {
	ctx := context.Background()
	ext := func() *storagevol.Identity { return &storagevol.Identity{Filesystem: "ext4", UUID: uuid1} }
	sdb, sdc := hostmounts.Disk{Name: "sdb", Device: "8:16", SizeBytes: 1 << 40}, hostmounts.Disk{Name: "sdc", Device: "8:32", SizeBytes: 1 << 40}
	setup := func(t *testing.T) *world {
		w := newWorld(t)
		w.sys = []hostmounts.Disk{sdb}
		w.identities(map[string]*storagevol.Identity{"sdb": ext(), "sdc": ext()})
		w.attach(diskSpec(sto1), true)
		w.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
		if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
			t.Fatal(err)
		}
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil {
			t.Fatalf("one disk: %v", err)
		}
		return w
	}
	refused := func(t *testing.T, w *world) {
		t.Helper()
		var nr *NotReadyError
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); !errors.As(err, &nr) || nr.State != state.StorageMismatch || !strings.Contains(nr.Message, "copies of each other") {
			t.Fatalf("%v", err)
		}
	}
	// The look of a moment ago doesn't count once a disk came.
	t.Run("a copy comes", func(t *testing.T) {
		w := setup(t)
		w.m.nearby = w.m.signature()
		w.sys = append(w.sys, sdc)
		refused(t, w)
		w.m.tick(ctx, true)
		r := w.m.Report(ctx)
		if len(r.Found) != 1 || r.Found[0].Name != "sdc" || r.Found[0].Blocked != state.BlockDuplicate || r.Storages[0].State != state.StorageMismatch {
			t.Fatalf("%+v", r)
		}
		if res, _ := w.m.Setup(ctx, takeOver("")); res == nil || res.Refusal != state.SetupDuplicate {
			t.Fatalf("%+v", res)
		}
		w.sys = w.sys[:1]
		w.m.seen = map[string]seenDisk{}
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil {
			t.Fatalf("detached: %v", err)
		}
	})
	// The running service holds the first disk, new mounts get the copy.
	t.Run("the service holds the original", func(t *testing.T) {
		w := setup(t)
		w.sys = append(w.sys, sdc)
		w.table += "40 1 8:16 / /var/lib/docker/volumes/" + name1 + "/_data rw - ext4 /dev/sdb rw\n"
		w.disks[device(diskSpec(sto1))].dev = "8:32"
		w.advance(freshFor)
		refused(t, w)
		w.sys = w.sys[1:] // pulled, but still mounted
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil {
			t.Fatalf("a disk that is gone counts: %v", err)
		}
	})
	// The kernel doesn't mount an xfs beside one with the same UUID.
	t.Run("the copy can't be mounted", func(t *testing.T) {
		w := setup(t)
		identify := w.hook
		w.hook = func(ctx context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
			if h.Command.Verb == storagevol.VerbProbe {
				return storagevol.Line{}, errors.New("error while mounting volume: failed to mount /dev/sdc: invalid argument"), true
			}
			return identify(ctx, h)
		}
		var nr *NotReadyError
		w.advance(freshFor)
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); !errors.As(err, &nr) || nr.State != state.StorageError {
			t.Fatalf("one disk has no copy: %v", err)
		}
		w.sys = append(w.sys, sdc)
		w.table += "40 1 8:16 / /var/lib/docker/volumes/" + name1 + "/_data rw - ext4 /dev/sdb rw\n"
		w.advance(freshFor)
		refused(t, w)
		w.m.tick(ctx, true)
		if f := w.m.Report(ctx).Found; !slices.ContainsFunc(f, func(f state.FoundStorage) bool { return f.Name == "sdc" && f.Blocked == state.BlockDuplicate }) {
			t.Fatalf("%+v", f)
		}
	})
	t.Run("mounted by somebody", func(t *testing.T) {
		w := setup(t)
		w.sys = append(w.sys, sdc)
		w.table += "40 1 8:32 / /mnt/copy rw - ext4 /dev/sdc rw\n"
		w.disks["/mnt/copy"] = newDisk("8:32", "ext4", uuid1)
		w.advance(freshFor)
		refused(t, w)
	})
	t.Run("a disk that can't be read", func(t *testing.T) {
		w := setup(t)
		w.identities(map[string]*storagevol.Identity{"sdb": ext()})
		w.sys = append(w.sys, sdc)
		w.advance(freshFor)
		if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil {
			t.Fatal(err)
		}
	})
	t.Run("undeclared", func(t *testing.T) {
		w := newWorld(t)
		w.sys = []hostmounts.Disk{sdb, sdc, {Name: "sdd", Device: "8:48", SizeBytes: 1 << 40}}
		w.identities(map[string]*storagevol.Identity{"sdb": ext(), "sdc": ext(), "sdd": {Filesystem: "ext4", UUID: uuid2}})
		w.declare(nil)
		w.m.tick(ctx, true)
		for _, f := range w.m.Report(ctx).Found {
			if (f.Blocked == state.BlockDuplicate) != (f.Name != "sdd") {
				t.Errorf("%+v", f)
			}
		}
	})
}

// The disks of one btrfs share its UUID and are no copies of each other.
func TestCopied(t *testing.T) {
	c := func(dev, fs, member string, mounted bool) candidate {
		return candidate{dev: state.DeviceNumber(dev), uuid: uuid1, fs: state.FilesystemType(fs), member: member, mounted: mounted}
	}
	other := c("8:9", "ext4", "", false)
	other.uuid = uuid2
	for name, tc := range map[string]struct {
		all  []candidate
		want []state.DeviceNumber
	}{
		"one":                {[]candidate{c("8:1", "ext4", "", false), other}, nil},
		"two ext4":           {[]candidate{c("8:1", "ext4", "", false), c("8:2", "ext4", "", false)}, []state.DeviceNumber{"8:1", "8:2"}},
		"one, seen twice":    {[]candidate{c("8:1", "xfs", "", false), c("8:1", "xfs", "", false)}, nil},
		"btrfs of two":       {[]candidate{c("8:1", "btrfs", "a", false), c("8:2", "btrfs", "b", false)}, nil},
		"btrfs in use":       {[]candidate{c("8:1", "btrfs", "", true), c("8:2", "btrfs", "", true)}, nil},
		"copied btrfs":       {[]candidate{c("8:1", "btrfs", "a", false), c("8:2", "btrfs", "a", false)}, []state.DeviceNumber{"8:1", "8:2"}},
		"copy of one in use": {[]candidate{c("8:1", "btrfs", "", true), c("8:2", "btrfs", "a", false)}, []state.DeviceNumber{"8:2"}},
	} {
		got := copied(tc.all)
		if len(got) != len(tc.want) {
			t.Errorf("%s: %v", name, got)
		}
		for _, d := range tc.want {
			if !got[d] {
				t.Errorf("%s: %v", name, got)
			}
		}
	}
}

// Releasing a storage takes Docker's entries away, also behind a container
// that is only stopped, and never a file or the marker.
func TestReleaseOfAStorage(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	w.d.AddImage("img")
	d := w.attach(diskSpec(sto1), true)
	w.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["data"] = "x"
	own := docker.VolumeCreate{Name: name2, Labels: Labels(server, "", vol2, svc1, env1)}
	if err := w.d.CreateVolume(ctx, own); err != nil {
		t.Fatal(err)
	}
	id, err := w.d.CreateContainer(ctx, workload(name1))
	if err != nil {
		t.Fatal(err)
	}
	files := d.files[storagevol.MarkerFile]
	has := func(name string) bool {
		vols, _ := w.d.ListVolumes(ctx)
		return slices.ContainsFunc(vols, func(v docker.Volume) bool { return v.Name == name })
	}
	w.m.tick(ctx, true)
	if !has(name1) {
		t.Fatal("a declared storage lost its volume")
	}
	w.declare(nil)
	w.m.tick(ctx, true)
	if !has(name1) || !w.m.leaving {
		t.Fatal("removed below a container")
	}
	if err := w.d.RemoveContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	w.m.tick(ctx, false) // nothing on the server changed for it
	if has(name1) || w.m.leaving {
		t.Fatal("still there")
	}
	if !has(name2) {
		t.Fatal("a volume on Docker's own disk is its data")
	}
	if d.folders[name1]["data"] != "x" || d.files[storagevol.MarkerFile] != files {
		t.Fatal("the disk was changed")
	}
	// Cancelled: it comes back as it was.
	w.declare([]state.StorageSpec{diskSpec(sto1)}, volumeSpec(name1, sto1))
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := w.m.Ready(ctx, volumeSpec(name1, sto1)); err != nil {
		t.Fatal(err)
	}
}

// ---- one volume on several servers ----

func TestWorkNeedsEveryServerOff(t *testing.T) {
	ctx := context.Background()
	claim := func(mode state.ClaimMode, epoch int64) state.StorageFileClaim {
		return state.StorageFileClaim{Volume: vol1, Name: name1, Mode: mode, Epoch: epoch}
	}
	mine := claimed(name1, vol1, state.ClaimShared, 2, "", false)
	after := claimed(name1, vol1, state.ClaimExclusive, 3, server2, false)
	for name, c := range map[string]struct {
		mine   state.VolumeSpec
		change func(t *testing.T, w *world, d *disk)
		free   bool
	}{
		"nobody else":  {mine, func(*testing.T, *world, *disk) {}, true},
		"shared claim": {mine, func(t *testing.T, _ *world, d *disk) { d.putFile(t, server2, claim(state.ClaimShared, 2)) }, false},
		"older claim":  {mine, func(t *testing.T, _ *world, d *disk) { d.putFile(t, server2, claim(state.ClaimExclusive, 1)) }, false},
		"another volume": {mine, func(t *testing.T, _ *world, d *disk) {
			d.putFile(t, server2, state.StorageFileClaim{Volume: vol2, Name: name2, Mode: state.ClaimShared, Epoch: 1})
		}, true},
		"unreadable file": {mine, func(_ *testing.T, _ *world, d *disk) { d.put(names.StorageServerFile(server2), "{") }, false},
		"gone server": {mine, func(t *testing.T, w *world, d *disk) {
			d.putFile(t, server2, claim(state.ClaimShared, 2))
			w.ns.GoneServers = []state.ServerID{server2}
		}, true},
		"taken over": {after, func(t *testing.T, _ *world, d *disk) { d.putFile(t, server2, claim(state.ClaimExclusive, 2)) }, true},
	} {
		t.Run(name, func(t *testing.T) {
			a, _, d := twoServers(t)
			a.declare([]state.StorageSpec{shareSpec()}, c.mine)
			if err := a.m.EnsureVolume(ctx, sto1, name1, a.labels()); err != nil {
				t.Fatal(err)
			}
			d.folders[name1]["f"] = "x"
			c.change(t, a, d)
			vol := docker.Volume{Name: name1, Labels: a.labels()}
			if err := a.m.AtRest(ctx, vol); (err == nil) != c.free || err != nil && !errors.Is(err, ErrUsedElsewhere) {
				t.Errorf("at rest: %v", err)
			}
			err := a.m.sourceFree(ctx, &state.VolumeCopySpec{Volume: vol1, Pass: state.CopyFinal, Source: state.VolumeLocation{Name: name1, Storage: sto1}})
			var r *copyRefusal
			if (err == nil) != c.free || err != nil && (!errors.As(err, &r) || r.r != state.CopySourceInUse) {
				t.Errorf("final copy: %v", err)
			}
			if err := a.m.EmptyVolume(ctx, vol); (err == nil) != c.free || (len(d.folders[name1]) == 0) != c.free {
				t.Errorf("emptying: %v, %v", err, d.folders)
			}
			if c.mine.Claim.TakeoverFrom != "" {
				return
			}
			d.folders[name1]["f"] = "x"
			gone := a.ns.GoneServers
			a.declare([]state.StorageSpec{shareSpec()})
			a.ns.GoneServers = gone
			out, msg := a.m.Delete(ctx, state.VolumeDeletion{ID: vol1, Name: name1, Service: svc1, Environment: env1, Storage: sto1})
			if want := map[bool]state.VolumeDeletionOutcome{true: state.VolumeDeleted, false: state.VolumeRefused}[c.free]; out != want || (len(d.folders[name1]) == 0) != c.free {
				t.Errorf("deletion: %s %s, %v", out, msg, d.folders)
			}
		})
	}
}

// On and off without a restart; the second server waits until the first
// one's claim says "shared", and the first until the second one is gone.
func TestTurningSharedUseOnAndOff(t *testing.T) {
	ctx := context.Background()
	a, b, d := twoServers(t)
	stos := []state.StorageSpec{shareSpec()}
	alone := claimed(name1, vol1, state.ClaimExclusive, 1, "", false)
	a.declare(stos, alone)
	if err := a.m.EnsureVolume(ctx, sto1, name1, a.labels()); err != nil {
		t.Fatal(err)
	}
	if err := a.m.Ready(ctx, alone); err != nil {
		t.Fatal(err)
	}
	id, err := a.d.CreateContainer(ctx, workload(name1))
	if err != nil {
		t.Fatal(err)
	}
	if err := a.d.StartContainer(ctx, id); err != nil {
		t.Fatal(err)
	}
	both := claimed(name1, vol1, state.ClaimShared, 2, "", false)
	b.declare(stos, both)
	if err := b.m.EnsureVolume(ctx, sto1, name1, b.labels()); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["f"] = "x"
	if err := b.m.Ready(ctx, both); err == nil {
		t.Fatal("early, and it starts")
	}
	a.declare(stos, both)
	a.m.settle(ctx, a.ns, shareSpec())
	if c := d.serverFile(t, server).Claims; len(c) != 1 || c[0].Mode != state.ClaimShared || c[0].Epoch != 2 {
		t.Fatalf("not changed in place: %+v", c)
	}
	if err := b.m.Ready(ctx, both); err != nil {
		t.Fatal(err)
	}
	if d.folders[name1]["f"] != "x" {
		t.Fatal("the second server changed the files")
	}
	off := claimed(name1, vol1, state.ClaimExclusive, 3, "", false)
	a.declare(stos, off)
	if err := a.m.Ready(ctx, off); err == nil {
		t.Fatal("alone while the other server still has a claim")
	}
	b.declare(stos)
	b.m.settle(ctx, b.ns, shareSpec())
	if err := a.m.Ready(ctx, off); err != nil {
		t.Fatal(err)
	}
	if c := d.serverFile(t, server).Claims; len(c) != 1 || c[0].Mode != state.ClaimExclusive || c[0].Epoch != 3 {
		t.Fatalf("%+v", c)
	}
}
