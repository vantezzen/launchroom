package storage

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostmounts"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func volumeSpec(name, storage string) state.VolumeSpec {
	return state.VolumeSpec{ID: vol1, Name: state.HostName(name), Service: svc1, Storage: state.StorageID(storage)}
}

func TestStates(t *testing.T) {
	spec := diskSpec(sto1)
	for name, c := range map[string]struct {
		change func(w *world, d *disk)
		want   state.StorageState
		code   state.WorkloadFailureCode
	}{
		"ready":            {func(*world, *disk) {}, state.StorageReady, ""},
		"missing":          {func(w *world, _ *disk) { clear(w.disks) }, state.StorageMissing, state.FailureStorageMissing},
		"no marker":        {func(_ *world, d *disk) { clear(d.files) }, state.StorageMismatch, state.FailureStorageMismatch},
		"broken marker":    {func(_ *world, d *disk) { d.files[storagevol.MarkerFile] = "{" }, state.StorageMismatch, state.FailureStorageMismatch},
		"other storage":    {func(_ *world, d *disk) { swap(d, sto1, sto2) }, state.StorageMismatch, state.FailureStorageMismatch},
		"other launchroom": {func(_ *world, d *disk) { swap(d, install, "ins_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8C") }, state.StorageMismatch, state.FailureStorageMismatch},
		"other filesystem": {func(_ *world, d *disk) { d.fs = "xfs" }, state.StorageMismatch, state.FailureStorageMismatch},
		"system disk":      {func(_ *world, d *disk) { d.dev = "8:1" }, state.StorageMismatch, state.FailureStorageMismatch},
		"read only":        {func(_ *world, d *disk) { d.readOnly = true }, state.StorageReadOnly, state.FailureStorageMissing},
		"broken marker, good previous": {func(_ *world, d *disk) {
			d.files[storagevol.MarkerPreviousFile], d.files[storagevol.MarkerFile] = d.files[storagevol.MarkerFile], "{"
		}, state.StorageReady, ""},
	} {
		t.Run(name, func(t *testing.T) {
			w := newWorld(t)
			v := volumeSpec(name1, sto1)
			w.declare([]state.StorageSpec{spec}, v)
			d := w.attach(spec, true)
			if g := w.m.Gate(w.ns, v); g == nil || g.State != "" {
				t.Fatalf("before the first check the gate must be closed: %v", g)
			}
			c.change(w, d)
			if got := w.m.Check(context.Background(), spec); got != c.want {
				t.Fatalf("state %s, want %s", got, c.want)
			}
			g := w.m.Gate(w.ns, v)
			if (g == nil) != (c.code == "") || g != nil && g.Code != c.code {
				t.Fatalf("gate %v, want %q", g, c.code)
			}
			r := w.m.Report(context.Background())
			if len(r.Storages) != 1 || r.Storages[0].State != c.want {
				t.Fatalf("report %+v", r.Storages)
			}
		})
	}
}

func swap(d *disk, from, to string) {
	d.files[storagevol.MarkerFile] = strings.ReplaceAll(d.files[storagevol.MarkerFile], from, to)
}

func TestProbeTimeoutIsAnError(t *testing.T) {
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	w.attach(spec, true)
	w.hook = func(context.Context, storagevol.Helper) (storagevol.Line, error, bool) {
		return storagevol.Line{}, context.DeadlineExceeded, true
	}
	if got := w.m.Check(context.Background(), spec); got != state.StorageError {
		t.Fatalf("state %s", got)
	}
}

func TestMountGoneIsMissingWithoutAProbe(t *testing.T) {
	w := newWorld(t)
	spec := state.StorageSpec{ID: sto1, Installation: install, Kind: state.StorageMount, Filesystem: "nfs4", MountPoint: "/mnt/nas"}
	w.declare([]state.StorageSpec{spec})
	if got := w.m.Check(context.Background(), spec); got != state.StorageMissing || len(w.runs) != 0 {
		t.Fatalf("state %s, helpers %d", got, len(w.runs))
	}
}

