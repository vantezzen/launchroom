//go:build integration

package integration

import (
	"slices"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ownerlessLife: a volume is created before its workload, so Docker never has
// its owner. A service writes into it, it moves to the server's own disk, the
// old copy is deleted while the id is declared, then a second volume like it
// is deleted from the storage.
func (s *storageEnv) ownerlessLife(t *testing.T, sto state.StorageSpec, folder func(state.HostName) bool) {
	t.Helper()
	ctx := t.Context()
	disks := []state.StorageSpec{sto}
	volume := func(name state.HostName) *docker.Volume {
		t.Helper()
		vs, err := s.engine.ListVolumes(ctx)
		if err != nil {
			t.Fatal(err)
		}
		i := slices.IndexFunc(vs, func(v docker.Volume) bool { return v.Name == string(name) })
		if i < 0 {
			return nil
		}
		return &vs[i]
	}
	written := func() (state.VolumeSpec, state.WorkloadSpec) {
		t.Helper()
		vol := newVolume(sto.ID)
		s.run(t, s.state(disks, []state.VolumeSpec{vol}), func() bool { return volume(vol.Name) != nil })
		w := s.worker(t, &vol)
		s.run(t, s.state(disks, []state.VolumeSpec{vol}, w), s.running(t, w.ID))
		time.Sleep(2 * time.Second)
		s.run(t, s.state(disks, []state.VolumeSpec{vol}), s.gone(w.ID))
		if v := volume(vol.Name); !v.Ownerless() || v.Labels[names.LabelVolume] != string(vol.ID) {
			t.Fatalf("labels %v", v.Labels)
		}
		if !folder(vol.Name) {
			t.Fatal("nothing was written")
		}
		return vol, w
	}
	remove := func(ns *state.NodeState, d state.VolumeDeletion) {
		t.Helper()
		ns.DeleteVolumes = []state.VolumeDeletion{d}
		s.run(t, ns, func() bool { return len(s.rec.VolumeDeletions()) == 1 })
		if got := s.rec.VolumeDeletions()[0]; got.Outcome != state.VolumeDeleted {
			t.Fatalf("%+v", got)
		}
		if volume(d.Name) != nil || d.Storage != "" && folder(d.Name) {
			t.Fatal("something is left")
		}
	}

	vol, w := written()
	local := state.VolumeLocation{Name: volumeName()}
	res, err := s.m.Copy(ctx, &state.VolumeCopySpec{
		Volume: vol.ID, Service: w.Service, Environment: w.Environment, Pass: state.CopyFinal,
		Source: state.VolumeLocation{Name: vol.Name, Storage: sto.ID}, Target: local,
	}, t.Logf, nil)
	if err != nil || !res.Verified {
		t.Fatalf("%+v %v", res, err)
	}
	moved := state.VolumeSpec{ID: vol.ID, Name: local.Name, Service: w.Service}
	del := state.VolumeDeletion{ID: vol.ID, Name: vol.Name, Service: w.Service, Environment: w.Environment, Storage: sto.ID, Copy: true, RequestedAt: time.Now().UTC()}
	s.run(t, s.state(disks, []state.VolumeSpec{moved}, w), s.running(t, w.ID))
	remove(s.state(disks, []state.VolumeSpec{moved}, w), del)
	if !s.running(t, w.ID)() {
		t.Fatal("the service stopped with its old copy")
	}
	s.run(t, s.state(disks, nil), s.gone(w.ID))
	remove(s.state(disks, nil), state.VolumeDeletion{ID: vol.ID, Name: local.Name, Service: w.Service, Environment: w.Environment, RequestedAt: time.Now().UTC()})

	vol, w = written()
	remove(s.state(disks, nil), state.VolumeDeletion{ID: vol.ID, Name: vol.Name, Service: w.Service, Environment: w.Environment, Storage: sto.ID, RequestedAt: time.Now().UTC()})

	// Nothing keeps the storage from being removed any more.
	s.run(t, s.state(nil, nil), func() bool { return s.released(t.Context()) })
}

func TestStorageOwnerlessVolume(t *testing.T) {
	d := newLoopDisk(t, 1200<<20)
	s := setupStorage(t, d)
	sto := s.format(t, d)
	s.ownerlessLife(t, sto, func(name state.HostName) bool {
		s.m.Check(t.Context(), sto)
		return slices.ContainsFunc(s.reported(t, sto.ID).Folders, func(f state.StorageFolder) bool { return f.Name == name && f.Volume != "" })
	})
}

func TestNFSOwnerlessVolume(t *testing.T) {
	nfs := startNFS(t, 2049)
	s := nfsEnv(t, nfs)
	sto := nfs.spec()
	s.create(t, sto)
	s.ownerlessLife(t, sto, func(name state.HostName) bool {
		return nfs.exec(nfs.id, "find", "/export/launchroom", "-path", "*/"+string(name)+"/*") != ""
	})
}
