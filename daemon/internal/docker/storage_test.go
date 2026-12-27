package docker

import (
	"context"
	"errors"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

type volumeList []Volume

func (l volumeList) ListVolumes(context.Context) ([]Volume, error) { return l, nil }

// The NodeState's name decides: an old copy with the same id is never
// returned, neither before the move nor after it, and a volume of the
// declared name on another disk is refused.
func TestDeclaredVolumeWithAnOldCopy(t *testing.T) {
	const (
		id   = state.VolumeID("vol_01J9Z8X7W6V5T4S3R2Q1P0N9MK")
		sto  = state.StorageID("sto_01J9Z8X7W6V5T4S3R2Q1P0N9MK")
		own  = "lr-v_0123456789abcdef"
		disk = "lr-v_fedcba9876543210"
	)
	st := state.StorageSpec{ID: sto, Kind: state.StorageDisk, Filesystem: "ext4", UUID: "11111111-2222-3333-4444-555555555555"}
	onOwn := Volume{Name: own, Labels: map[string]string{names.LabelVolume: string(id)}}
	onDisk := Volume{Name: disk, Labels: map[string]string{names.LabelVolume: string(id), names.LabelStorage: string(sto)}, Options: storagevol.ShapeOf(&st).Options()}
	wrong := onDisk
	wrong.Options = map[string]string{"type": "ext4", "device": "/dev/sdz"}
	ns := func(name string, s state.StorageID) *state.NodeState {
		return &state.NodeState{Storages: []state.StorageSpec{st}, Volumes: []state.VolumeSpec{{ID: id, Name: state.HostName(name), Storage: s}}}
	}
	ready := func(context.Context, state.VolumeSpec) error { return nil }
	for name, c := range map[string]struct {
		ns    *state.NodeState
		vols  volumeList
		ready func(context.Context, state.VolumeSpec) error
		want  string
	}{
		"before the move":         {ns(own, ""), volumeList{onDisk, onOwn}, ready, own},
		"after the move":          {ns(disk, sto), volumeList{onOwn, onDisk}, ready, disk},
		"only the old copy":       {ns(disk, sto), volumeList{onOwn}, ready, ""},
		"not declared":            {&state.NodeState{}, volumeList{onOwn}, ready, ""},
		"no state":                {nil, volumeList{onOwn}, ready, ""},
		"another disk":            {ns(disk, sto), volumeList{wrong}, ready, ""},
		"declared on own disk":    {ns(disk, ""), volumeList{onDisk}, ready, ""},
		"storage not ready":       {ns(disk, sto), volumeList{onDisk}, func(context.Context, state.VolumeSpec) error { return errors.New("missing") }, ""},
		"server without storages": {ns(disk, sto), volumeList{onDisk}, nil, ""},
	} {
		v, err := DeclaredVolumes{NodeState: func() *state.NodeState { return c.ns }, Ready: c.ready}.Find(t.Context(), c.vols, id)
		if (err == nil) != (c.want != "") || err == nil && v.Name != c.want {
			t.Errorf("%s: %q, %v; want %q", name, v.Name, err, c.want)
		}
	}
}
