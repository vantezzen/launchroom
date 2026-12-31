package reconcile

import (
	"context"
	"errors"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// slowTries is how often in a row Docker may leave a create or start
// without an answer before the workload counts as failed.
const slowTries = 5

// errCreateUnfinished: Docker didn't answer a create in time. It may still
// finish it, but the container then lacks its files and volume owners.
var errCreateUnfinished = errors.New("docker did not answer in time")

type slowCall struct {
	tries int
	// unfinished: a container that shows up now is removed, never started.
	unfinished bool
}

// dockerSlow keeps a workload waiting when Docker was too busy to answer a
// create or start (many deployments on a small server): the next pass tries
// again. It returns false for every other error, and after slowTries.
func (r *Reconciler) dockerSlow(ctx context.Context, a Action, err error) bool {
	if ctx.Err() != nil {
		return false
	}
	r.mu.Lock()
	s := r.unanswered[a.Workload]
	if !errors.Is(err, context.DeadlineExceeded) && (!s.unfinished || !docker.IsNameTaken(err)) {
		r.mu.Unlock()
		return false
	}
	s.tries++
	s.unfinished = s.unfinished || errors.Is(err, errCreateUnfinished)
	r.unanswered[a.Workload] = s
	r.mu.Unlock()
	if s.tries >= slowTries {
		return false
	}
	r.o.Log.Warn("Docker is slow to answer; trying again", "action", a.String(), "try", s.tries, "err", err)
	r.setNote(a.Workload, state.PhasePending, "waiting: Docker is busy")
	r.kick()
	return true
}

// unfinishedCreate reports whether the workload's container comes from a
// create that Docker finished after launchroomd stopped waiting for it.
func (r *Reconciler) unfinishedCreate(id state.WorkloadID) bool {
	r.mu.Lock()
	defer r.mu.Unlock()
	return r.unanswered[id].unfinished
}

func (r *Reconciler) createRemoved(id state.WorkloadID) {
	r.mu.Lock()
	defer r.mu.Unlock()
	s := r.unanswered[id]
	s.unfinished = false
	r.unanswered[id] = s
}

func (r *Reconciler) answered(id state.WorkloadID) {
	r.mu.Lock()
	defer r.mu.Unlock()
	delete(r.unanswered, id)
}

func (r *Reconciler) kick() {
	if r.o.Kick != nil {
		r.o.Kick()
	}
}