func TestEnsureVolume(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	v := volumeSpec(name1, sto1)
	w.declare([]state.StorageSpec{spec}, v)
	d := w.attach(spec, true)
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if _, ok := d.folders[name1]; !ok || !strings.Contains(d.files[storagevol.MarkerFile], name1) {
		t.Fatalf("folder and marker missing: %+v", d)
	}
	got, err := docker.DeclaredVolume(ctx, w.d, w.ns, vol1)
	if err != nil || got.Options["device"] != device(spec) {
		t.Fatalf("volume %+v, %v", got, err)
	}
	if err := w.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}

	// The folder is lost while the disk is fine: never an empty one instead,
	// also after the Docker volume is gone.
	delete(d.folders, name1)
	w.advance(time.Minute)
	for range 2 {
		err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1))
		var nr *NotReadyError
		if !errors.As(err, &nr) || nr.Code != state.FailureStorageMismatch {
			t.Fatalf("err %v", err)
		}
		if _, ok := d.folders[name1]; ok {
			t.Fatal("the folder was created again")
		}
		_ = w.d.RemoveVolume(ctx, name1)
	}
	if err := w.m.Ready(ctx, v); err == nil {
		t.Fatal("ready without a folder")
	}
}

func TestEnsureVolumeRefusesAnUnknownFolderWithFiles(t *testing.T) {
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec}, volumeSpec(name1, sto1))
	d := w.attach(spec, true)
	d.folders[name1] = map[string]string{"data": "x"}
	if err := w.m.EnsureVolume(context.Background(), sto1, name1, labelsOf(sto1)); err == nil {
		t.Fatal("took over an unknown folder")
	}
	clear(d.folders[name1]) // what an interrupted create leaves
	if err := w.m.EnsureVolume(context.Background(), sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
}

func TestDelete(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	d := w.attach(spec, true)
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := w.m.EnsureVolume(ctx, sto1, name2, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["a"], d.folders[name2]["b"] = "1", "2"
	req := state.VolumeDeletion{ID: vol1, Name: name1, Service: svc1, Environment: env1, Storage: sto1}

	saved := w.disks
	w.disks = map[string]*disk{}
	if out, msg := w.m.Delete(ctx, req); out != state.VolumeRefused || !strings.Contains(msg, "isn't connected") {
		t.Fatalf("%s %s", out, msg)
	}
	w.disks = saved
	if out, msg := w.m.Delete(ctx, req); out != state.VolumeDeleted {
		t.Fatalf("%s %s", out, msg)
	}
	if len(d.folders[name1]) != 0 || len(d.folders[name2]) != 1 {
		t.Fatalf("wrong data deleted: %v", d.folders)
	}
	if strings.Contains(d.files[storagevol.MarkerFile], name1) || !strings.Contains(d.files[storagevol.MarkerFile], name2) {
		t.Fatalf("marker %s", d.files[storagevol.MarkerFile])
	}
	if out, _ := w.m.Delete(ctx, req); out != state.VolumeAbsent {
		t.Fatalf("second time: %s", out)
	}
	// A folder that came with the disk, without a Docker volume.
	_ = w.d.RemoveVolume(ctx, name2)
	req.Name = name2
	if out, msg := w.m.Delete(ctx, req); out != state.VolumeDeleted || len(d.folders[name2]) != 0 {
		t.Fatalf("%s %s", out, msg)
	}
	// One nobody knows is left alone.
	d.folders[name1]["x"] = "?"
	req.Name = name1
	if out, _ := w.m.Delete(ctx, req); out != state.VolumeRefused || len(d.folders[name1]) != 1 {
		t.Fatalf("unknown folder: %s", out)
	}
}

func TestThrowawayIsReusedAndEmptied(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	d := w.attach(spec, true)
	v, err := w.m.Throwaway(ctx, sto1, "verify")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := w.m.Throwaway(ctx, sto1, "verify"); err == nil {
		t.Fatal("two at once")
	}
	d.folders[v.Name]["left"] = "over"
	w.m.released(v.Name) // killed
	if v, err = w.m.Throwaway(ctx, sto1, "verify"); err != nil || len(d.folders[v.Name]) != 0 {
		t.Fatalf("%v %v", err, d.folders)
	}
	d.folders[v.Name]["more"] = "data"
	if err := w.m.RemoveThrowaway(ctx, v); err != nil || len(d.folders[v.Name]) != 0 {
		t.Fatalf("%v %v", err, d.folders)
	}
	if strings.Contains(d.files[storagevol.MarkerFile], v.Name) {
		t.Fatal("a throwaway is in the marker")
	}
	if err := w.m.RemoveThrowaway(ctx, docker.Volume{Name: name1, Labels: labelsOf(sto1)}); err == nil {
		t.Fatal("a service volume was accepted as a throwaway")
	}
	if r := w.m.Report(ctx); len(r.Storages) != 1 || len(r.Storages[0].Folders) != 0 {
		t.Fatalf("report %+v", r.Storages)
	}
}

// ---- copy ----

func copySpec(pass state.VolumeCopyPass) *state.VolumeCopySpec {
	return &state.VolumeCopySpec{
		Volume: vol1, Service: svc1, Environment: env1, Pass: pass,
		Source: state.VolumeLocation{Name: name1}, Target: state.VolumeLocation{Name: name2, Storage: sto1},
	}
}

func copyWorld(t *testing.T) (*world, *disk) {
	t.Helper()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec}, volumeSpec(name1, ""))
	d := w.attach(spec, true)
	if err := w.d.CreateVolume(context.Background(), docker.VolumeCreate{Name: name1, Labels: labelsOf("")}); err != nil {
		t.Fatal(err)
	}
	w.own[name1] = map[string]string{"a": "1", "b": "2"}
	return w, d
}

