package reconcile

import (
	"context"
	"errors"
	"fmt"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Hibernation is the hibernation controller as the reconciler sees it
// (docs/24 §4.6). Its methods are never called with r.mu held: the
// controller calls back into the reconciler (resolve) under its own lock.
type Hibernation interface {
	// SetNodeState takes the groups of ns (start of every pass).
	SetNodeState(ns *state.NodeState)
	// SuppressedSet are the members whose container stays stopped.
	SuppressedSet() map[state.WorkloadID]bool
	// SettlingSet are the members liveness restarts skip.
	SettlingSet() map[state.WorkloadID]bool
	// Created: a suppressed member's container was created stopped.
	Created(id state.WorkloadID)
	// Observed takes the facts of a finished pass.
	Observed(facts map[state.WorkloadID]hibernate.Fact, resolve ingress.Resolver)
	// ScheduleWake wakes the stages below a due scheduled member (false:
	// skip the run).
	ScheduleWake(ctx context.Context, id state.WorkloadID) bool
	// Member reports a workload's group.
	Member(id state.WorkloadID) (state.HibernationKey, int, bool)
}

// asleepMode wraps the run mode of a member whose group sleeps: a new
// container is created stopped and an existing one isn't started; the wake
// starts it in its stage (docs/24 §4.6).
type asleepMode struct{ runMode }

func (asleepMode) createOnly() bool                                      { return true }
func (asleepMode) wantsStart(docker.Container, state.RestartPolicy) bool { return false }

func (r *Reconciler) suppressed() map[state.WorkloadID]bool {
	if r.o.Hibernation == nil {
		return nil
	}
	return r.o.Hibernation.SuppressedSet()
}

// hibernationFacts are the facts of this pass for the controller.
func (r *Reconciler) hibernationFacts() map[state.WorkloadID]hibernate.Fact {
	_, statuses, _ := r.Snapshot()
	phases := make(map[state.WorkloadID]state.WorkloadPhase, len(statuses))
	for _, s := range statuses {
		phases[s.ID] = s.Phase
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	out := make(map[state.WorkloadID]hibernate.Fact, len(phases))
	for id, ph := range phases {
		f := hibernate.Fact{Phase: ph}
		if o, ok := r.observed[id]; ok {
			f.Exists, f.Running, f.StartedAt = true, o.c.Running(), o.c.StartedAt
		}
		out[id] = f
	}
	return out
}

// containerOf returns a desired workload's container (the last
// observation's, inspected again) and its spec.
func (r *Reconciler) containerOf(ctx context.Context, id state.WorkloadID) (docker.Container, *state.WorkloadSpec, error) {
	r.mu.Lock()
	var spec *state.WorkloadSpec
	if r.ns != nil {
		if s := r.ns.Workload(id); s != nil {
			c := *s
			spec = &c
		}
	}
	o, ok := r.observed[id]
	r.mu.Unlock()
	if spec == nil {
		return docker.Container{}, nil, fmt.Errorf("workload %s is not desired", id)
	}
	if !ok {
		// Maybe created after the last observation.
		cs, err := r.o.Docker.ListContainers(ctx, nil)
		if err != nil {
			return docker.Container{}, spec, err
		}
		c, found := docker.WorkloadContainers(cs)[id]
		if !found {
			return docker.Container{}, spec, hibernate.ErrNoContainer
		}
		o.c = c
	}
	c, err := r.o.Docker.InspectContainer(ctx, o.c.ID)
	if errors.Is(err, docker.ErrNotFound) {
		return docker.Container{}, spec, hibernate.ErrNoContainer
	}
	return c, spec, err
}

// StopMember implements hibernate.Runtime: a launchroom stop (exited
// byLaunchroom, stopped {reason hibernated}, docs/24 §4.3 step 5).
func (r *Reconciler) StopMember(ctx context.Context, id state.WorkloadID) error {
	c, spec, err := r.containerOf(ctx, id)
	if errors.Is(err, hibernate.ErrNoContainer) {
		return nil
	}
	if err != nil {
		return err
	}
	if !c.Running() {
		return nil
	}
	r.markStopping(c.ID)
	if err := r.o.Docker.StopContainer(ctx, c.ID, stopGrace(c, r.o.StopGrace)); err != nil {
		return err
	}
	r.emit(state.WorkloadEvent{
		Workload: id, Deployment: spec.Deployment, Kind: state.EventStopped, Reason: state.ReasonHibernated,
		Output: r.lastRun(ctx, c.ID),
	})
	r.o.OnProgress()
	return nil
}

// StartMember implements hibernate.Runtime: it starts a member's existing
// container (through the network owner, which re-ensures its networks)
// and inspects it for its address.
func (r *Reconciler) StartMember(ctx context.Context, id state.WorkloadID) (hibernate.Started, error) {
	c, spec, err := r.containerOf(ctx, id)
	if err != nil {
		return hibernate.Started{}, err
	}
	if !c.Running() {
		r.mu.Lock()
		ns := r.ns
		r.mu.Unlock()
		if err := r.storageReady(ctx, ns, spec); err != nil {
			r.storageWaiting(id, err)
			return hibernate.Started{}, err
		}
		r.mu.Lock()
		var nets []state.NetworkSpec
		if r.ns != nil {
			for _, a := range spec.Networks {
				for _, n := range r.ns.Networks {
					if n.ID == a.Network {
						nets = append(nets, n)
					}
				}
			}
		}
		r.mu.Unlock()
		if err := r.o.Networks.StartContainer(ctx, c.ID, nets); err != nil {
			return hibernate.Started{}, fmt.Errorf("start: %w", err)
		}
		r.clearNote(id)
		if c, err = r.o.Docker.InspectContainer(ctx, c.ID); err != nil {
			return hibernate.Started{}, err
		}
	}
	s := hibernate.Started{ContainerID: c.ID, StartedAt: c.StartedAt}
	if len(spec.Networks) > 0 {
		r.mu.Lock()
		if r.ns != nil {
			for _, n := range r.ns.Networks {
				if n.ID == spec.Networks[0].Network {
					s.Addr = c.Networks[string(n.Name)]
				}
			}
		}
		r.mu.Unlock()
	}
	r.o.OnProgress()
	return s, nil
}

// AdoptHealth implements hibernate.Runtime.
func (r *Reconciler) AdoptHealth(_ state.WorkloadID, t health.Target) {
	if r.o.Health != nil {
		r.o.Health.Adopt(t)
	}
}

// scheduleWakes prepares due runs of scheduled members whose group isn't
// awake (docs/24 §4.6); it drops the runs whose stages didn't wake.
func (r *Reconciler) scheduleWakes(ctx context.Context, runs []dueRun) []dueRun {
	h := r.o.Hibernation
	if h == nil {
		return runs
	}
	out := runs[:0]
	for _, run := range runs {
		if _, _, member := h.Member(run.workload); member && !h.ScheduleWake(ctx, run.workload) {
			continue
		}
		out = append(out, run)
	}
	return out
}

var _ hibernate.Runtime = (*Reconciler)(nil)

// hibernatingPhase is the phase of a suppressed member's stopped container.
func hibernatingPhase(ws *state.WorkloadStatus, c docker.Container) {
	if c.State != docker.StateExited && c.State != docker.StateCreated {
		return
	}
	ws.Phase, ws.Message, ws.ExitCode, ws.Failure = state.PhaseHibernating, "", nil, nil
}
