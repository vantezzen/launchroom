package reconcile

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const (
	stoID    = state.StorageID("sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A")
	copyName = state.HostName("lr-v_cccccccccccccccc")
)

// fakeStorages is a server's storages with one switch: down.
type fakeStorages struct {
	mu       sync.Mutex
	d        docker.Client
	spec     *state.StorageSpec
	down     *storage.NotReadyError
	deleted  []state.HostName
	outdated map[string]bool
	taken    []storage.Taken
}

func (f *fakeStorages) set(e *storage.NotReadyError) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.down = e
}

func (f *fakeStorages) Gate(*state.NodeState, state.VolumeSpec) *storage.NotReadyError {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.down
}

func (f *fakeStorages) Ready(context.Context, state.VolumeSpec) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.down != nil {
		return f.down
	}
	return nil
}

func (f *fakeStorages) EnsureVolume(ctx context.Context, _ state.StorageID, name string, labels map[string]string) error {
	return f.d.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels, Options: storagevol.ShapeOf(f.spec).Options()})
}

func (*fakeStorages) Working(string) bool { return false }

func (f *fakeStorages) Outdated(v docker.Volume) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.outdated[v.Name]
}

func (f *fakeStorages) TakenOver(*state.NodeState, []docker.Volume) []storage.Taken {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.taken
}

func (f *fakeStorages) Delete(ctx context.Context, d state.VolumeDeletion) (state.VolumeDeletionOutcome, string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.down != nil {
		return state.VolumeRefused, f.down.Message
	}
	f.deleted = append(f.deleted, d.Name)
	if err := f.d.RemoveVolume(ctx, string(d.Name)); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return state.VolumeDeleteFailed, err.Error()
	}
	return state.VolumeDeleted, ""
}

var missing = &storage.NotReadyError{Storage: stoID, State: state.StorageMissing, Code: state.FailureStorageMissing, Message: "waiting for its disk"}

// onStorage is a workload with its volume on a storage.
func onStorage(t *testing.T, kind state.StorageKind, restart state.RestartPolicy) (*harness, *fakeStorages, *state.NodeState, state.WorkloadSpec) {
	t.Helper()
	h := newHarness(t)
	h.d.AddImage(string(imgA))
	spec := &state.StorageSpec{ID: stoID, Installation: "ins_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z", Kind: kind, Filesystem: "ext4"}
	if kind == state.StorageDisk {
		spec.UUID = "11111111-2222-3333-4444-555555555555"
	} else {
		spec.MountPoint, spec.Filesystem = "/mnt/nas", "nfs4"
	}
	clk := &clock{t: t0}
	h.d.Now, h.r.o.Now, h.clk = clk.now, clk.now, clk
	f := &fakeStorages{d: h.d, spec: spec}
	h.r.o.Storages = f
	w := h.workload(t, wlA, nil)
	w.Health, w.Restart = nil, restart
	ns := h.nodeState(t, 1, w)
	w.Mounts = []state.Mount{{Volume: volA, Target: "/data"}}
	ns.Workloads[0] = w
	ns.Storages = []state.StorageSpec{*spec}
	ns.Volumes = []state.VolumeSpec{{ID: volA, Name: "lr-v_0123456789abcdef", Service: w.Service, Storage: stoID}}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	return h, f, ns, w
}

func (h *harness) pass(t *testing.T, ns *state.NodeState) []string {
	t.Helper()
	if err := h.r.Reconcile(t.Context(), ns); err != nil {
		t.Fatal(err)
	}
	return h.d.Calls()
}

func has(calls []string, what string) bool {
	return slices.ContainsFunc(calls, func(c string) bool { return strings.HasPrefix(c, what) })
}