func discard(string, ...any) {}

func (w *world) lastFence(t *testing.T) time.Time {
	t.Helper()
	w.mu.Lock()
	defer w.mu.Unlock()
	for i := len(w.runs) - 1; i >= 0; i-- {
		if w.runs[i].Command.Verb == storagevol.VerbCopy {
			return w.runs[i].Command.Fence
		}
	}
	t.Fatal("no copy ran")
	return time.Time{}
}

func TestCopyMovesAVolumeAndItsFence(t *testing.T) {
	ctx := context.Background()
	w, d := copyWorld(t)
	first := w.now
	if _, err := w.m.Copy(ctx, copySpec(state.CopyLive), discard, nil); err != nil {
		t.Fatal(err)
	}
	if !w.lastFence(t).IsZero() {
		t.Fatal("the first pass can't have a fence")
	}
	// The next pass is interrupted: the fence stays at the first one's start.
	w.advance(time.Hour)
	w.hook = func(_ context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		if h.Command.Verb != storagevol.VerbCopy {
			return storagevol.Line{}, nil, false
		}
		return storagevol.Line{}, errors.New("killed"), true
	}
	if _, err := w.m.Copy(ctx, copySpec(state.CopyLive), discard, nil); err == nil {
		t.Fatal("no error")
	}
	w.hook = nil
	w.advance(time.Hour)
	third := w.now
	if _, err := w.m.Copy(ctx, copySpec(state.CopyLive), discard, nil); err != nil {
		t.Fatal(err)
	}
	if got := w.lastFence(t); !got.Equal(first) {
		t.Fatalf("fence %s, want the first pass's start %s", got, first)
	}
	w.own[name1]["c"] = "3"
	w.advance(time.Hour)
	res, err := w.m.Copy(ctx, copySpec(state.CopyFinal), discard, nil)
	if err != nil || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	if got := w.lastFence(t); !got.Equal(third) {
		t.Fatalf("fence %s, want the completed pass's start %s", got, third)
	}
	if len(d.folders[name2]) != 3 || len(w.own[name1]) != 3 {
		t.Fatalf("target %v, source %v", d.folders[name2], w.own[name1])
	}
}

func TestCopyComparesContentWhenTheClockCantBeTrusted(t *testing.T) {
	for name, change := range map[string]func(w *world){
		"clock set":  func(w *world) { w.wall.Offset += 5 * time.Second },
		"reboot":     func(w *world) { w.wall.Boot = "boot-2" },
		"fence lost": func(w *world) { _ = os.Remove(w.dir() + "/" + fencesFile) },
	} {
		t.Run(name, func(t *testing.T) {
			w, _ := copyWorld(t)
			if _, err := w.m.Copy(context.Background(), copySpec(state.CopyLive), discard, nil); err != nil {
				t.Fatal(err)
			}
			change(w)
			if _, err := w.m.Copy(context.Background(), copySpec(state.CopyLive), discard, nil); err != nil {
				t.Fatal(err)
			}
			if got := w.lastFence(t); !got.IsZero() {
				t.Fatalf("fence %s", got)
			}
		})
	}
}

