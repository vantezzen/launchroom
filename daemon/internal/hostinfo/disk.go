package hostinfo

import (
	"cmp"
	"context"
	"fmt"
	"log/slog"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// DiskBreakdownInterval is how often the volume sizes are measured: every file
// of every volume is looked at for it (docs/03 §9).
const DiskBreakdownInterval = 30 * time.Minute

// diskTimeout bounds one measurement of all volumes.
const diskTimeout = 5 * time.Minute

// walSegmentMB is PostgreSQL's default WAL segment size.
const walSegmentMB = 16

// VolumeSizer lists the managed volumes and measures one of them.
//
// Not Docker's disk usage endpoint: it measures every volume of the server,
// also BuildKit's own (a million files), which took a minute and 30 s of CPU
// for sizes nobody asked for.
type VolumeSizer interface {
	ListVolumes(ctx context.Context) ([]docker.Volume, error)
	MeasureVolume(ctx context.Context, v docker.Volume) (int64, error)
}

// DiskBreakdownInput is what a measurement needs besides Docker.
type DiskBreakdownInput struct {
	// Declared are the volumes of the current NodeState and where their data
	// is (others are retired).
	Declared map[state.VolumeID]state.HostName
	// WalPendingSegments are the WAL segments waiting to be shipped, summed
	// over every archive (-1: no point-in-time recovery here).
	WalPendingSegments int
	// Before is the last breakdown (nil: none): a volume that can't be
	// measured now keeps its size from there.
	Before *state.DiskBreakdown
	Now    time.Time
	Log    *slog.Logger
}

// DiskBreakdown measures what takes the server's disk (HostHealth.disk):
// the launchroom-managed volumes of this server by size, retired ones
// marked, and the WAL backlog. A volume whose size isn't known is left out.
// Nil when Docker doesn't answer or none of them could be measured.
func DiskBreakdown(ctx context.Context, sizer VolumeSizer, serverID string, in DiskBreakdownInput) *state.DiskBreakdown {
	if sizer == nil {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, diskTimeout)
	defer cancel()
	list, err := sizer.ListVolumes(ctx)
	if err != nil {
		return nil
	}
	type found struct {
		volume docker.Volume
		usage  state.VolumeUsage
	}
	var todo []found
	for _, v := range list {
		if v.Labels[names.LabelManaged] != "true" || v.Labels[names.LabelServer] != serverID {
			continue
		}
		if v.Labels[names.LabelStorage] != "" {
			continue // on another disk: Storages.Usage
		}
		id := state.VolumeID(v.Labels[names.LabelVolume])
		if id.Validate() != nil {
			continue // system volumes (Caddy, BuildKit, …) carry a purpose, not an id
		}
		name, declared := in.Declared[id]
		u := state.VolumeUsage{ID: id, Retired: !declared}
		if declared && string(name) != v.Name {
			u.Name = state.HostName(v.Name) // the old copy a move left behind
			if u.Name.Validate() != nil {
				continue
			}
		}
		if slices.ContainsFunc(todo, func(o found) bool { return o.usage.ID == id && o.usage.Name == u.Name }) {
			continue
		}
		u.SizeMB = -1
		if in.Before != nil {
			if i := slices.IndexFunc(in.Before.Volumes, func(o state.VolumeUsage) bool { return o.ID == id && o.Name == u.Name }); i >= 0 {
				u.SizeMB = in.Before.Volumes[i].SizeMB
			}
		}
		todo = append(todo, found{v, u})
	}
	// New ones and small ones first: one that takes too long holds up no other.
	slices.SortStableFunc(todo, func(a, b found) int { return cmp.Compare(a.usage.SizeMB, b.usage.SizeMB) })
	d := &state.DiskBreakdown{MeasuredAt: in.Now.UTC()}
	var failed error
	for _, f := range todo {
		size, err := sizer.MeasureVolume(ctx, f.volume)
		if err == nil {
			f.usage.SizeMB = max(size, 0) >> 20
		} else if failed == nil {
			failed = fmt.Errorf("%s: %w", f.volume.Name, err)
		}
		if f.usage.SizeMB >= 0 {
			d.Volumes = append(d.Volumes, f.usage)
		}
	}
	if failed != nil {
		if in.Log != nil {
			in.Log.Warn("volumes couldn't be measured", "err", failed)
		}
		if len(d.Volumes) == 0 {
			return nil
		}
	}
	slices.SortFunc(d.Volumes, func(a, b state.VolumeUsage) int {
		return cmp.Or(cmp.Compare(b.SizeMB, a.SizeMB), cmp.Compare(a.ID, b.ID))
	})
	if len(d.Volumes) > state.MaxDiskVolumes {
		d.Volumes = d.Volumes[:state.MaxDiskVolumes]
	}
	if in.WalPendingSegments >= 0 {
		mb := int64(in.WalPendingSegments) * walSegmentMB
		d.WalBacklogMB = &mb
	}
	return d
}