func TestStorageGateHoldsAndReleases(t *testing.T) {
	h, f, ns, w := onStorage(t, state.StorageDisk, state.RestartUnlessStopped)
	f.set(missing)
	if calls := h.pass(t, ns); has(calls, "create lr-") || has(calls, "start") {
		t.Fatalf("started without its disk: %v", calls)
	}
	st := phaseOf(h.r, w.ID)
	if st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMissing {
		t.Fatalf("%+v", st)
	}
	f.set(nil)
	if calls := h.pass(t, ns); !has(calls, "create-volume lr-v_0123456789abcdef") || !has(calls, "start") {
		t.Fatalf("not started: %v", calls)
	}
	if st := phaseOf(h.r, w.ID); st.Failure != nil || st.Phase == state.PhasePending {
		t.Fatalf("%+v", st)
	}
	c := containerOf(t, h, w.ID)
	cc, _ := h.d.Create(c.Name)
	if m := cc.HostConfig.Mounts[0]; m.VolumeOptions == nil || m.VolumeOptions.Subpath != "launchroom/lr-v_0123456789abcdef" {
		t.Fatalf("mount %+v", m)
	}

	// Another server's claim holds it the same way.
	claimed := &storage.NotReadyError{Storage: stoID, State: state.StorageReady, Code: state.FailureStorageClaimed, Message: "waiting: another server still uses this data", ClaimedBy: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MR"}
	h2, f2, ns2, w2 := onStorage(t, state.StorageMount, state.RestartUnlessStopped)
	f2.set(claimed)
	if calls := h2.pass(t, ns2); has(calls, "start") {
		t.Fatalf("started on data another server uses: %v", calls)
	}
	if st := phaseOf(h2.r, w2.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageClaimed || st.Failure.ClaimedBy != claimed.ClaimedBy {
		t.Fatalf("%+v", st)
	}

	// The disk goes while it runs, even with a new version waiting: left alone.
	f.set(missing)
	changed := *ns
	changed.Workloads = slices.Clone(ns.Workloads)
	changed.Workloads[0].Resources.MemoryMB = 512
	if calls := h.pass(t, &changed); len(calls) != 0 {
		t.Fatalf("touched a running container: %v", calls)
	}
	// It exits: not started again until the disk is back.
	h.d.Exit(c.ID, 1, false, false)
	if calls := h.pass(t, ns); len(calls) != 0 {
		t.Fatalf("restarted without its disk: %v", calls)
	}
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhasePending || st.Failure == nil {
		t.Fatalf("%+v", st)
	}
	f.set(nil)
	if calls := h.pass(t, ns); !has(calls, "start") {
		t.Fatalf("not started again: %v", calls)
	}
}

func TestAFolderThatIsGoneFailsTheWorkload(t *testing.T) {
	h, f, ns, w := onStorage(t, state.StorageDisk, state.RestartAlways)
	f.set(&storage.NotReadyError{Storage: stoID, State: state.StorageReady, Code: state.FailureStorageMismatch, Message: "the folder of this volume isn't on the disk"})
	h.pass(t, ns)
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhaseFailed || st.Failure.Code != state.FailureStorageMismatch {
		t.Fatalf("%+v", st)
	}
}

func TestWithoutStoragesNothingStarts(t *testing.T) {
	h, _, ns, w := onStorage(t, state.StorageDisk, state.RestartAlways)
	h.r.o.Storages = nil
	if calls := h.pass(t, ns); len(calls) != 1 || !has(calls, "create-network") {
		t.Fatalf("%v", calls)
	}
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhasePending {
		t.Fatalf("%+v", st)
	}
}

func TestOwnRestartsOnAMount(t *testing.T) {
	h, _, ns, w := onStorage(t, state.StorageMount, state.RestartAlways)
	h.pass(t, ns)
	c := containerOf(t, h, w.ID)
	cc, _ := h.d.Create(c.Name)
	if p := cc.HostConfig.RestartPolicy.Name; p != "no" {
		t.Fatalf("Docker's restart policy is %q", p)
	}
	for i, wait := range []time.Duration{1, 2, 4, 8, 16, 32, 60, 60} {
		h.clk.advance(time.Second)
		h.d.Exit(c.ID, 1, false, false)
		h.clk.advance(wait*time.Second - time.Millisecond)
		if calls := h.pass(t, ns); has(calls, "start") {
			t.Fatalf("restart %d came before %ds", i, wait)
		}
		h.clk.advance(time.Millisecond)
		if calls := h.pass(t, ns); !has(calls, "start") {
			t.Fatalf("restart %d didn't come after %ds: %v", i, wait, calls)
		}
	}
	if st := phaseOf(h.r, w.ID); st.RestartCount != 8 {
		t.Errorf("restart count %d", st.RestartCount)
	}
	h.clk.advance(11 * time.Minute)
	h.d.Exit(c.ID, 0, false, false)
	h.clk.advance(time.Second)
	if calls := h.pass(t, ns); !has(calls, "start") {
		t.Fatal("ten minutes of running didn't reset the wait")
	}
}

func TestOwnRestartFollowsThePolicy(t *testing.T) {
	for _, c := range []struct {
		policy state.RestartPolicy
		code   int
		want   bool
	}{
		{state.RestartOnFailure, 1, true}, {state.RestartOnFailure, 0, false}, {state.RestartNo, 1, false}, {state.RestartUnlessStopped, 0, true},
	} {
		h, _, ns, w := onStorage(t, state.StorageMount, c.policy)
		h.pass(t, ns)
		h.d.Exit(containerOf(t, h, w.ID).ID, c.code, false, false)
		h.clk.advance(time.Minute)
		if got := has(h.pass(t, ns), "start"); got != c.want {
			t.Errorf("%s after exit %d: started %t", c.policy, c.code, got)
		}
	}
}

// After a move the old copy has the same volume id: the declared name is
// mounted, and only the copy is deleted.
func TestOldCopyIsNeitherUsedNorConfused(t *testing.T) {
	h, f, ns, w := onStorage(t, state.StorageDisk, state.RestartAlways)
	l := docker.ManagedLabels(srvID)
	l[names.LabelVolume], l[names.LabelService], l[names.LabelEnvironment] = string(volA), string(w.Service), string(w.Environment)
	for _, n := range []string{string(copyName), "lr-v_dddddddddddddddd"} {
		if err := h.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: n, Labels: l}); err != nil {
			t.Fatal(err)
		}
	}
	onDisk := map[string]string{names.LabelStorage: string(stoID)}
	for k, v := range l {
		onDisk[k] = v
	}
	const copy2 = state.HostName("lr-v_eeeeeeeeeeeeeeee")
	if err := h.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: string(copy2), Labels: onDisk, Options: storagevol.ShapeOf(f.spec).Options()}); err != nil {
		t.Fatal(err)
	}
	h.pass(t, ns)
	if c := containerOf(t, h, w.ID); !slices.Equal(c.Volumes, []string{"lr-v_0123456789abcdef"}) {
		t.Fatalf("mounted %v", c.Volumes)
	}
	req := func(n state.HostName, sto state.StorageID, isCopy bool) state.VolumeDeletion {
		return state.VolumeDeletion{ID: volA, Name: n, Service: w.Service, Environment: w.Environment, RequestedAt: t0, Storage: sto, Copy: isCopy}
	}
	ns.DeleteVolumes = []state.VolumeDeletion{req(copyName, "", true), req("lr-v_dddddddddddddddd", "", false), req(copy2, stoID, true), req("lr-v_0123456789abcdef", stoID, true)}
	deadline := time.Now().Add(5 * time.Second)
	for len(h.r.VolumeDeletions()) < 4 && time.Now().Before(deadline) {
		h.pass(t, ns)
		time.Sleep(10 * time.Millisecond)
	}
	got := map[state.HostName]state.VolumeDeletionOutcome{}
	for _, d := range h.r.VolumeDeletions() {
		got[d.Name] = d.Outcome
	}
	for n, want := range map[state.HostName]state.VolumeDeletionOutcome{
		copyName: state.VolumeDeleted, "lr-v_dddddddddddddddd": state.VolumeRefused, copy2: state.VolumeDeleted, "lr-v_0123456789abcdef": state.VolumeRefused,
	} {
		if got[n] != want {
			t.Errorf("%s: %q, want %q", n, got[n], want)
		}
	}
	if !slices.Equal(f.deleted, []state.HostName{copy2}) {
		t.Errorf("emptied %v", f.deleted)
	}
}