func TestCopyRefusals(t *testing.T) {
	spec := diskSpec(sto1)
	for name, c := range map[string]struct {
		pass   state.VolumeCopyPass
		change func(t *testing.T, w *world)
		want   state.VolumeCopyRefusal
	}{
		"storage missing": {state.CopyLive, func(_ *testing.T, w *world) { clear(w.disks) }, state.CopyStorageMissing},
		"source elsewhere": {state.CopyLive, func(_ *testing.T, w *world) {
			w.declare([]state.StorageSpec{spec}, volumeSpec("lr-v_aaaaaaaaaaaaaaaa", ""))
		}, state.CopySourceNotDeclared},
		"target declared": {state.CopyLive, func(_ *testing.T, w *world) { w.declare([]state.StorageSpec{spec}, volumeSpec(name2, sto1)) }, state.CopyTargetDeclared},
		"source in use": {state.CopyFinal, func(t *testing.T, w *world) {
			w.d.AddImage("img")
			cc := workload(name1)
			if _, err := w.d.CreateContainer(context.Background(), cc); err != nil {
				t.Fatal(err)
			}
		}, state.CopySourceInUse},
		"declared while copying": {state.CopyFinal, func(_ *testing.T, w *world) {
			w.hook = func(ctx context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
				if h.Command.Verb != storagevol.VerbCopy {
					return storagevol.Line{}, nil, false
				}
				w.declare([]state.StorageSpec{spec}, volumeSpec(name2, sto1))
				<-ctx.Done()
				return storagevol.Line{}, ctx.Err(), true
			}
		}, state.CopyTargetDeclared},
	} {
		t.Run(name, func(t *testing.T) {
			w, _ := copyWorld(t)
			c.change(t, w)
			res, err := w.m.Copy(context.Background(), copySpec(c.pass), discard, nil)
			if err == nil || res == nil || res.Refusal != c.want || res.Verified {
				t.Fatalf("%+v %v, want %s", res, err, c.want)
			}
			if len(w.own[name1]) != 2 {
				t.Fatal("the source changed")
			}
		})
	}
}

// ---- setup ----

func TestSetupCreateAdoptAndRefusals(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	d := w.attach(spec, false)
	res, err := w.m.Setup(ctx, &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate})
	if err != nil || res.Marker == nil || res.TotalMB == nil {
		t.Fatalf("%+v %v", res, err)
	}
	// Repeated by the dashboard: the same answer.
	if res, err = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate}); err != nil {
		t.Fatalf("%+v %v", res, err)
	}
	d.folders[name1] = map[string]string{"data": "x"}
	other := spec
	other.ID = sto2
	res, err = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: other, Action: state.StorageCreate})
	if err == nil || res.Refusal != state.SetupMarkerExists || res.Marker == nil || res.Marker.Storage != sto1 {
		t.Fatalf("%+v %v", res, err)
	}
	wrong := &state.StorageMarkerRef{Storage: sto2, Installation: install}
	if res, _ = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: other, Action: state.StorageAdopt, Expect: wrong}); res.Refusal != state.SetupMarkerMismatch {
		t.Fatalf("%+v", res)
	}
	right := &state.StorageMarkerRef{Storage: sto1, Installation: install}
	if res, err = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: other, Action: state.StorageAdopt, Expect: right}); err != nil || res.Marker.Storage != sto2 {
		t.Fatalf("%+v %v", res, err)
	}
	if d.folders[name1]["data"] != "x" {
		t.Fatal("adopting lost data")
	}

	clear(d.files)
	if res, _ = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate}); res.Refusal != state.SetupFolderExists {
		t.Fatalf("%+v", res)
	}
	clear(w.disks)
	if res, _ = w.m.Setup(ctx, &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate}); res.Refusal != state.SetupMissing {
		t.Fatalf("%+v", res)
	}
	if vols, _ := w.d.ListVolumes(ctx); len(vols) != 1 || vols[0].Name != names.StorageVolume(sto2) {
		t.Fatalf("volumes left behind: %+v", vols)
	}
}

func TestInterruptedFormat(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.sys = []hostmounts.Disk{{Name: "sdb", Device: "8:16", SizeBytes: 1 << 30, Serial: "s1"}}
	task := &state.StorageSetupSpec{Storage: spec, Action: state.StorageFormat, Disk: &state.StorageDevice{Device: "8:16", SizeBytes: 1 << 30, Serial: "s1"}}
	answer, fail := &storagevol.Format{Refusal: state.SetupNotBlank}, error(nil)
	w.hook = func(_ context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		return storagevol.Line{Format: answer}, fail, h.Command.Verb == storagevol.VerbFormat
	}
	if res, _ := w.m.Setup(ctx, task); res == nil || res.Refusal != state.SetupNotBlank {
		t.Fatalf("somebody else's data: %+v", res)
	}
	fail = fmt.Errorf("create: %w: no", docker.ErrGuardRefused)
	if res, err := w.m.Setup(ctx, task); res != nil || err == nil || strings.Contains(err.Error(), "dockerd-guard") {
		t.Fatalf("refused by the guard: %+v %v", res, err)
	}
	fail = nil
	if res, _ := w.m.Setup(ctx, task); res == nil || res.Refusal != state.SetupNotBlank {
		t.Fatalf("a refused format counts as started: %+v", res)
	}
	fail = errors.New("killed")
	if res, err := w.m.Setup(ctx, task); res != nil || err == nil {
		t.Fatalf("%+v %v", res, err)
	}
	fail = nil
	for range 2 {
		if res, _ := w.m.Setup(ctx, task); res == nil || res.Refusal != state.SetupInterrupted {
			t.Fatalf("our own rest: %+v", res)
		}
	}
	task.Disk.Serial = "s2"
	if res, _ := w.m.Setup(ctx, task); res == nil || res.Refusal != state.SetupChanged {
		t.Fatalf("another disk: %+v", res)
	}
}

