package backup

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

const backupStorage = state.StorageID("sto_01J9Z8X7W6V5T4S3R2Q1P0N9ST")

// fakeStorages is one storage: what was asked of it, its free space and
// what a volume on it takes.
type fakeStorages struct {
	calls      []string
	free, held int64
	elsewhere  error
}

func (f *fakeStorages) AtRest(context.Context, docker.Volume) error { return f.elsewhere }

func (f *fakeStorages) EmptyVolume(_ context.Context, v docker.Volume) error {
	f.calls = append(f.calls, "empty "+v.Name)
	return nil
}
func (f *fakeStorages) MeasureVolume(context.Context, docker.Volume) (int64, error) {
	return f.held, nil
}
func (f *fakeStorages) Free(state.StorageID) (int64, bool) { return f.free, true }
func (f *fakeStorages) Throwaway(_ context.Context, id state.StorageID, purpose string) (docker.Volume, error) {
	f.calls = append(f.calls, "throwaway "+purpose)
	return docker.Volume{Name: names.StorageThrowaway(id, purpose), Labels: map[string]string{names.LabelStorage: string(id), names.LabelHelper: purpose}}, nil
}
func (f *fakeStorages) RemoveThrowaway(_ context.Context, v docker.Volume) error {
	f.calls = append(f.calls, "remove "+v.Name)
	return nil
}

// movedVolumes are the volumes after a move: the old copy on Docker's disk
// and the volume on its storage.
type movedVolumes struct{ *fakeVolumes }

func (m movedVolumes) ListVolumes(context.Context) ([]docker.Volume, error) {
	old := map[string]string{names.LabelVolume: string(volumeID)}
	return []docker.Volume{
		{Name: "lr-v_0123456789abcdef", Labels: old},
		{
			Name: "lr-v_fedcba9876543210", Labels: map[string]string{names.LabelVolume: string(volumeID), names.LabelStorage: string(backupStorage)},
			Options: storagevol.ShapeOf(movedStorage()).Options(),
		},
	}, nil
}

func movedStorage() *state.StorageSpec {
	return &state.StorageSpec{ID: backupStorage, Kind: state.StorageDisk, Filesystem: "ext4", UUID: "11111111-2222-3333-4444-555555555555"}
}

func movedHarness(t *testing.T, script map[string]fakeStep) (*harness, *fakeVolumes, *fakeStorages) {
	t.Helper()
	h, v := volumeHarness(t, script)
	f := &fakeStorages{free: 100 << 30, held: 7 << 20}
	h.e.o.Volumes, h.e.o.Storages = movedVolumes{v}, f
	h.e.o.Declared = docker.DeclaredVolumes{
		NodeState: func() *state.NodeState {
			return &state.NodeState{
				Storages: []state.StorageSpec{*movedStorage()},
				Volumes:  []state.VolumeSpec{{ID: volumeID, Name: "lr-v_fedcba9876543210", Storage: backupStorage}},
			}
		},
		Ready: func(context.Context, state.VolumeSpec) error { return nil },
	}
	return h, v, f
}

func TestVolumeBackupOnAStorageReadsTheMovedVolume(t *testing.T) {
	t.Parallel()
	h, v, _ := movedHarness(t, map[string]fakeStep{"backup": {Stdout: summaryLine}})
	res, err := h.e.Backup(t.Context(), volumeSpec(state.ConsistencyLive), creds, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Contains(v.Events, "create-helper lr-v_fedcba9876543210") || slices.Contains(v.Events, "create-helper lr-v_0123456789abcdef") {
		t.Fatalf("read %v", v.Events)
	}
	if res.LiveBytes == nil || *res.LiveBytes <= 0 {
		t.Fatalf("live bytes %v", res.LiveBytes)
	}
}

// Replacing a volume on a storage empties its folder and never removes the
// Docker volume, whose data would stay.
func TestEmptyVolumeOnAStorage(t *testing.T) {
	t.Parallel()
	h, v, f := movedHarness(t, nil)
	vol, err := h.e.findVolume(t.Context(), volumeID)
	if err != nil {
		t.Fatal(err)
	}
	if err := h.e.emptyVolume(t.Context(), vol, "restore again"); err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(f.calls, []string{"empty lr-v_fedcba9876543210"}) || len(v.Events) != 0 {
		t.Fatalf("storage %v, docker %v", f.calls, v.Events)
	}
}

func TestFitsCountsWhatTheVolumeHolds(t *testing.T) {
	t.Parallel()
	h, _, f := movedHarness(t, nil)
	vol, err := h.e.findVolume(t.Context(), volumeID)
	if err != nil {
		t.Fatal(err)
	}
	f.free, f.held = 40<<30, 60<<30
	if err := h.e.fits(t.Context(), vol, 60<<30); err != nil {
		t.Errorf("a restore over the volume itself was refused: %v", err)
	}
	f.held = 1 << 30
	if err := h.e.fits(t.Context(), vol, 60<<30); err == nil || !strings.Contains(err.Error(), "not enough space on the storage") {
		t.Errorf("%v", err)
	}
	if err := h.e.fits(t.Context(), docker.Volume{Name: "lr-v_0123456789abcdef"}, 1<<50); err != nil {
		t.Errorf("Docker's own disk is checked elsewhere: %v", err)
	}
}

func TestThrowawayVolumeGoesToTheStorage(t *testing.T) {
	t.Parallel()
	h, _, f := movedHarness(t, nil)
	v, remove, err := h.e.throwawayVolume(t.Context(), backupStorage, helperVerify, "verify-")
	if err != nil || v.Storage() != backupStorage {
		t.Fatalf("%+v %v", v, err)
	}
	remove()
	if want := []string{"throwaway " + helperVerify, "remove " + v.Name}; !slices.Equal(f.calls, want) {
		t.Fatalf("%v", f.calls)
	}
	h.e.o.Storages = nil
	if _, _, err := h.e.throwawayVolume(t.Context(), backupStorage, helperVerify, "verify-"); err == nil {
		t.Fatal("fell back to Docker's own disk")
	}
}

// A volume another server uses is neither replaced nor read as if it were at
// rest. Reading it while everything runs stays possible.
func TestVolumeUsedOnAnotherServer(t *testing.T) {
	t.Parallel()
	h, v, f := movedHarness(t, map[string]fakeStep{"backup": {Stdout: summaryLine}})
	f.elsewhere = fmt.Errorf("%w: a claim", storage.ErrUsedElsewhere)
	vol, err := h.e.findVolume(t.Context(), volumeID)
	if err != nil {
		t.Fatal(err)
	}
	if err := h.e.waitIdle(t.Context(), vol, t.Logf); !errors.Is(err, storage.ErrUsedElsewhere) {
		t.Errorf("a restore or import would go on: %v", err)
	}
	if err := h.e.unused(t.Context(), vol, 0); refusalOf(err) != state.StreamSourceInUse {
		t.Errorf("a copy to another server would go on: %v", err)
	}
	if _, err := h.e.Backup(t.Context(), volumeSpec(state.ConsistencyPause), creds, nil); !errors.Is(err, storage.ErrUsedElsewhere) {
		t.Errorf("a paused backup would go on: %v", err)
	}
	for _, e := range v.Events {
		if strings.HasPrefix(e, "pause") {
			t.Errorf("paused: %v", v.Events)
		}
	}
	if _, err := h.e.Backup(t.Context(), volumeSpec(state.ConsistencyLive), creds, nil); err != nil {
		t.Errorf("live: %v", err)
	}
}
