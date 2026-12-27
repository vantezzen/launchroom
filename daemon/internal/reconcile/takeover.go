package reconcile

import (
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// A database that another server took over is killed (contract-2 §3.8):
// told to stop, it would write a last checkpoint into files the other server
// already uses. storage.TakenOver decides; this only carries it out.

// kill is one container to remove without a goodbye.
type kill struct {
	c     docker.Container
	taken storage.Taken
}

// killRecord is saved before the kill, so the event isn't lost with it.
type killRecord struct {
	Container string              `json:"container"`
	Event     state.WorkloadEvent `json:"event"`
	// Done: the container is gone and the event is on its way.
	Done bool `json:"done,omitempty"`
}

// takenOver picks the containers on volumes that were taken over out of a,
// launchroomd's own helpers included, and keeps d from starting new ones.
func (r *Reconciler) takenOver(ns *state.NodeState, d *Desired, a *Actual) []kill {
	if r.o.Storages == nil {
		return nil
	}
	var kills []kill
	for _, t := range r.o.Storages.TakenOver(ns, a.Volumes) {
		on := func(c docker.Container) bool {
			return slices.Contains(c.Volumes, string(t.Name)) && !slices.ContainsFunc(kills, func(k kill) bool { return k.c.ID == c.ID })
		}
		for _, c := range slices.Concat(a.Containers, a.Helpers) {
			if on(c) {
				kills = append(kills, kill{c: c, taken: t})
			}
		}
		for i := range d.Workloads {
			w := &d.Workloads[i]
			if w.Gate == nil && slices.ContainsFunc(w.Spec.Mounts, func(m state.Mount) bool { return m.Volume == t.Volume }) {
				w.Gate = &storage.NotReadyError{Storage: t.Storage, State: state.StorageReady, Code: state.FailureStorageClaimed, Message: "waiting: another server took over this data", ClaimedBy: t.By}
			}
		}
	}
	a.Containers = slices.DeleteFunc(a.Containers, func(c docker.Container) bool {
		return slices.ContainsFunc(kills, func(k kill) bool { return k.c.ID == c.ID })
	})
	return kills
}

// killAll starts the kills and waits for them a moment. One that doesn't end
// is reported, and tried again by the next pass.
func (r *Reconciler) killAll(ctx context.Context, kills []kill) error {
	limit := time.After(r.remoteWait)
	var works []remoteAction
	for _, k := range kills {
		w := r.beside(ctx, "kill "+k.c.ID, func(ctx context.Context) error { return r.kill(ctx, k) })
		works = append(works, remoteAction{Action{Kind: RemoveContainer, Workload: k.c.Workload(), ContainerID: k.c.ID, Reason: "taken over by another server"}, w})
	}
	var errs []error
	for _, x := range works {
		err := errors.New("a database that another server took over is still running")
		if x.w != nil {
			select {
			case <-x.w.done:
				err = x.w.err
			case <-limit:
				limit = closedTime
				r.leave(x.w)
			case <-ctx.Done():
				r.leave(x.w)
			}
		}
		if err != nil {
			r.passError(x.a, err)
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

var closedTime = func() <-chan time.Time { c := make(chan time.Time); close(c); return c }()

func (r *Reconciler) kill(ctx context.Context, k kill) error {
	id := k.c.Workload()
	r.o.Log.Warn("killing a container: another server took its database over", "container", k.c.Name, "volume", k.taken.Name, "by", k.taken.By, "epoch", k.taken.Epoch, "way", k.taken.Way)
	if id != "" && k.c.Running() {
		ev := state.WorkloadEvent{
			Workload: id, Kind: state.EventStopped, Reason: state.ReasonTakenOver, Message: "another server took this database over",
			Takeover: &state.EventTakeover{Volume: k.taken.Volume, By: k.taken.By, Epoch: k.taken.Epoch, Way: k.taken.Way},
			Output:   r.tailRun(ctx, k.c.ID, runBounds{since: k.c.StartedAt}),
		}
		r.planKill(k.c.ID, ev)
	}
	r.markStopping(k.c.ID)
	if err := r.o.Docker.RemoveContainer(ctx, k.c.ID); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return err
	}
	r.killed(k.c.ID)
	return nil
}

func (r *Reconciler) killsFile() string {
	if r.o.MarksFile == "" {
		return ""
	}
	return filepath.Join(filepath.Dir(r.o.MarksFile), "takeovers.json")
}

// loadKills brings back the events that weren't delivered before a restart.
func (r *Reconciler) loadKills() {
	if r.killsFile() == "" {
		return
	}
	b, err := os.ReadFile(r.killsFile())
	if err == nil {
		err = json.Unmarshal(b, &r.kills)
	}
	if err != nil {
		if !errors.Is(err, fs.ErrNotExist) {
			r.o.Log.Warn("the saved takeovers can't be read", "err", err)
		}
		r.kills = nil
		return
	}
	for i := range r.kills {
		if k := &r.kills[i]; k.Done {
			r.emitLocked(k.Event)
			k.Event.Seq = r.events.last
		}
	}
}

func (r *Reconciler) saveKillsLocked() {
	if r.killsFile() == "" {
		return
	}
	b, err := json.Marshal(r.kills)
	if err == nil {
		err = atomicfile.Write(r.killsFile(), b, 0o600)
	}
	if err != nil {
		r.o.Log.Warn("a takeover wasn't saved", "err", err)
	}
}

// planKill saves the event of a kill that is about to happen, once.
func (r *Reconciler) planKill(container string, ev state.WorkloadEvent) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if slices.ContainsFunc(r.kills, func(k killRecord) bool { return k.Container == container }) {
		return
	}
	if ev.At, ev.Deployment = r.o.Now().UTC(), r.marks[ev.Workload].deployment; r.ns != nil {
		if s := r.ns.Workload(ev.Workload); s != nil {
			ev.Deployment = s.Deployment
		}
	}
	r.kills = append(r.kills, killRecord{Container: container, Event: ev})
	r.saveKillsLocked()
}

// killed sends the event of a container that is gone.
func (r *Reconciler) killed(container string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	for i := range r.kills {
		if k := &r.kills[i]; k.Container == container && !k.Done {
			k.Event.At = r.o.Now().UTC()
			r.emitLocked(k.Event)
			k.Event.Seq, k.Done = r.events.last, true
			r.saveKillsLocked()
		}
	}
}

// settleKills sends the events of containers that went without an answer
// to the kill, or while launchroomd was restarting.
func (r *Reconciler) settleKills(a Actual) {
	r.mu.Lock()
	var gone []string
	for _, k := range r.kills {
		if !k.Done && !slices.ContainsFunc(a.Containers, func(c docker.Container) bool { return c.ID == k.Container }) {
			gone = append(gone, k.Container)
		}
	}
	r.mu.Unlock()
	for _, id := range gone {
		r.killed(id)
	}
}

// killsDeliveredLocked forgets the kills whose event a report delivered.
func (r *Reconciler) killsDeliveredLocked(upTo uint64) {
	n := len(r.kills)
	if r.kills = slices.DeleteFunc(r.kills, func(k killRecord) bool { return k.Done && k.Event.Seq <= upTo }); len(r.kills) != n {
		r.saveKillsLocked()
	}
}