// A formatted disk the server still has isn't reported as gone.
func TestSetupNotThere(t *testing.T) {
	w := newWorld(t)
	task := &state.StorageSetupSpec{Storage: diskSpec(sto1), Action: state.StorageFormat, Disk: &state.StorageDevice{Device: "8:16", SizeBytes: 1 << 30, Serial: "s1"}}
	var gone *setupRefusal
	if err := w.m.notThere(task); !errors.As(err, &gone) || gone.r != state.SetupMissing {
		t.Fatalf("a pulled disk: %v", err)
	}
	w.sys = []hostmounts.Disk{{Name: "sdb", Device: "8:16", SizeBytes: 1 << 30, Serial: "s1"}}
	if err := w.m.notThere(task); err == nil || errors.As(err, &gone) {
		t.Fatalf("a disk that is still connected: %v", err)
	}
}

// ---- found ----

func TestFound(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	yes := true
	w.sys = []hostmounts.Disk{
		{Name: "sda", Device: "8:0", SizeBytes: 1 << 40, Partitions: []hostmounts.Disk{{Name: "sda1", Parent: "sda", Device: "8:1", SizeBytes: 1 << 40}}},
		{Name: "sdb", Device: "8:16", SizeBytes: 1 << 40},
		{Name: "sdc", Device: "8:32", SizeBytes: 1 << 40, Temporary: &yes},
		{Name: "sdd", Device: "8:48", SizeBytes: 1 << 40},
		{Name: "sde", Device: "8:64", SizeBytes: 1 << 40},
		{Name: "loop0", Device: "7:0", SizeBytes: 1 << 40},
	}
	w.table = rootMount + "30 1 8:48 / /mnt/data rw - ext4 /dev/sdd rw\n31 1 0:50 / /mnt/nas rw - nfs4 10.0.0.2:/vol rw\n32 1 0:51 / /home/x rw - nfs4 10.0.0.3:/vol rw\n"
	w.disks["/mnt/data"] = newDisk("8:48", "ext4", "22222222-2222-3333-4444-555555555555")
	w.disks["/mnt/nas"] = newDisk("0:50", "nfs4", "")
	identified := 0
	w.hook = func(_ context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		if h.Command.Verb != storagevol.VerbIdentify {
			return storagevol.Line{}, nil, false
		}
		identified++
		if h.HostDevice == "/dev/sde" {
			return storagevol.Line{Identity: &storagevol.Identity{Filesystem: "xfs", UUID: uuid1, Label: "old"}}, nil, true
		}
		return storagevol.Line{Identity: &storagevol.Identity{}}, nil, true
	}
	w.declare(nil)
	w.m.tick(ctx, true)
	w.m.tick(ctx, false)
	got := map[string]state.FoundStorage{}
	for _, f := range w.m.Report(ctx).Found {
		got[string(f.Name)+string(f.Device)] = f
	}
	if len(got) != 7 || identified != 2 {
		t.Fatalf("found %d, identified %d: %+v", len(got), identified, got)
	}
	for key, want := range map[string]state.StorageBlock{
		"sda8:0": state.BlockSystem, "sdb8:16": "", "sdc8:32": state.BlockTemporary, "sdd8:48": "", "sde8:64": "", "0:50": "", "0:51": state.BlockMountPath,
	} {
		if f, ok := got[key]; !ok || f.Blocked != want {
			t.Errorf("%s: %+v", key, f)
		}
	}
	if f := got["sde8:64"]; f.Label != "old" || f.UUID != uuid1 {
		t.Errorf("identify: %+v", f)
	}
	if f := got["sdd8:48"]; f.Kind != state.StorageDisk || f.UUID == "" || f.MountPoint != "/mnt/data" {
		t.Errorf("mounted disk: %+v", f)
	}
	if f := got["0:50"]; f.Kind != state.StorageMount || f.Source != "10.0.0.2:/vol" || f.Sharing != state.SharingShared {
		t.Errorf("share: %+v", f)
	}
	if vols, _ := w.d.ListVolumes(ctx); len(vols) != 0 {
		t.Errorf("volumes left behind: %+v", vols)
	}
	// Once declared it isn't offered any more, and its whole volume goes
	// when it leaves the desired state.
	spec := diskSpec(sto1)
	spec.Filesystem = "xfs"
	w.declare([]state.StorageSpec{spec})
	d := w.attach(spec, true)
	d.dev = "8:64"
	w.m.tick(ctx, true)
	for _, f := range w.m.Report(ctx).Found {
		if f.Name == "sde" {
			t.Error("a declared storage is offered")
		}
	}
	w.declare(nil)
	w.advance(time.Hour)
	w.m.tick(ctx, true)
	if vols, _ := w.d.ListVolumes(ctx); len(vols) != 0 {
		t.Errorf("volumes of a storage that left: %+v", vols)
	}
}

