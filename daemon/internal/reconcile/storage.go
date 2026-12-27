package reconcile

import (
	"context"
	"errors"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// Services on a storage (D170, contract §7): a container is only created
// and started while the disk its data is on is there. A running one is never
// stopped because of its disk, and a waiting one starts when the disk is back.

// Storages is what the reconciler needs from storage.Manager.
type Storages interface {
	// Gate says from the last check why a volume can't be used (no I/O).
	Gate(ns *state.NodeState, v state.VolumeSpec) *storage.NotReadyError
	// Ready looks at the disk again unless that just happened.
	Ready(ctx context.Context, v state.VolumeSpec) error
	EnsureVolume(ctx context.Context, id state.StorageID, name string, labels map[string]string) error
	Delete(ctx context.Context, d state.VolumeDeletion) (state.VolumeDeletionOutcome, string)
	// Working: a helper may be writing into the volume.
	Working(name string) bool
	// Outdated: the volume names an earlier address of its network storage.
	Outdated(v docker.Volume) bool
	// TakenOver are the databases another server took over.
	TakenOver(ns *state.NodeState, vols []docker.Volume) []storage.Taken
}

var errNoStorages = &storage.NotReadyError{Code: state.FailureStorageMissing, Message: "this server can't use storages"}

// gates are the declared volumes that can't be used now.
func (r *Reconciler) gates(ns *state.NodeState) map[state.VolumeID]*storage.NotReadyError {
	out := map[state.VolumeID]*storage.NotReadyError{}
	for _, v := range ns.Volumes {
		if v.Storage == "" {
			continue
		}
		if r.o.Storages == nil {
			out[v.ID] = errNoStorages
		} else if err := oneServerOnly(ns, v); err != nil {
			out[v.ID] = err
		} else if err := r.o.Storages.Gate(ns, v); err != nil {
			out[v.ID] = err
		}
	}
	return out
}

// oneServerOnly refuses a claim several servers may have at once on the files
// of a database. NodeState.Validate already refuses what launchroom manages;
// this also knows the engines by their images.
func oneServerOnly(ns *state.NodeState, v state.VolumeSpec) *storage.NotReadyError {
	if v.Claim == nil || v.Claim.Mode != state.ClaimShared {
		return nil
	}
	for i := range ns.Workloads {
		w := &ns.Workloads[i]
		if w.EngineImage() && slices.ContainsFunc(w.Mounts, func(m state.Mount) bool { return m.Volume == v.ID }) {
			return &storage.NotReadyError{
				Storage: v.Storage, State: state.StorageReady, Code: state.FailureStorageClaimed,
				Message: "waiting: a database's files can only be used by one server at a time, and this volume is set to several",
			}
		}
	}
	return nil
}

func gateOf(s *state.WorkloadSpec, gates map[state.VolumeID]*storage.NotReadyError) *storage.NotReadyError {
	for _, m := range s.Mounts {
		if g := gates[m.Volume]; g != nil {
			return g
		}
	}
	return nil
}

// storageReady checks the disks of a workload right before a start.
func (r *Reconciler) storageReady(ctx context.Context, ns *state.NodeState, s *state.WorkloadSpec) error {
	if ns == nil || s == nil {
		return nil
	}
	for _, m := range s.Mounts {
		v, ok := ns.Volume(m.Volume)
		if !ok || v.Storage == "" {
			continue
		}
		if r.o.Storages == nil {
			return errNoStorages
		}
		if err := oneServerOnly(ns, v); err != nil {
			return err
		}
		if err := r.o.Storages.Ready(ctx, v); err != nil {
			return err
		}
	}
	return nil
}

// storageWaiting records why a workload waits for its disk. It isn't broken,
// so its deployment isn't failed, except when the volume's folder is gone
// from a disk that is there: waiting doesn't bring that back.
func (r *Reconciler) storageWaiting(id state.WorkloadID, err error) bool {
	var nr *storage.NotReadyError
	switch {
	case errors.As(err, &nr):
	case docker.StartFailure(err) == state.FailureStorageMissing:
		nr = &storage.NotReadyError{Code: state.FailureStorageMissing, Message: "waiting for its disk: Docker can't mount it"}
	default:
		return false
	}
	phase := state.PhasePending
	if nr.State == state.StorageReady && nr.Code == state.FailureStorageMismatch {
		phase = state.PhaseFailed
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if n, ok := r.book[id]; ok && n.phase == phase && n.failure == nr.Code && n.claimedBy == nr.ClaimedBy && n.message == state.Clip(nr.Message, state.MaxStatusLen) {
		return true // keeps the time it started waiting
	}
	r.book[id] = note{phase: phase, message: state.Clip(nr.Message, state.MaxStatusLen), at: r.o.Now(), failure: nr.Code, claimedBy: nr.ClaimedBy}
	return true
}

// ---- restarts launchroomd does itself ----

// Containers on a storage of kind mount run with Docker's restart policy
// "no", because Docker would start them on an empty folder when the mount is
// gone. launchroomd applies the workload's own policy with Docker's rhythm.
const (
	restartFirst  = time.Second
	restartMost   = time.Minute
	restartStable = 10 * time.Minute
)

type restartBook struct {
	// count are the starts after an exit, delay the wait before the next.
	count int
	delay time.Duration
	// at is the exit the wait was planned for.
	at time.Time
}

// ownRestart: launchroomd restarts this workload, not Docker.
func ownRestart(ns *state.NodeState, s *state.WorkloadSpec) bool {
	for _, m := range s.Mounts {
		if v, ok := ns.Volume(m.Volume); ok && docker.RefOf(ns, v).NoRestart {
			return true
		}
	}
	return false
}

func (r *Reconciler) ownRestartOf(id state.WorkloadID) (*state.WorkloadSpec, bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.ns == nil {
		return nil, false
	}
	s := r.ns.Workload(id)
	return s, s != nil && ownRestart(r.ns, s)
}

// wantsRestart is the workload's restart policy for an exited container.
func wantsRestart(c docker.Container, p state.RestartPolicy, stoppedByUs bool) bool {
	switch p {
	case state.RestartAlways, state.RestartUnlessStopped:
		return true
	case state.RestartOnFailure:
		return c.ExitCode != 0 && !stoppedByUs
	}
	return false
}

// restartAt is when an exited container may start again (zero: now). An exit
// seen the first time doubles the wait; ten minutes of running reset it.
func (r *Reconciler) restartAt(c docker.Container) time.Time {
	r.mu.Lock()
	defer r.mu.Unlock()
	if c.State != docker.StateExited || r.stoppedByUsLocked(c.ID, c.FinishedAt) {
		return time.Time{}
	}
	b := r.restarts[c.ID]
	if !b.at.Equal(c.FinishedAt) {
		if b.delay = min(b.delay*2, restartMost); b.delay == 0 || c.FinishedAt.Sub(c.StartedAt) >= restartStable {
			b.delay = restartFirst
		}
		b.at = c.FinishedAt
		r.restarts[c.ID] = b
	}
	return b.at.Add(b.delay)
}

// restarted counts a start launchroomd did in Docker's place.
func (r *Reconciler) restarted(id string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if b, ok := r.restarts[id]; ok {
		b.count++
		r.restarts[id] = b
	}
}

// countRestarts makes launchroomd's restarts look like Docker's to
// everything that reads the count (crash loops, events, the report).
func (r *Reconciler) countRestartsLocked(c *docker.Container) {
	c.RestartCount += r.restarts[c.ID].count
}

// again asks for another pass when the next restart is due.
func (r *Reconciler) again(at, now time.Time) {
	if r.o.Kick != nil {
		time.AfterFunc(max(at.Sub(now), 0)+50*time.Millisecond, r.o.Kick)
	}
}

// ---- deletions on a storage ----

// deleteOnStorage empties a folder in the background: that can take minutes,
// and the rest of the desired state must not wait for it. ok=false while it
// runs; the outcome is there in a later pass.
func (r *Reconciler) deleteOnStorage(ctx context.Context, d state.VolumeDeletion, ownerless bool) (res state.VolumeDeletionResult, ok bool) {
	name := string(d.Name)
	r.mu.Lock()
	defer r.mu.Unlock()
	if done, have := r.emptied[name]; have {
		delete(r.emptied, name)
		return done, true
	}
	if r.emptying[name] {
		return res, false
	}
	r.emptying[name] = true
	if ownerless {
		r.logOwnerless(d)
	}
	ctx = context.WithoutCancel(ctx)
	go func() {
		out, msg := r.o.Storages.Delete(ctx, d)
		r.mu.Lock()
		delete(r.emptying, name)
		r.emptied[name] = state.VolumeDeletionResult{ID: d.ID, Name: d.Name, At: r.o.Now().UTC(), Outcome: out, Message: msg}
		r.mu.Unlock()
		if r.o.Kick != nil && (out == state.VolumeDeleted || out == state.VolumeAbsent) {
			r.o.Kick()
		}
	}()
	return res, false
}

// volumeLabels are the labels of a volume the reconciler creates.
func (r *Reconciler) volumeLabels(a Action) map[string]string {
	labels := docker.ManagedLabels(string(r.o.ServerID))
	labels[names.LabelVolume] = string(a.Volume.ID)
	// An owner-less (prepared) volume records no service: the first
	// workload that mounts it may (volumeMountError).
	if a.VolumeOwner.Service != "" {
		labels[names.LabelService] = string(a.VolumeOwner.Service)
		labels[names.LabelEnvironment] = string(a.VolumeOwner.Environment)
	}
	if a.Volume.Storage != "" {
		labels[names.LabelStorage] = string(a.Volume.Storage)
	}
	return labels
}

func (r *Reconciler) createVolume(ctx context.Context, a Action) error {
	labels := r.volumeLabels(a)
	if a.Volume.Storage == "" {
		return r.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: string(a.Volume.Name), Labels: labels})
	}
	if r.o.Storages == nil {
		return errNoStorages
	}
	return r.o.Storages.EnsureVolume(ctx, a.Volume.Storage, string(a.Volume.Name), labels)
}
