package reconcile

import (
	"bytes"
	"log/slog"
	"maps"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const ownerlessLog = "records no owner"

func ownerless(id state.VolumeID, sto state.StorageID) map[string]string {
	l := docker.ManagedLabels(srvID)
	l[names.LabelVolume] = string(id)
	if sto != "" {
		l[names.LabelStorage] = string(sto)
	}
	return l
}

// deletions passes until every request has an outcome.
func (h *harness) deletions(t *testing.T, ns *state.NodeState) map[state.HostName]state.VolumeDeletionResult {
	t.Helper()
	h.pass(t, ns)
	for end := time.Now().Add(5 * time.Second); len(h.r.VolumeDeletions()) < len(ns.DeleteVolumes) && time.Now().Before(end); time.Sleep(5 * time.Millisecond) {
		h.pass(t, ns)
	}
	out := map[state.HostName]state.VolumeDeletionResult{}
	for _, d := range h.r.VolumeDeletions() {
		out[d.Name] = d
	}
	return out
}

// A volume created before its workload is deleted by its id. Every other
// condition alone still stops the deletion.
func TestDeleteOwnerlessVolume(t *testing.T) {
	const (
		name  = "lr-v_cccccccccccccccc"
		other = state.VolumeID("vol_01J9Z8X7W6V5T4S3R2Q1P0N9E2")
	)
	type world struct {
		h      *harness
		ns     *state.NodeState
		labels map[string]string
		req    *state.VolumeDeletion
	}
	set := func(k, v string) func(*testing.T, *world) {
		return func(_ *testing.T, w *world) { w.labels[k] = v }
	}
	for _, c := range []struct {
		name    string
		change  func(*testing.T, *world)
		outcome state.VolumeDeletionOutcome
		message string
	}{
		{"everything fits", func(*testing.T, *world) {}, state.VolumeDeleted, ""},
		{"system volume name", func(_ *testing.T, w *world) { w.req.Name = "lr-system-caddy-data" }, state.VolumeRefused, "policy"},
		{"another volume id", set(names.LabelVolume, string(other)), state.VolumeRefused, "carries the id"},
		{"no volume id", func(_ *testing.T, w *world) { delete(w.labels, names.LabelVolume) }, state.VolumeRefused, "carries the id"},
		{"not managed", func(_ *testing.T, w *world) { delete(w.labels, names.LabelManaged) }, state.VolumeAbsent, ""},
		{"another server's", set(names.LabelServer, "srv_01J9Z8X7W6V5T4S3R2Q1P0N9Z8"), state.VolumeAbsent, ""},
		{"system label", set(names.LabelSystem, "caddy"), state.VolumeRefused, "not a service volume"},
		{"on a storage the request doesn't name", set(names.LabelStorage, string(stoID)), state.VolumeRefused, "another disk"},
		{"declared by name", func(_ *testing.T, w *world) {
			w.ns.Volumes = []state.VolumeSpec{{ID: other, Name: name}}
		}, state.VolumeRefused, "still declared"},
		{"declared by id", func(_ *testing.T, w *world) {
			w.ns.Volumes = []state.VolumeSpec{{ID: volA, Name: "lr-v_dddddddddddddddd"}}
		}, state.VolumeRefused, "still declared"},
		{"in use", func(t *testing.T, w *world) {
			l := docker.ManagedLabels(srvID)
			l[names.LabelTask] = "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9Z9"
			if _, err := w.h.d.CreateContainer(t.Context(), &docker.ContainerCreate{
				Name: "lr-user", Config: &container.Config{Image: string(imgA), Labels: l},
				HostConfig: &container.HostConfig{Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: name, Target: "/data"}}},
			}); err != nil {
				t.Fatal(err)
			}
		}, state.VolumeRefused, "in use by lr-user"},
		{"only its service", set(names.LabelService, string(svcA)), state.VolumeRefused, "only a part of its owner"},
		{"only its environment", set(names.LabelEnvironment, string(envA)), state.VolumeRefused, "only a part of its owner"},
		{"only another service", set(names.LabelService, string(svcB)), state.VolumeRefused, "belongs to another service"},
		{"another environment", func(_ *testing.T, w *world) {
			w.labels[names.LabelService], w.labels[names.LabelEnvironment] = string(svcA), "env_01J9Z8X7W6V5T4S3R2Q1P0N9Z8"
		}, state.VolumeRefused, "belongs to another service"},
	} {
		t.Run(c.name, func(t *testing.T) {
			h := newHarness(t)
			var log bytes.Buffer
			h.r.o.Log = slog.New(slog.NewTextHandler(&log, nil))
			h.d.AddImage(string(imgA))
			w := &world{h: h, ns: h.nodeState(t, 1), labels: ownerless(volA, ""), req: &state.VolumeDeletion{ID: volA, Name: name, Service: svcA, Environment: envA, RequestedAt: t0}}
			h.d.AddVolume(name, w.labels)
			c.change(t, w)
			// Again, with the labels as they are now.
			h.d.AddVolume(string(w.req.Name), w.labels)
			w.ns.DeleteVolumes = []state.VolumeDeletion{*w.req}
			if err := h.r.Reconcile(t.Context(), w.ns); err != nil {
				t.Fatal(err)
			}
			got := h.r.VolumeDeletions()
			if len(got) != 1 || got[0].Outcome != c.outcome || !strings.Contains(got[0].Message, c.message) || c.message == "" && got[0].Message != "" {
				t.Fatalf("%+v, want %s %q", got, c.outcome, c.message)
			}
			deleted := c.outcome == state.VolumeDeleted
			if removed := slices.Contains(h.d.Calls(), "remove-volume "+name); removed != deleted {
				t.Errorf("removed %t", removed)
			}
			if logged := strings.Contains(log.String(), ownerlessLog); logged != deleted {
				t.Errorf("log: %s", log.String())
			}
		})
	}
}

