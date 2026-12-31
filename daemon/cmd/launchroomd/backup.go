package main

import (
	"context"
	"errors"
	"fmt"
	"path/filepath"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/bucketmirror"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/importrelay"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/objectcopy"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// setupBackups prepares the backup engine (docs/14) and the WAL shipper of
// point-in-time recovery (§10) when the Docker client can exec into
// containers. A missing restic binary is not fatal: tasks and shipping then
// fail with a clear message.
func (rt *daemonRuntime) setupBackups() {
	ex, ok := rt.docker.(docker.Execer)
	if !ok {
		return
	}
	bin := backup.LookupBinary(rt.cfg.ResticBinary)
	if bin == "" {
		rt.log.Warn("restic not found; backup tasks will fail until it is installed", "env", "LR_RESTIC_BINARY")
	}
	o := backup.Options{
		ResticBinary: bin, DataDir: rt.cfg.DataDir, InsecureHosts: rt.cfg.BackupInsecureHosts,
		Docker:      backupDocker{Client: rt.docker, Execer: ex},
		WorkloadEnv: rt.workloadEnv,
		ServerID:    string(rt.serverID),
		Policy:      rt.policy,
		Workload:    rt.workloadRuntime,
		HoldStopped: rt.rec.HoldStopped,
		Remote:      backup.RemoteOptions{AllowPrivate: rt.cfg.FirewallAllowPrivate},
		ImportJobs:  rt.cfg.ImportJobs,
		StageFree:   rt.dockerRootFree,
	}
	o.Declared = rt.declaredVolumes()
	if rt.storages != nil {
		o.Storages, o.Attributes = rt.storages, rt.storages
	}
	if rt.client != nil {
		o.Transfers, o.Streams = rt.client, rt.client
	}
	if f, ok := rt.docker.(docker.SameHostOps); ok {
		// Same-host copies (D142): the relay on lr-system-import's gateway.
		subnet := rt.cfg.ImportSubnet
		o.SameHost = &backup.SameHostOptions{
			Foreign: f, Relay: importrelay.New(importrelay.Gateway(subnet), rt.log.With("component", "importrelay")),
			EnsureNetwork: func(ctx context.Context) error {
				return importrelay.EnsureNetwork(ctx, rt.docker, string(rt.serverID), subnet)
			},
		}
	}
	transfer.Sweep(filepath.Join(rt.cfg.DataDir, "transfers"), rt.now())
	vo, volumes := rt.docker.(docker.VolumeOps)
	if volumes {
		o.Volumes = volumeDocker{Client: rt.docker, VolumeOps: vo}
		o.Runtime = execVolumeDocker{Client: rt.docker, Execer: ex, VolumeOps: vo}
	}
	rt.backupEngine = backup.New(o)
	rt.addFeatures(func() []state.DaemonFeature {
		if rt.dataTransfers() {
			return []state.DaemonFeature{state.FeatureDataTransfer, state.FeatureProjectImports, state.FeatureRedisImports, state.FeatureSupabaseImports, state.FeatureObjectCopy, state.FeatureObjectCopyBackings, state.FeatureDBUpgrade}
		}
		return nil
	})
	if volumes && o.Streams != nil && rt.storages != nil {
		// Copies between servers are read back by a storage helper (D170).
		rt.addFeatures(func() []state.DaemonFeature {
			if why := rt.storageUnavailable.Load(); why != nil && *why == "" && rt.dataTransfers() {
				return []state.DaemonFeature{state.FeatureStreamTransfer}
			}
			return nil
		})
	}
	if volumes {
		// Standby copies of Bucket services (D160): not gated by
		// LR_DATA_TRANSFERS, they only send to the team's servers over the mesh.
		rt.bucketMirror = bucketmirror.New(bucketmirror.Options{
			Runtime: rt.backupEngine, WorkloadEnv: rt.workloadEnv, Rate: rt.cfg.BucketMirrorRate,
			OnChange: rt.kickReport, Log: rt.log.With("component", "bucketmirror"), Now: rt.now,
		})
		rt.addFeatures(func() []state.DaemonFeature { return []state.DaemonFeature{state.FeatureBucketMirror} })
		rt.walArchive = backup.NewWalArchiver(backup.WalArchiverOptions{
			Engine: rt.backupEngine, Docker: execVolumeDocker{Client: rt.docker, Execer: ex, VolumeOps: vo},
			Credentials: rt.walCredentials, OnChange: rt.kickReport, Log: rt.log.With("component", "walarchive"), Now: rt.now,
		})
	}
}

func (rt *daemonRuntime) addBackupHandlers(h map[state.TaskType]tasks.Handler) {
	if rt.backupEngine == nil {
		return
	}
	// One heavy-work slot per server, shared by backups, restores, imports and exports.
	slots := make(chan struct{}, 1)
	bh := backup.Handler(backup.HandlerOptions{
		ServerID: rt.serverID, SealingKey: rt.sealingKey, Engine: rt.backupEngine, Client: rt.client, Slots: slots,
	})
	for _, t := range []state.TaskType{state.TaskBackup, state.TaskRestore, state.TaskBackupSnapshots, state.TaskBackupMaintenance, state.TaskVerifyRestore} {
		h[t] = bh
	}
	if rt.dataTransfers() {
		th := backup.TransferHandler(backup.TransferOptions{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Engine: rt.backupEngine, Client: rt.client, Slots: slots,
		})
		for _, t := range []state.TaskType{state.TaskDbImport, state.TaskVolumeImport, state.TaskDbExport, state.TaskVolumeExport} {
			h[t] = th
		}
		h[state.TaskObjectCopy] = objectcopy.Handler(objectcopy.Options{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Client: rt.client, Slots: slots,
			Remote:      backup.RemoteOptions{AllowPrivate: rt.cfg.FirewallAllowPrivate},
			WorkloadEnv: rt.workloadEnv, Runtime: rt.backupEngine, Now: rt.now,
			Free: func() (int64, bool) {
				fs, ok := hostinfo.Filesystem(rt.cfg.DataDir)
				return fs.FreeMB << 20, ok
			},
		})
	}
}

// dockerRootFree is the free space of Docker's data root, where a parallel
// copy's staging volume lives (D145); unknown when launchroomd can't see it.
func (rt *daemonRuntime) dockerRootFree() (int64, bool) {
	root := rt.dockerRootDir()
	if root == "" {
		return 0, false
	}
	fs, ok := hostinfo.Filesystem(root)
	return fs.FreeMB << 20, ok
}

// dockerRootDir is Docker's data root on the server ("" when Docker doesn't answer).
func (rt *daemonRuntime) dockerRootDir() string {
	h, ok := rt.docker.(docker.HostOps)
	if !ok {
		return ""
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	root, err := h.RootDir(ctx)
	if err != nil {
		return ""
	}
	return root
}

// dataTransfers reports whether imports and exports run here (D55): the
// local LR_DATA_TRANSFERS allows them and Docker can run volume helpers and
// throwaways.
func (rt *daemonRuntime) dataTransfers() bool {
	if !rt.cfg.DataTransfers || rt.backupEngine == nil {
		return false
	}
	_, volumes := rt.docker.(docker.VolumeOps)
	return volumes
}

// workloadRuntime returns the image and environment network of a workload in
// the verified desired state (imports run their throwaway there).
func (rt *daemonRuntime) workloadRuntime(id state.WorkloadID) (backup.WorkloadRuntime, error) {
	cur := rt.store.Current()
	if cur == nil {
		return backup.WorkloadRuntime{}, errors.New("no desired state yet")
	}
	w := cur.State.Workload(id)
	if w == nil {
		return backup.WorkloadRuntime{}, fmt.Errorf("workload %s is not in this server's desired state", id)
	}
	for _, a := range w.Networks {
		if n := cur.State.Network(a.Network); n != nil {
			return backup.WorkloadRuntime{Image: w.Image, Network: string(n.Name), Resources: w.Resources}, nil
		}
	}
	return backup.WorkloadRuntime{}, fmt.Errorf("workload %s has no environment network", id)
}

// bucketMirrorStatus is Report.bucketMirrors (nil without mirrors).
func (rt *daemonRuntime) bucketMirrorStatus() []state.BucketMirrorStatus {
	if rt.bucketMirror == nil {
		return nil
	}
	if st := rt.bucketMirror.Status(); len(st) > 0 {
		return st
	}
	return nil
}

// walArchiveStatus is Report.walArchives (nil without shippers).
func (rt *daemonRuntime) walArchiveStatus() []state.WalArchiveStatus {
	if rt.walArchive == nil {
		return nil
	}
	if st := rt.walArchive.Status(); len(st) > 0 {
		return st
	}
	return nil
}

// walCredentials opens a walArchive's destination credentials: a
// WorkloadEnv sealed to this server and the workload (docs/14 §10.2).
func (rt *daemonRuntime) walCredentials(wl state.WorkloadID, spec *state.WalArchiveSpec) (backup.Credentials, error) {
	env, err := sealed.OpenWorkloadEnv(spec.Destination.Credentials, rt.sealingKey, rt.serverID, wl)
	if err != nil {
		return backup.Credentials{}, fmt.Errorf("wal archive credentials: %w", err)
	}
	return backup.CredentialsFromEnv(spec.Destination.Kind, env)
}

type backupDocker struct {
	docker.Client
	docker.Execer
}

type volumeDocker struct {
	docker.Client
	docker.VolumeOps
}

type execVolumeDocker struct {
	docker.Client
	docker.Execer
	docker.VolumeOps
}

func (rt *daemonRuntime) workloadEnv(id state.WorkloadID) (map[string]secret.Secret, error) {
	cur := rt.store.Current()
	if cur == nil {
		return nil, errors.New("no desired state yet")
	}
	w := cur.State.Workload(id)
	if w == nil {
		return nil, fmt.Errorf("workload %s is not in this server's desired state", id)
	}
	return sealed.OpenWorkloadEnv(w.Env, rt.sealingKey, rt.serverID, w.ID)
}

// aofRepairs are the repairs of append-only files: which run, and which
// files are damaged in another way.
type aofRepairs struct {
	one  sync.Mutex // held by the running repair
	mu   sync.Mutex
	busy map[state.WorkloadID]bool
	left map[state.WorkloadID]string
}

func (a *aofRepairs) begin(id state.WorkloadID, file string) bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.busy[id] || a.left[id] == file {
		return false
	}
	if a.busy == nil {
		a.busy, a.left = map[state.WorkloadID]bool{}, map[state.WorkloadID]string{}
	}
	a.busy[id] = true
	return true
}

func (a *aofRepairs) end(id state.WorkloadID, leave string) {
	a.mu.Lock()
	defer a.mu.Unlock()
	delete(a.busy, id)
	if leave != "" {
		a.left[id] = leave
	}
}

// repairAOF brings a Redis or Valkey back that can't start since a power
// failure left the end of its append-only file unwritten (D194). A file
// damaged in another way is looked at once and stays as it is.
func (rt *daemonRuntime) repairAOF(id state.WorkloadID, lines []string) {
	file, ok := backup.DamagedAOF(lines)
	if !ok || rt.backupEngine == nil || !rt.aof.begin(id, file) {
		return
	}
	leave := ""
	defer func() { rt.aof.end(id, leave) }()
	rt.aof.one.Lock()
	defer rt.aof.one.Unlock()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Minute)
	defer cancel()
	cut, err := rt.backupEngine.RepairAOF(ctx, id, file)
	if err != nil {
		if errors.Is(err, backup.ErrAOFNotUnwritten) {
			leave = file
		}
		rt.log.Warn("the database can't load its append-only file", "workload", id, "file", file, "err", err)
		return
	}
	rt.log.Warn("cut the unwritten end off a database's append-only file; it was left by a power failure", "workload", id, "file", file, "bytes", cut)
	// Docker waits up to a minute between restarts; the database is needed now.
	cs, err := rt.docker.ListContainers(ctx, map[string]string{names.LabelWorkload: string(id)})
	if err != nil {
		return
	}
	if c := docker.PickWorkload(cs, id); c != nil && (!c.Running() || c.Restarting()) {
		if err = rt.docker.StopContainer(ctx, c.ID, time.Second); err == nil {
			err = rt.docker.StartContainer(ctx, c.ID)
		}
		if err != nil {
			rt.log.Warn("the repaired database was not started; Docker's next restart does it", "workload", id, "err", err)
		}
	}
}