func TestSizes(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec}, volumeSpec(name1, sto1))
	d := w.attach(spec, true)
	for _, n := range []string{name1, name2} {
		if err := w.m.EnsureVolume(ctx, sto1, n, labelsOf(sto1)); err != nil {
			t.Fatal(err)
		}
	}
	d.folders[name1]["a"], d.folders[name2]["a"], d.folders[name2]["b"] = "", "", ""
	w.m.measureDue(ctx, spec)
	u := w.m.Usage()
	if len(u) != 2 || u[0].Name != "" || u[0].SizeMB != 1 || u[1].Name != name2 || u[1].SizeMB != 2 || u[1].Retired {
		t.Fatalf("%+v", u)
	}
	n := len(w.runs)
	w.m.measureDue(ctx, spec)
	if len(w.runs) != n {
		t.Fatal("measured again at once")
	}
}

func TestUnavailable(t *testing.T) {
	ok := Facts{OSType: "linux", Version: "26.0.0", MountTable: true}
	for want, f := range map[state.StorageUnavailable]Facts{
		"":                           ok,
		state.StorageDockerVersion:   {OSType: "linux", Version: "25.0.5", MountTable: true},
		state.StorageNoMountTable:    {OSType: "linux", Version: "29.1.0"},
		state.StorageUnsupportedHost: {OSType: "linux", Version: "29.1.0", MountTable: true, Rootless: true},
	} {
		if got := Unavailable(f); got != want {
			t.Errorf("%+v: %q, want %q", f, got, want)
		}
	}
	if Unavailable(Facts{OSType: "linux", MountTable: true}) != state.StorageDockerVersion {
		t.Error("an unknown version must not pass")
	}
}

// A volume that is written to may have no other container, so a measurement
// gives way to a deletion and doesn't start during one.
func TestWritersEndAMeasurement(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	d := w.attach(spec, true)
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["a"] = ""
	started, ended := make(chan struct{}), make(chan struct{})
	var during error
	w.hook = func(ctx context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		switch h.Command.Verb {
		case storagevol.VerbMeasure:
			close(started)
			<-ctx.Done()
			close(ended)
			return storagevol.Line{}, ctx.Err(), true
		case storagevol.VerbEmpty:
			select {
			case <-ended:
			default:
				t.Error("emptied during the measurement")
			}
			v, _, _ := w.m.volume(ctx, name1)
			_, during = w.m.MeasureVolume(ctx, v)
		}
		return storagevol.Line{}, nil, false
	}
	go w.m.measureDue(ctx, spec)
	<-started
	del := state.VolumeDeletion{ID: vol1, Name: name1, Service: svc1, Environment: env1, Storage: sto1}
	if out, msg := w.m.Delete(ctx, del); out != state.VolumeDeleted {
		t.Fatalf("%s %s", out, msg)
	}
	if !errors.Is(during, errBeingWritten) {
		t.Errorf("measured while it was emptied: %v", during)
	}
}