func TestVolumeOnAnotherDiskIsNotMounted(t *testing.T) {
	h, _, ns, w := onStorage(t, state.StorageDisk, state.RestartAlways)
	l := docker.ManagedLabels(srvID)
	l[names.LabelVolume] = string(volA)
	if err := h.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: "lr-v_0123456789abcdef", Labels: l}); err != nil {
		t.Fatal(err)
	}
	h.d.Calls()
	if calls := h.pass(t, ns); has(calls, "start") {
		t.Fatalf("%v", calls)
	}
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhaseFailed {
		t.Fatalf("%+v", st)
	}
}

// A helper that measures or a killed launchroomd left behind is no user of a
// volume: the deletion waits, it isn't refused.
func TestDeletionWaitsForAHelper(t *testing.T) {
	h, _, ns, w := onStorage(t, state.StorageDisk, state.RestartAlways)
	l := docker.ManagedLabels(srvID)
	l[names.LabelVolume], l[names.LabelService], l[names.LabelEnvironment] = string(volA), string(w.Service), string(w.Environment)
	if err := h.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: string(copyName), Labels: l}); err != nil {
		t.Fatal(err)
	}
	hl := docker.ManagedLabels(srvID)
	hl[names.LabelHelper] = names.HelperStorageData
	id, err := h.d.CreateContainer(t.Context(), &docker.ContainerCreate{
		Name: "lr-std-0123456789ab", Config: &container.Config{Image: string(imgA), Labels: hl},
		HostConfig: &container.HostConfig{Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: string(copyName), Target: "/source"}}},
	})
	if err != nil {
		t.Fatal(err)
	}
	ns.DeleteVolumes = []state.VolumeDeletion{{ID: volA, Name: copyName, Service: w.Service, Environment: w.Environment, RequestedAt: t0, Copy: true}}
	h.pass(t, ns)
	if d := h.r.VolumeDeletions(); len(d) != 0 {
		t.Fatalf("answered while a helper runs: %+v", d)
	}
	if err := h.d.RemoveContainer(t.Context(), id); err != nil {
		t.Fatal(err)
	}
	h.pass(t, ns)
	if d := h.r.VolumeDeletions(); len(d) != 1 || d[0].Outcome != state.VolumeDeleted {
		t.Fatalf("%+v", d)
	}
}

