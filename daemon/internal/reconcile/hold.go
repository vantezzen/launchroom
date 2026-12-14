package reconcile

import (
	"context"
	"errors"
	"sync"

	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Held workloads (D161): a task that replaces a workload's data while
// launchroomd keeps it in the desired state (a Meilisearch dump is loaded
// only by a fresh process on a stopped database) holds the workload
// stopped. While held, the reconciler creates its container stopped and
// never starts it; the status says "loading data" instead of "exited".
// The release starts the container again.

type holdBook struct {
	mu   sync.Mutex
	held map[state.WorkloadID]int
}

func (h *holdBook) is(id state.WorkloadID) bool {
	h.mu.Lock()
	defer h.mu.Unlock()
	return h.held[id] > 0
}

func (h *holdBook) add(id state.WorkloadID, d int) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if h.held == nil {
		h.held = map[state.WorkloadID]int{}
	}
	h.held[id] += d
	if h.held[id] <= 0 {
		delete(h.held, id)
	}
}

// HoldStopped stops a desired workload's container (a launchroom stop, not
// a crash) and keeps it stopped until release, which starts it again.
func (r *Reconciler) HoldStopped(ctx context.Context, id state.WorkloadID) (func(context.Context) error, error) {
	r.holds.add(id, 1)
	c, spec, err := r.containerOf(ctx, id)
	if err != nil && !errors.Is(err, hibernate.ErrNoContainer) {
		r.holds.add(id, -1)
		return nil, err
	}
	if err == nil && c.Running() {
		r.markStopping(c.ID)
		if err := r.o.Docker.StopContainer(ctx, c.ID, stopGrace(c, r.o.StopGrace)); err != nil {
			r.holds.add(id, -1)
			return nil, err
		}
		r.emit(state.WorkloadEvent{Workload: id, Deployment: spec.Deployment, Kind: state.EventStopped, Reason: state.ReasonDataLoad, Output: r.lastRun(ctx, c.ID)})
		r.o.OnProgress()
	}
	var once sync.Once
	return func(ctx context.Context) error {
		var err error
		once.Do(func() {
			r.holds.add(id, -1)
			if r.holds.is(id) {
				return
			}
			if _, serr := r.StartMember(ctx, id); serr != nil && !errors.Is(serr, hibernate.ErrNoContainer) {
				err = serr
			}
		})
		return err
	}, nil
}