// The dashboard cancels a copy and asks for the deletion of its target at
// once: nothing is deleted while the helper writes, and a copy that comes
// late doesn't make the target again.
func TestDeletionOfACancelledCopysTarget(t *testing.T) {
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.attach(spec, true)
	vol := state.VolumeSpec{ID: vol1, Name: name1, Service: svc1}
	w.declare([]state.StorageSpec{spec}, vol)
	if err := w.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: name1, Labels: labelsOf("")}); err != nil {
		t.Fatal(err)
	}
	cs := &state.VolumeCopySpec{
		Volume: vol1, Service: svc1, Environment: env1, Pass: state.CopyLive,
		Source: state.VolumeLocation{Name: name1}, Target: state.VolumeLocation{Name: name2, Storage: sto1},
	}
	started := make(chan struct{})
	var writing atomic.Bool
	w.hook = func(ctx context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		switch h.Command.Verb {
		case storagevol.VerbCopy:
			writing.Store(true)
			close(started)
			<-ctx.Done()
			time.Sleep(300 * time.Millisecond) // until its container is gone
			f, _ := w.files(context.WithoutCancel(ctx), h.Target)
			f["late"] = "x"
			writing.Store(false)
			return storagevol.Line{}, ctx.Err(), true
		case storagevol.VerbEmpty:
			if writing.Load() {
				t.Error("emptied while the copy still writes")
			}
		}
		return storagevol.Line{}, nil, false
	}
	cctx, cancel := context.WithCancel(t.Context())
	ended := make(chan error, 1)
	go func() { _, err := w.m.Copy(cctx, cs, func(string, ...any) {}, nil); ended <- err }()
	<-started
	if !w.m.Working(name2) {
		t.Error("the target isn't marked as being written")
	}
	go func() { time.Sleep(100 * time.Millisecond); cancel() }()
	del := state.VolumeDeletion{ID: vol1, Name: name2, Service: svc1, Environment: env1, Storage: sto1, Copy: true}
	if out, msg := w.m.Delete(t.Context(), del); out != state.VolumeDeleted {
		t.Fatalf("%s %s", out, msg)
	}
	if err := <-ended; err == nil {
		t.Error("the copy wasn't cancelled")
	}
	w.mu.Lock()
	left := w.disks[device(spec)].folders[name2]
	w.mu.Unlock()
	if len(left) != 0 {
		t.Errorf("left on the disk: %v", left)
	}
	if res, err := w.m.Copy(t.Context(), cs, func(string, ...any) {}, nil); err == nil || res.Refusal == "" {
		t.Errorf("a late copy ran: %+v %v", res, err)
	}
	if _, ok, _ := w.m.volume(t.Context(), name2); ok {
		t.Error("the target exists again")
	}
}

func TestStatusFile(t *testing.T) {
	w := newWorld(t)
	if _, ok, err := ReadStatus(w.dir()); ok || err != nil {
		t.Fatalf("%v %v", ok, err)
	}
	saved, at := w.m.writeStatus("", time.Time{})
	if _, ok, _ := ReadStatus(w.dir()); ok {
		t.Fatal("a file without any storage")
	}
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	d := w.attach(spec, true)
	read := func(want state.StorageState) {
		t.Helper()
		w.m.Check(t.Context(), spec)
		saved, at = w.m.writeStatus(saved, at)
		s, ok, err := ReadStatus(w.dir())
		if err != nil || !ok || len(s.Storages) != 1 || s.Storages[0].State != want || !s.At.Equal(w.now) {
			t.Fatalf("%+v %v %v", s, ok, err)
		}
	}
	read(state.StorageReady)
	d.readOnly = true
	read(state.StorageReadOnly)
	w.advance(2 * statusEvery) // unchanged, but the doctor needs to see it is looked at
	read(state.StorageReadOnly)
}

func TestTaskHandlers(t *testing.T) {
	w := newWorld(t)
	spec := diskSpec(sto1)
	w.declare([]state.StorageSpec{spec})
	w.attach(spec, true)
	called := false
	h := w.m.ServerTest(func(context.Context, state.Task) (state.TaskResults, error) {
		called = true
		return state.TaskResults{}, nil
	})
	if _, err := h(t.Context(), state.Task{Spec: &state.ServerTestSpec{}}); err != nil || !called {
		t.Fatalf("the test of the server itself: %v", err)
	}
	res, err := h(t.Context(), state.Task{Spec: &state.ServerTestSpec{Storage: sto1}})
	if err != nil || res.ServerTest == nil || res.ServerTest.Disk == nil {
		t.Fatalf("%+v %v", res, err)
	}
	var none *Manager
	if _, err := none.ServerTest(nil)(t.Context(), state.Task{Spec: &state.ServerTestSpec{Storage: sto1}}); err == nil {
		t.Fatal("measured without storages")
	}
	if _, err := w.m.SetupTask(t.Context(), state.Task{Spec: &state.ServerTestSpec{}}); err == nil {
		t.Fatal("wrong spec accepted")
	}
}

