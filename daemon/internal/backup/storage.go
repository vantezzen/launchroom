package backup

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Storages is what backup work needs from the server's storages (D170).
type Storages interface {
	// EmptyVolume deletes everything in the folder of a volume on a storage
	// and keeps the folder and the volume.
	EmptyVolume(ctx context.Context, v docker.Volume) error
	// AtRest refuses while another server uses a volume on a storage several
	// servers reach; nothing on this server would tell.
	AtRest(ctx context.Context, v docker.Volume) error
	// MeasureVolume is how much a volume takes on its disk (any volume).
	MeasureVolume(ctx context.Context, v docker.Volume) (int64, error)
	// Free is the free space of a storage.
	Free(id state.StorageID) (int64, bool)
	// Throwaway creates (or empties an interrupted run's) volume for one
	// purpose on a storage; RemoveThrowaway deletes its data and the volume.
	Throwaway(ctx context.Context, id state.StorageID, purpose string) (docker.Volume, error)
	RemoveThrowaway(ctx context.Context, v docker.Volume) error
}

var errNoStorages = errors.New("backup: this server has no storages")

// measureTimeout bounds how long a backup looks for the volume's size.
const measureTimeout = 10 * time.Minute

// emptyVolume makes a volume empty before it is replaced. On Docker's own
// disk it is removed and created again; on a storage only the folder is
// emptied, because removing the Docker volume would leave the data there.
// again says what to do when it failed halfway ("restore again").
func (e *Engine) emptyVolume(ctx context.Context, vol docker.Volume, again string) error {
	if vol.Storage() != "" {
		if e.o.Storages == nil {
			return errNoStorages
		}
		if err := e.o.Storages.EmptyVolume(ctx, vol); err != nil {
			return fmt.Errorf("backup: emptying the volume (part of it may be gone; %s): %w", again, err)
		}
		return nil
	}
	if err := e.o.Volumes.RemoveVolume(ctx, vol.Name); err != nil {
		return fmt.Errorf("backup: emptying the volume: %w", err)
	}
	if err := e.o.Volumes.CreateVolume(ctx, docker.VolumeCreate{Name: vol.Name, Labels: maps.Clone(vol.Labels)}); err != nil {
		return fmt.Errorf("backup: recreating the volume (it is now missing; %s): %w", again, err)
	}
	return nil
}

// atRest: no other server uses the volume.
func (e *Engine) atRest(ctx context.Context, vol docker.Volume) error {
	if vol.Storage() == "" || e.o.Storages == nil {
		return nil
	}
	return e.o.Storages.AtRest(ctx, vol)
}

// fits refuses to replace a volume on a storage that can't hold need bytes.
// What the volume holds now is freed first.
func (e *Engine) fits(ctx context.Context, vol docker.Volume, need int64) error {
	if vol.Storage() == "" || e.o.Storages == nil {
		return nil
	}
	f, ok := e.o.Storages.Free(vol.Storage())
	if ok && f < need+transfer.DiskMargin {
		mctx, cancel := context.WithTimeout(ctx, measureTimeout)
		defer cancel()
		if held, err := e.o.Storages.MeasureVolume(mctx, vol); err == nil {
			f += held
		}
	}
	if ok && f < need+transfer.DiskMargin {
		return fmt.Errorf("not enough space on the storage: %s and %s must stay free, %s are free",
			transfer.HumanBytes(need), transfer.HumanBytes(transfer.DiskMargin), transfer.HumanBytes(f))
	}
	return nil
}

// throwawayVolume creates a volume for one piece of work on the storage the
// data will live on ("" = Docker's own disk). remove deletes it with its data.
func (e *Engine) throwawayVolume(ctx context.Context, storage state.StorageID, purpose, prefix string) (docker.Volume, func(), error) {
	if storage != "" {
		if e.o.Storages == nil {
			return docker.Volume{}, nil, errNoStorages
		}
		v, err := e.o.Storages.Throwaway(ctx, storage, purpose)
		if err != nil {
			return docker.Volume{}, nil, err
		}
		return v, func() {
			rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Minute)
			defer cancel()
			_ = e.o.Storages.RemoveThrowaway(rctx, v)
		}, nil
	}
	labels := docker.ManagedLabels(e.o.ServerID)
	labels[names.LabelHelper] = purpose
	v := docker.Volume{Name: names.Prefix + prefix + randomSuffix(), Labels: labels}
	if err := e.o.Runtime.CreateVolume(ctx, docker.VolumeCreate{Name: v.Name, Labels: maps.Clone(labels)}); err != nil {
		return docker.Volume{}, nil, err
	}
	return v, func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
		defer cancel()
		_ = e.o.Runtime.RemoveVolume(rctx, v.Name)
	}, nil
}

// sweepVolumes removes throwaway volumes an interrupted run left behind.
func (e *Engine) sweepVolumes(ctx context.Context, purpose string) {
	vols, err := e.o.Runtime.ListVolumes(ctx)
	if err != nil {
		return
	}
	for _, v := range vols {
		switch {
		case v.Labels[names.LabelHelper] != purpose:
		case v.Storage() == "":
			_ = e.o.Runtime.RemoveVolume(ctx, v.Name)
		case e.o.Storages != nil:
			_ = e.o.Storages.RemoveThrowaway(ctx, v)
		}
	}
}

// containerVolume is the one volume a service's container has mounted.
func (e *Engine) containerVolume(ctx context.Context, c docker.Container) (docker.Volume, error) {
	if len(c.Volumes) != 1 {
		return docker.Volume{}, fmt.Errorf("backup: container %s has %d volumes, not one", c.Name, len(c.Volumes))
	}
	vols, err := e.o.Runtime.ListVolumes(ctx)
	if err != nil {
		return docker.Volume{}, err
	}
	for _, v := range vols {
		if v.Name == c.Volumes[0] {
			return v, nil
		}
	}
	return docker.Volume{}, fmt.Errorf("backup: volume %s does not exist on this server", c.Volumes[0])
}

// storageOf is the storage an import target's data is on ("" when it isn't
// one volume, or can't be told: Docker's own disk).
func (e *Engine) storageOf(ctx context.Context, container string) state.StorageID {
	cs, err := e.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return ""
	}
	for _, c := range cs {
		if c.ID != container {
			continue
		}
		if v, err := e.containerVolume(ctx, c); err == nil {
			return v.Storage()
		}
	}
	return ""
}

// liveBytes is how much the data of a database took when it was backed up
// (nil when that can't be told: it never fails a backup).
func (e *Engine) liveBytes(ctx context.Context, wl state.WorkloadID) *int64 {
	if e.o.Storages == nil || e.o.Runtime == nil {
		return nil
	}
	c, err := docker.WorkloadContainer(ctx, e.o.Docker, wl)
	if err != nil || c == nil {
		return nil
	}
	v, err := e.containerVolume(ctx, *c)
	if err != nil {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, measureTimeout)
	defer cancel()
	n, err := e.o.Storages.MeasureVolume(ctx, v)
	if err != nil {
		return nil
	}
	return &n
}
