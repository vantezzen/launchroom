package reconcile

import (
	"context"
	"errors"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
)

// Work on a network storage (D170). While a share doesn't answer, Docker's
// calls about a container on it end after their timeout at best, and Docker
// carries them out later all the same. So this work runs beside the pass,
// one piece per workload: a pass waits for it a moment, goes on with
// everything else, and looks at what is really there next time.

// defaultRemoteWait is how long one pass waits for all of this work together.
const defaultRemoteWait = 20 * time.Second

// besideWork is one piece of work beside the pass.
type besideWork struct {
	done chan struct{}
	err  error // set before done is closed
	left bool  // guarded by Reconciler.mu: the pass went on without it
}

// beside starts work under key unless some is still running there (nil then).
func (r *Reconciler) beside(ctx context.Context, key string, work func(context.Context) error) *besideWork {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.slow[key] != nil {
		return nil
	}
	w := &besideWork{done: make(chan struct{})}
	r.slow[key] = w
	ctx = context.WithoutCancel(ctx)
	go func() {
		w.err = work(ctx)
		r.mu.Lock()
		delete(r.slow, key)
		left := w.left
		r.mu.Unlock()
		close(w.done)
		if left && r.o.Kick != nil {
			r.o.Kick()
		}
	}()
	return w
}

// leave goes on without w. It returns false when w ended after all.
func (r *Reconciler) leave(w *besideWork) bool {
	select {
	case <-w.done:
		return false
	default:
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	w.left = true
	return true
}

var errRemoteWaits = &storage.NotReadyError{State: state.StorageMissing, Code: state.FailureStorageMissing, Message: "waiting for its network storage"}

// remoteWaiting: a create or start on a network storage that got no answer,
// or that Docker couldn't mount, waits. Nothing is wrong with the workload.
func (r *Reconciler) remoteWaiting(a Action, err error) bool {
	if !a.Remote || !noAnswer(err) && docker.StartFailure(err) != state.FailureMountFailed && !docker.IsNameTaken(err) {
		return false
	}
	r.o.Log.Warn("network storage doesn't answer", "action", a.String(), "err", err)
	return r.storageWaiting(a.Workload, errRemoteWaits)
}

// noAnswer: a call that wasn't refused but not finished either. "did not
// receive an exit event" is Docker's answer when a process can't be killed
// because it waits for the share.
func noAnswer(err error) bool {
	return errors.Is(err, context.DeadlineExceeded) || strings.Contains(err.Error(), "did not receive an exit event")
}

// remotePass is the work beside one pass.
type remotePass struct {
	r     *Reconciler
	fail  func(Action, error)
	limit <-chan time.Time
	over  bool
	// steps are the actions of each workload, in their order.
	steps              map[state.WorkloadID][]Action
	started            map[state.WorkloadID]bool
	volumes, workloads []remoteAction
}

type remoteAction struct {
	a Action
	w *besideWork // nil: an earlier pass's work still runs
}

func (r *Reconciler) remotePass(p Plan, fail func(Action, error)) *remotePass {
	rp := &remotePass{r: r, fail: fail, steps: map[state.WorkloadID][]Action{}, started: map[state.WorkloadID]bool{}}
	for _, a := range p.Actions {
		if a.Remote && a.Workload != "" {
			rp.steps[a.Workload] = append(rp.steps[a.Workload], a)
		}
	}
	return rp
}

// wait waits for w within what is left of the pass's time.
func (rp *remotePass) wait(ctx context.Context, w *besideWork) bool {
	if w == nil {
		return false
	}
	if rp.limit == nil {
		rp.limit = time.After(rp.r.remoteWait)
	}
	if !rp.over {
		select {
		case <-w.done:
			return true
		case <-rp.limit:
			rp.over = true
		case <-ctx.Done():
		}
	}
	return !rp.r.leave(w)
}

// volume creates a volume on a network storage.
func (rp *remotePass) volume(ctx context.Context, a Action) {
	w := rp.r.beside(ctx, "volume "+string(a.Volume.Name), func(ctx context.Context) error { return rp.r.createVolume(ctx, a) })
	rp.volumes = append(rp.volumes, remoteAction{a, w})
}

// volumesDone adds the volumes that aren't there to failed, with the reason.
func (rp *remotePass) volumesDone(ctx context.Context, failed map[string]error) {
	for _, v := range rp.volumes {
		switch {
		case !rp.wait(ctx, v.w):
			failed[string(v.a.Volume.Name)] = errRemoteWaits
		case v.w.err != nil:
			failed[string(v.a.Volume.Name)] = v.w.err
			rp.fail(v.a, v.w.err)
		}
	}
	rp.volumes = nil
}

// run carries out all steps of a's workload, in their order, once.
func (rp *remotePass) run(ctx context.Context, a Action, do func(context.Context, Action) bool) {
	if rp.started[a.Workload] {
		return
	}
	rp.started[a.Workload] = true
	steps := rp.steps[a.Workload]
	w := rp.r.beside(ctx, workKey(a.Workload), func(ctx context.Context) error {
		for _, s := range steps {
			if !do(ctx, s) {
				break // what is really there decides about the rest, next time
			}
		}
		return nil
	})
	rp.workloads = append(rp.workloads, remoteAction{a, w})
}

// finish waits for the workloads' steps.
func (rp *remotePass) finish(ctx context.Context) {
	for _, x := range rp.workloads {
		if rp.wait(ctx, x.w) || ctx.Err() != nil {
			continue
		}
		if !x.a.Undesired {
			rp.r.storageWaiting(x.a.Workload, errRemoteWaits)
		}
		rp.fail(x.a, errRemoteWaits)
	}
	rp.workloads = nil
}

func workKey(id state.WorkloadID) string { return "workload " + string(id) }

// errorList collects errors of a pass and of the work beside it.
type errorList struct {
	mu   sync.Mutex
	errs []error
}

func (l *errorList) add(err error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.errs = append(l.errs, err)
}

func (l *errorList) join() error {
	l.mu.Lock()
	defer l.mu.Unlock()
	return errors.Join(l.errs...)
}

// busyLocked: work beside the pass has the workload. It needs r.mu.
func (r *Reconciler) busyLocked(id state.WorkloadID) bool { return r.slow[workKey(id)] != nil }
