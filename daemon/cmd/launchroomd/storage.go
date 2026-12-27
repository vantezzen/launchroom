package main

import (
	"context"
	"net/netip"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// setupStorages prepares the storages of this server (D170). It runs before
// the reconciler, the backups and the task handlers are built.
func (rt *daemonRuntime) setupStorages() {
	dc, ok := rt.docker.(storage.HelperDocker)
	if !storage.Enabled || !ok {
		return
	}
	digest := ""
	if ds := rt.policy.SystemImageDigests[names.SystemStorage]; len(ds) > 0 {
		digest = ds[len(ds)-1] // a digest from the environment (dev) wins
	}
	log := rt.log.With("component", "storage")
	loops := devLoopDisks(rt.cfg.StorageLoopDisks, version)
	if loops != rt.cfg.StorageLoopDisks {
		log.Warn("LR_STORAGE_LOOP_DISKS is ignored: this isn't a development build")
	}
	rt.storages = storage.New(storage.Options{
		Docker: rt.docker, Tools: &storage.Runner{Docker: dc, Server: rt.serverID, Digest: digest, Log: log},
		Host: storage.ProcHost{DataRoot: rt.dockerRootDir, LoopDisks: loops}, DataRoot: rt.dockerRootDir, Server: rt.serverID, Dir: rt.cfg.DataDir,
		NodeState: rt.verifiedState, OnChange: rt.kickReport, OnReady: rt.kickReconcile,
		LoopDisks: loops != "", Firewall: rt.firewall.Sync, Now: rt.now, Log: log,
	})
	rt.addFeatures(func() []state.DaemonFeature {
		if why := rt.storageUnavailable.Load(); why != nil && *why == "" {
			return []state.DaemonFeature{state.FeatureStorage, state.FeatureStorageClaims, state.FeatureNetworkStorage}
		}
		return nil
	})
}

// blockedStorages are the addresses apps must not reach (docs/09 §6.7).
func (rt *daemonRuntime) blockedStorages(ctx context.Context) ([]netip.AddrPort, error) {
	if rt.storages == nil {
		return nil, nil
	}
	return rt.storages.Blocked(ctx)
}

// devLoopDisks: a released launchroomd never treats loop devices as disks.
func devLoopDisks(folder, version string) string {
	if !strings.HasSuffix(version, "-dev") {
		return ""
	}
	return folder
}

// decideStorages settles whether this server can have storages. Once it
// can, that holds until launchroomd restarts: a server that stops saying so
// gets no new version (contract §3.4), so later trouble shows as a storage
// in state error instead.
func (rt *daemonRuntime) decideStorages(f docker.RuntimeFacts) {
	if rt.storages == nil {
		return
	}
	if old := rt.storageUnavailable.Load(); old != nil && *old == "" {
		return
	}
	why := storage.Unavailable(storage.Facts{OSType: f.OSType, Version: f.Version, Rootless: f.Rootless, MountTable: f.MountTable})
	rt.storageUnavailable.Store(&why)
}

// storageReport is Report.storage (nil: undecided, or no such feature).
func (rt *daemonRuntime) storageReport(ctx context.Context) *state.StorageReport {
	if rt.storages == nil {
		return nil
	}
	if rt.storageUnavailable.Load() == nil {
		// The first report must already say it.
		if ops, ok := rt.docker.(docker.RuntimeOps); ok {
			pctx, cancel := context.WithTimeout(ctx, 5*time.Second)
			if f, err := ops.Runtime(pctx); err == nil {
				rt.decideStorages(f)
			}
			cancel()
		}
	}
	why := rt.storageUnavailable.Load()
	switch {
	case why == nil:
		return nil
	case *why != "":
		return &state.StorageReport{MeasuredAt: rt.now().UTC(), Unavailable: *why}
	}
	return rt.storages.Report(ctx)
}

// volumeReady says why a volume on a storage can't be used now.
func (rt *daemonRuntime) volumeReady() func(context.Context, state.VolumeSpec) error {
	if rt.storages == nil {
		return nil
	}
	return rt.storages.Ready
}

func (rt *daemonRuntime) declaredVolumes() docker.DeclaredVolumes {
	return docker.DeclaredVolumes{NodeState: rt.verifiedState, Ready: rt.volumeReady()}
}

func (rt *daemonRuntime) addStorageHandlers(h map[state.TaskType]tasks.Handler) {
	h[state.TaskServerTest] = rt.storages.ServerTest(h[state.TaskServerTest])
	if rt.storages == nil {
		return
	}
	h[state.TaskStorageSetup] = rt.storages.SetupTask
	h[state.TaskVolumeCopy] = rt.storages.CopyTask(rt.client)
}

// withStorageVolumes adds the volumes on storages to a disk breakdown.
func (rt *daemonRuntime) withStorageVolumes(d *state.DiskBreakdown) *state.DiskBreakdown {
	if rt.storages == nil || d == nil {
		return d
	}
	more := rt.storages.Usage()
	if len(more) == 0 {
		return d
	}
	out := *d
	out.Volumes = append(slices.Clone(d.Volumes), more...)
	slices.SortStableFunc(out.Volumes, func(a, b state.VolumeUsage) int { return int(min(max(b.SizeMB-a.SizeMB, -1), 1)) })
	out.Volumes = out.Volumes[:min(len(out.Volumes), state.MaxDiskVolumes)]
	return &out
}

// databaseFree is the free space of the disk a database's data is on.
func (rt *daemonRuntime) databaseFree(id state.WorkloadID) (int64, bool) {
	ns := rt.verifiedState()
	if w := rt.workloadSpec(id); ns != nil && w != nil {
		for _, mnt := range w.Mounts {
			v, ok := ns.Volume(mnt.Volume)
			switch {
			case !ok || v.Storage == "":
			case rt.storages == nil:
				return 0, false
			default:
				return rt.storages.Free(v.Storage)
			}
		}
	}
	return rt.dockerRootFree()
}