// ---- network storage ----

func onShare(t *testing.T) (*harness, *fakeStorages, *state.NodeState, state.WorkloadSpec) {
	t.Helper()
	h, f, ns, w := onStorage(t, state.StorageMount, state.RestartAlways)
	h.r.remoteWait = 200 * time.Millisecond
	return h, f, ns, w
}

// A start or removal that hangs on a silent share must not hold up the other
// services, isn't started twice, and is picked up again afterwards.
func TestHangingShareDoesntHoldOthers(t *testing.T) {
	ctx := context.Background()
	h, _, ns, w := onShare(t)
	other := h.workload(t, wlB, nil)
	other.Health = nil
	ns.Workloads = append(ns.Workloads, other)
	release, starts := make(chan struct{}), 0
	var mu sync.Mutex
	hung := ""
	h.d.Before = func(_ context.Context, op, id string) error {
		c := h.byID(id) //nolint:contextcheck // a list of the fake
		if op != "start" || c.Workload() != w.ID {
			return nil
		}
		mu.Lock()
		starts++
		hung = id
		mu.Unlock()
		<-release
		return nil
	}
	start := time.Now()
	_ = h.r.Reconcile(ctx, ns)
	_ = h.r.Reconcile(ctx, ns)
	if d := time.Since(start); d > 5*time.Second {
		t.Fatalf("two passes took %s", d)
	}
	mu.Lock()
	if starts != 1 {
		t.Fatalf("%d starts", starts)
	}
	h.d.NoAnswer = map[string]bool{hung: true}
	mu.Unlock()
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageMissing || !strings.Contains(st.Message, "network storage") {
		t.Fatalf("%+v", st)
	}
	if st := phaseOf(h.r, other.ID); st.Phase == state.PhasePending {
		t.Fatalf("the other service waits: %+v", st)
	}
	_ = h.r.Reconcile(ctx, ns) // Docker says nothing about it: nothing is started or removed
	close(release)
	h.idle(t)
	h.d.NoAnswer = nil
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	if st := phaseOf(h.r, w.ID); st.Failure != nil || starts != 1 {
		t.Fatalf("after the share is back: %+v, %d starts", st, starts)
	}
}

// Docker's calls that were given up on aren't failures of the service.
func TestStartWithoutAnswerWaits(t *testing.T) {
	for name, answer := range map[string]error{
		"timeout": context.DeadlineExceeded,
		"mount":   errors.New("error while mounting volume '/x': failed to mount local volume: connection timed out"),
		"refused": errors.New("something else"),
	} {
		t.Run(name, func(t *testing.T) {
			h, _, ns, w := onShare(t)
			h.d.Before = func(_ context.Context, op, _ string) error {
				if op == "start" {
					return answer
				}
				return nil
			}
			_ = h.r.Reconcile(context.Background(), ns)
			h.idle(t)
			want := state.PhasePending
			if name == "refused" {
				want = state.PhaseFailed
			}
			if st := phaseOf(h.r, w.ID); st.Phase != want {
				t.Fatalf("%+v", st)
			}
		})
	}
}