// The same on a storage: the volume is created without a workload, its old
// copy after a move is deleted while its id is declared, then it is itself.
func TestDeleteOwnerlessOnStorage(t *testing.T) {
	h, f, ns, _ := onStorage(t, state.StorageDisk, state.RestartAlways)
	var log bytes.Buffer
	h.r.o.Log = slog.New(slog.NewTextHandler(&log, nil))
	ns.Workloads, ns.Routes, ns.Volumes[0].Service = []state.WorkloadSpec{}, []state.RouteSpec{}, ""
	h.pass(t, ns)
	first := ns.Volumes[0]
	vols, _ := h.d.ListVolumes(t.Context())
	if len(vols) != 1 || vols[0].Name != string(first.Name) || !maps.Equal(vols[0].Labels, ownerless(volA, stoID)) {
		t.Fatalf("created %+v", vols)
	}

	ns.Volumes = []state.VolumeSpec{{ID: volA, Name: copyName}}
	req := state.VolumeDeletion{ID: volA, Name: first.Name, Service: svcA, Environment: envA, RequestedAt: t0, Storage: stoID, Copy: true}
	ns.DeleteVolumes = []state.VolumeDeletion{req}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	if got := h.deletions(t, ns)[first.Name]; got.Outcome != state.VolumeDeleted {
		t.Fatalf("old copy: %+v", got)
	}
	if n := strings.Count(log.String(), ownerlessLog); n != 1 || !slices.Equal(f.deleted, []state.HostName{first.Name}) {
		t.Fatalf("logged %d times, emptied %v", n, f.deleted)
	}

	ns.Volumes = nil
	ns.DeleteVolumes = []state.VolumeDeletion{{ID: volA, Name: copyName, Service: svcA, Environment: envA, RequestedAt: t0}}
	if got := h.deletions(t, ns)[copyName]; got.Outcome != state.VolumeDeleted {
		t.Fatalf("the volume: %+v", got)
	}
	if vols, _ := h.d.ListVolumes(t.Context()); len(vols) != 0 {
		t.Fatalf("left %+v", vols)
	}
}

// Nothing on a storage is emptied when its label or its owner doesn't fit.
func TestOwnerlessOnStorageRefused(t *testing.T) {
	for n, change := range map[string]func(map[string]string){
		"another storage":  func(l map[string]string) { l[names.LabelStorage] = "sto_01JZ8Z8Z8Z8Z8Z8Z8Z8Z8Z8Z8B" },
		"no storage":       func(l map[string]string) { delete(l, names.LabelStorage) },
		"another id":       func(l map[string]string) { l[names.LabelVolume] = "vol_01J9Z8X7W6V5T4S3R2Q1P0N9E2" },
		"part of an owner": func(l map[string]string) { l[names.LabelService] = string(svcA) },
	} {
		h, f, ns, _ := onStorage(t, state.StorageDisk, state.RestartAlways)
		ns.Workloads, ns.Volumes = []state.WorkloadSpec{}, nil
		l := ownerless(volA, stoID)
		change(l)
		if err := h.d.CreateVolume(t.Context(), docker.VolumeCreate{Name: string(copyName), Labels: l, Options: storagevol.ShapeOf(f.spec).Options()}); err != nil {
			t.Fatal(err)
		}
		ns.DeleteVolumes = []state.VolumeDeletion{{ID: volA, Name: copyName, Service: svcA, Environment: envA, RequestedAt: t0, Storage: stoID}}
		if got := h.deletions(t, ns)[copyName]; got.Outcome != state.VolumeRefused || len(f.deleted) != 0 {
			t.Errorf("%s: %+v, emptied %v", n, got, f.deleted)
		}
	}
}