// A fake server sees the disks of the machine it runs on: only loop disks
// with their file directly in its own folder count.
func TestLoopIn(t *testing.T) {
	root := t.TempDir()
	for name, file := range map[string]string{"loop0": "/data/dev-disks/server-1/1.img", "loop1": "/data/dev-disks/server-2/1.img", "loop2": "", "vda": ""} {
		dir := filepath.Join(root, "block", name, "loop")
		if err := os.MkdirAll(dir, 0o750); err != nil {
			t.Fatal(err)
		}
		if file != "" {
			if err := os.WriteFile(filepath.Join(dir, "backing_file"), []byte(file+"\n"), 0o600); err != nil {
				t.Fatal(err)
			}
		}
		if got := loopIn(root, name, "/data/dev-disks/server-1"); got != (name == "loop0") {
			t.Errorf("%s: %v", name, got)
		}
	}
}

// A disk that couldn't be checked is not a missing disk.
func TestCopySaysWhyAStorageIsntUsable(t *testing.T) {
	w, _ := copyWorld(t)
	w.hook = func(context.Context, storagevol.Helper) (storagevol.Line, error, bool) {
		return storagevol.Line{}, errors.New("the tools can't be downloaded"), true
	}
	res, err := w.m.Copy(context.Background(), copySpec(state.CopyLive), discard, nil)
	if err == nil || !strings.Contains(err.Error(), "the tools can't be downloaded") || res != nil && res.Refusal != "" {
		t.Fatalf("%+v %v", res, err)
	}
}

// btrfs has a device number per mount: the disk is found through its UUID.
func TestFoundBtrfs(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	own := &hostmounts.Btrfs{UUID: uuid1, Devices: []string{"sdb"}}
	theirs := &hostmounts.Btrfs{UUID: "22222222-2222-3333-4444-555555555555", Devices: []string{"sdc", "sdd"}}
	w.sys = []hostmounts.Disk{
		{Name: "sdb", Device: "8:16", SizeBytes: 1 << 40, Btrfs: own},
		{Name: "sdc", Device: "8:32", SizeBytes: 1 << 40, Btrfs: theirs},
		{Name: "sdd", Device: "8:48", SizeBytes: 1 << 40, Btrfs: theirs},
	}
	w.table = rootMount + "30 1 0:60 / /mnt/data rw - btrfs /dev/sdd rw\n"
	w.disks["/mnt/data"] = newDisk("0:60", "btrfs", theirs.UUID)
	spec := diskSpec(sto1)
	spec.Filesystem = "btrfs"
	w.declare([]state.StorageSpec{spec})
	w.attach(spec, true).dev = "0:61"
	w.m.tick(ctx, true)
	found := w.m.Report(ctx).Found
	if len(found) != 2 {
		t.Fatalf("%+v", found)
	}
	for _, f := range found {
		switch f.Name {
		case "sdc":
			if f.Blocked != "" || f.MountPoint != "/mnt/data" || f.Kind != state.StorageDisk || f.UUID != theirs.UUID {
				t.Errorf("%+v", f)
			}
		case "sdd":
			if f.Blocked != state.BlockInUse {
				t.Errorf("%+v", f)
			}
		default:
			t.Errorf("%+v", f)
		}
	}
}

func TestSameFilesystem(t *testing.T) {
	p := func(dev, uuid string) *storagevol.Probe {
		return &storagevol.Probe{Device: state.DeviceNumber(dev), UUID: state.FilesystemUUID(uuid)}
	}
	for i, c := range []struct {
		kind state.StorageKind
		a, b *storagevol.Probe
		want bool
	}{
		{state.StorageDisk, p("8:1", "a"), p("8:1", "a"), true},
		{state.StorageDisk, p("8:1", "a"), p("8:2", "a"), false},
		{state.StorageDisk, p("0:50", "a"), p("0:51", "a"), true},
		{state.StorageDisk, p("0:50", "a"), p("0:51", "b"), false},
		{state.StorageDisk, p("0:50", ""), p("0:51", ""), false},
		{state.StorageMount, p("0:50", "a"), p("0:51", "a"), false},
	} {
		if got := sameFilesystem(c.kind, c.a, c.b); got != c.want {
			t.Errorf("%d: %v", i, got)
		}
	}
}