func TestStopWithoutAnswerIsTriedAgain(t *testing.T) {
	ctx := context.Background()
	h, _, ns, w := onShare(t)
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	away := true
	h.d.Before = func(_ context.Context, op, _ string) error {
		if away && op == "stop" {
			return errors.New("cannot stop container: tried to kill container, but did not receive an exit event")
		}
		return nil
	}
	ns.Workloads = nil
	if err := h.r.Reconcile(ctx, ns); err == nil || !strings.Contains(err.Error(), "network storage") {
		t.Fatalf("%v", err)
	}
	h.idle(t)
	away = false
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	if cs, _ := h.d.ListContainers(ctx, map[string]string{names.LabelWorkload: string(w.ID)}); len(cs) != 0 {
		t.Fatalf("%+v", cs)
	}
}

// An exited container keeps Docker's entry with the old address, so it is
// made again instead of being started; a running one is left alone.
func TestContainerOnAnOldAddress(t *testing.T) {
	ctx := context.Background()
	h, f, ns, w := onShare(t)
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	only := func() docker.Container {
		cs, _ := h.d.ListContainers(ctx, map[string]string{names.LabelWorkload: string(w.ID)})
		if len(cs) != 1 {
			t.Fatalf("%+v", cs)
		}
		return cs[0]
	}
	first := only()
	f.mu.Lock()
	f.outdated = map[string]bool{first.Volumes[0]: true}
	f.mu.Unlock()
	if err := h.r.Reconcile(ctx, ns); err != nil || only().ID != first.ID {
		t.Fatalf("a running service was replaced (%v)", err)
	}
	h.d.Exit(first.ID, 1, false, false)
	h.clk.advance(time.Hour)
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	if c := only(); c.ID == first.ID || !c.Running() {
		t.Fatalf("%+v", c)
	}
}

// Leaving a network storage: the old container goes before the new one comes.
func TestStepsOfAWorkloadStayInOrder(t *testing.T) {
	d := Desired{}
	w := state.WorkloadSpec{ID: "wl_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A", Role: state.RoleServing, Image: "img"}
	d.Workloads = []DesiredWorkload{{Spec: w, Hash: "new"}}
	old := docker.Container{ID: "c1", Remote: true, State: docker.StateRunning, Labels: map[string]string{names.LabelWorkload: string(w.ID), names.LabelSpecHash: "old"}}
	p := Diff(d, Actual{Containers: []docker.Container{old}, Images: map[state.ImageRef]bool{"img": true}}, time.Now(), time.Second)
	if len(p.Actions) != 2 || p.Actions[0].Kind != RemoveContainer || !p.Actions[0].Remote || !p.Actions[1].Remote {
		t.Fatalf("%+v", p.Actions)
	}
	old.NoAnswer = true
	if p = Diff(d, Actual{Containers: []docker.Container{old}, Images: map[state.ImageRef]bool{"img": true}}, time.Now(), time.Second); len(p.Actions) != 0 || p.Waiting[w.ID] == nil {
		t.Fatalf("%+v", p)
	}
}

func (h *harness) byID(id string) docker.Container {
	cs, _ := h.d.ListContainers(context.Background(), nil)
	for _, c := range cs {
		if c.ID == id {
			return c
		}
	}
	return docker.Container{}
}

// idle waits for the work beside the passes.
func (h *harness) idle(t *testing.T) {
	t.Helper()
	for range 500 {
		h.r.mu.Lock()
		n := len(h.r.slow)
		h.r.mu.Unlock()
		if n == 0 {
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatal("work beside the pass doesn't end")
}

// ---- a database another server took over ----

func TestTakenOverDatabaseIsKilled(t *testing.T) {
	ctx := context.Background()
	h, f, ns, w := onShare(t)
	h.r.o.MarksFile = filepath.Join(t.TempDir(), "marks.json")
	other := h.workload(t, wlB, nil)
	other.Health = nil
	ns.Workloads = append(ns.Workloads, other)
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	db, bystander := containerOf(t, h, w.ID), containerOf(t, h, wlB)
	helper, err := h.d.CreateContainer(ctx, &docker.ContainerCreate{
		Name: "lr-helper-x", Config: &container.Config{Image: string(imgA), Labels: helperLabels()},
		HostConfig: &container.HostConfig{Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: db.Volumes[0], Target: "/data"}}},
	})
	if err != nil {
		t.Fatal(err)
	}
	h.r.AckEvents(h.r.PendingEvents())
	taken := storage.Taken{Way: state.TakeoverByStorage, VolumeTakeover: state.VolumeTakeover{Volume: volA, Name: state.HostName(db.Volumes[0]), Storage: stoID, Epoch: 2, By: "srv_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z9Z"}}
	f.mu.Lock()
	f.taken = []storage.Taken{taken}
	f.mu.Unlock()
	stuck := true
	h.d.Before = func(_ context.Context, op, id string) error {
		if op == "stop" && id == db.ID {
			t.Error("the database was told to stop")
		}
		if stuck && op == "remove" && id == db.ID {
			b, _ := os.ReadFile(h.r.killsFile())
			if !strings.Contains(string(b), "taken_over") {
				t.Error("the event wasn't saved before the kill")
			}
			return errors.New("tried to kill container, but did not receive an exit event")
		}
		return nil
	}
	if err := h.r.Reconcile(ctx, ns); err == nil {
		t.Fatal("a kill that doesn't end must be reported")
	}
	if st := phaseOf(h.r, w.ID); st.ContainerID != db.ID || st.Phase == state.PhasePending {
		t.Fatalf("the report hides that it still runs: %+v", st)
	}
	if evs := h.r.PendingEvents(); slices.ContainsFunc(evs, func(e state.WorkloadEvent) bool { return e.Reason == state.ReasonTakenOver }) {
		t.Fatalf("reported as stopped while it still runs: %+v", evs)
	}
	stuck = false
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	for _, id := range []string{db.ID, helper} {
		if h.byID(id).ID != "" {
			t.Fatalf("%s is still there", id)
		}
	}
	if h.byID(bystander.ID).ID == "" {
		t.Fatal("another service was stopped")
	}
	if cs, _ := h.d.ListContainers(ctx, map[string]string{names.LabelWorkload: string(w.ID)}); len(cs) != 0 {
		t.Fatalf("started again: %+v", cs)
	}
	if st := phaseOf(h.r, w.ID); st.Phase != state.PhasePending || st.Failure == nil || st.Failure.Code != state.FailureStorageClaimed || st.Failure.ClaimedBy == "" {
		t.Fatalf("%+v", st)
	}
	if vols, _ := h.d.ListVolumes(ctx); !slices.ContainsFunc(vols, func(v docker.Volume) bool { return v.Name == db.Volumes[0] }) {
		t.Fatal("the volume is gone")
	}
	// Not delivered before launchroomd restarted: the event comes again.
	again := New(h.r.o)
	for name, r := range map[string]*Reconciler{"now": h.r, "restarted": again} {
		var got []state.WorkloadEvent
		for _, e := range r.PendingEvents() {
			if e.Reason == state.ReasonTakenOver {
				got = append(got, e)
			}
		}
		if len(got) != 1 || got[0].Takeover == nil || got[0].Takeover.By != taken.By || got[0].Takeover.Epoch != 2 || got[0].Workload != w.ID || got[0].Deployment != w.Deployment {
			t.Fatalf("%s: %+v", name, got)
		}
	}
	h.r.AckEvents(h.r.PendingEvents())
	if evs := New(h.r.o).PendingEvents(); len(evs) != 0 {
		t.Fatalf("delivered events come again: %+v", evs)
	}
}

func helperLabels() map[string]string {
	l := docker.ManagedLabels(string(srvID))
	l[names.LabelHelper] = "backup"
	return l
}

// The files of a database have one server, also when only its image tells.
func TestDatabaseImageOnSharedVolume(t *testing.T) {
	vol := state.VolumeSpec{ID: "vol_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8A", Storage: stoID, Claim: &state.VolumeClaim{Mode: state.ClaimShared, Epoch: 1}}
	r := &Reconciler{o: Options{Storages: &fakeStorages{}}}
	for image, want := range map[string]bool{"docker.io/library/postgres": true, "127.0.0.1:5000/apps/svc_x": false} {
		wl := state.WorkloadSpec{Image: state.ImageRef(image + "@sha256:x"), Mounts: []state.Mount{{Volume: vol.ID}}}
		ns := &state.NodeState{Volumes: []state.VolumeSpec{vol}, Workloads: []state.WorkloadSpec{wl}}
		if g := gateOf(&wl, r.gates(ns)); (g != nil) != want || g != nil && g.Code != state.FailureStorageClaimed {
			t.Errorf("%s: %v", image, g)
		}
		if err := r.storageReady(t.Context(), ns, &wl); (err != nil) != want {
			t.Errorf("%s: %v", image, err)
		}
		ns.Volumes[0].Claim = &state.VolumeClaim{Mode: state.ClaimExclusive, Epoch: 1}
		if g := gateOf(&wl, r.gates(ns)); g != nil {
			t.Errorf("%s alone: %v", image, g)
		}
	}
}
