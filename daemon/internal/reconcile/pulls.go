package reconcile

import (
	"context"
	"errors"
	"maps"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Image pulls run in the background (D68, docs/04 §11). A pass that needs
// an image starts its pull and waits for it at most PullWait: a quick pull
// (most of them) creates the workloads in the same pass; a slow or stuck
// one goes on in the background while the pass converges everything else,
// and the pass after it ends creates the workloads that waited (OnPullDone
// kicks it). A pass starts all its pulls together and waits for them once:
// one image downloads while another unpacks. Until then they are reported as
// pulling, with the pull's progress and the time it last moved, so the
// dashboard can tell a slow download from a stuck one.

// DefaultPullWait is how long a pass waits for a pull it started.
const DefaultPullWait = 15 * time.Second

// bgPull is one image pull in flight.
type bgPull struct {
	cancel context.CancelCauseFunc
	done   chan struct{}
	err    error // set before done is closed
}

// failed reports whether the pull ended with an error.
func (b *bgPull) failed() bool {
	select {
	case <-b.done:
		return b.err != nil
	default:
		return false
	}
}

// A failed pull is tried again after a pause that doubles each time, or at
// once when the desired state changed ("Deploy again"). Its end starts a
// pass, so without the pause an image that is gone was asked for again every
// few seconds, which kept a small server's CPU busy (D194).
const (
	pullRetryFirst = 5 * time.Second
	pullRetryMax   = time.Minute
)

// failedPull is an image's last pull, which failed.
type failedPull struct {
	bg      *bgPull
	pause   time.Duration
	retryAt time.Time
	version int64 // of the desired state it was pulled for
}

// startPull starts the background pull of image, or joins the one in flight.
func (r *Reconciler) startPull(ctx context.Context, image state.ImageRef) *bgPull {
	r.mu.Lock()
	defer r.mu.Unlock()
	bg, ok := r.pulls[image]
	if !ok {
		bg = r.early[image]
		delete(r.early, image)
		if bg == nil || bg.failed() {
			if last := r.pullFailed[image]; last != nil && r.o.Now().Before(last.retryAt) && r.ns != nil && r.ns.Version == last.version {
				return last.bg
			}
			bg = r.newPull(ctx, image)
		}
		r.pulls[image] = bg
	}
	return bg
}

func (r *Reconciler) newPull(ctx context.Context, image state.ImageRef) *bgPull {
	pctx, cancel := context.WithCancelCause(context.WithoutCancel(ctx))
	bg := &bgPull{cancel: cancel, done: make(chan struct{})}
	go r.runPull(pctx, image, bg)
	return bg
}

// PullEarly downloads an image this server just built before a desired state
// asks for it, when the server runs an older image of the same app: the new
// one goes live here next, and the download runs while the dashboard decides.
// The pass that needs the image joins the download. Safe from any goroutine.
func (r *Reconciler) PullEarly(ctx context.Context, image state.ImageRef) {
	repo, _, _ := strings.Cut(string(image), "@")
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.ns == nil || r.pulls[image] != nil || r.early[image] != nil {
		return
	}
	if !slices.ContainsFunc(r.ns.Workloads, func(w state.WorkloadSpec) bool { return strings.HasPrefix(string(w.Image), repo+"@") }) {
		return
	}
	clear(r.early) // one that nothing asked for, such as a cancelled deployment's
	r.early[image] = r.newPull(ctx, image)
}

// passPulls are the pulls one pass started or joined. The pass waits for
// these and never looks them up again: one abandoned meanwhile would be
// started a second time.
type passPulls struct {
	of     map[state.ImageRef]*bgPull
	waited <-chan struct{} // closes once the pass waited PullWait, or ends
}

// startPulls marks the plan's images as pulling and starts all their pulls.
func (r *Reconciler) startPulls(ctx context.Context, p Plan) *passPulls {
	pp := &passPulls{of: map[state.ImageRef]*bgPull{}}
	for _, a := range p.Actions {
		if a.Kind == PullImage {
			r.markPulling(p, a.Image)
			pp.of[a.Image] = r.startPull(ctx, a.Image)
		}
	}
	wctx, cancel := context.WithTimeout(ctx, r.o.PullWait)
	context.AfterFunc(wctx, cancel)
	pp.waited = wctx.Done()
	return pp
}

// pull waits for the pass's pull of image until the pass waited PullWait.
// done=false means it is still running; once it ended, the next call returns
// its outcome and forgets it, so a failed pull is tried again by a later pass.
func (r *Reconciler) pull(image state.ImageRef, pulls *passPulls) (done bool, err error) {
	bg := pulls.of[image]
	select {
	case <-bg.done:
	case <-pulls.waited:
		select {
		case <-bg.done: // ended while the pass waited for another one
		default:
			return false, nil
		}
	}
	r.mu.Lock()
	if r.pulls[image] == bg {
		delete(r.pulls, image)
	}
	r.mu.Unlock()
	return true, bg.err
}

func (r *Reconciler) runPull(ctx context.Context, image state.ImageRef, bg *bgPull) {
	pctx := docker.WithPullProgress(ctx, func(pp docker.PullProgress) { r.pullProgress(image, pp) })
	err := r.o.Docker.PullImage(pctx, string(image))
	if cause := context.Cause(ctx); err != nil && cause != nil && !errors.Is(cause, context.Canceled) {
		err = cause
	}
	bg.err = err
	if err != nil {
		r.o.Log.Warn("image pull failed", "image", image, "err", err)
	}
	r.mu.Lock()
	switch {
	case err == nil || errors.Is(err, errPullAbandoned):
		delete(r.pullFailed, image)
	default:
		f := &failedPull{bg: bg, pause: pullRetryFirst}
		if last := r.pullFailed[image]; last != nil {
			f.pause = min(last.pause*2, pullRetryMax)
		}
		f.retryAt = r.o.Now().Add(f.pause)
		if r.ns != nil {
			f.version = r.ns.Version
		}
		r.pullFailed[image] = f
		time.AfterFunc(f.pause, r.o.OnPullDone) // the pass that tries again
	}
	close(bg.done)
	unasked := r.early[image] == bg
	r.mu.Unlock()
	bg.cancel(nil)
	if !unasked {
		// The workloads waiting for it are created by the next pass.
		r.o.OnPullDone()
	}
}

// waitingFor lists the desired workloads that need image (r.mu held).
func (r *Reconciler) waitingFor(image state.ImageRef) []state.WorkloadID {
	if r.ns == nil {
		return nil
	}
	var ids []state.WorkloadID
	for i := range r.ns.Workloads {
		if r.ns.Workloads[i].Image == image {
			ids = append(ids, r.ns.Workloads[i].ID)
		}
	}
	return ids
}

// errPullAbandoned is the cause of a pull AbandonPulls cancelled.
var errPullAbandoned = errors.New("pull abandoned: no desired workload uses the image any more")

// AbandonPulls cancels the image pulls in flight that ns, a newer desired
// state, no longer needs: a workload taken out of the desired state (a
// cancelled deployment, a stopped service, a service held for an import or
// a restore, docs/14 §12.5) must not keep downloading. Safe from any
// goroutine; returns whether a pull was abandoned.
func (r *Reconciler) AbandonPulls(ns *state.NodeState) bool {
	if ns == nil {
		return false
	}
	needed := map[state.ImageRef]bool{}
	for i := range ns.Workloads {
		needed[ns.Workloads[i].Image] = true
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	maps.DeleteFunc(r.pullFailed, func(image state.ImageRef, _ *failedPull) bool { return !needed[image] })
	abandoned := false
	for image, bg := range r.pulls {
		select {
		case <-bg.done:
			continue
		default:
		}
		if needed[image] {
			continue
		}
		r.o.Log.Info("abandoning pull: no desired workload uses the image any more", "image", image, "version", ns.Version)
		bg.cancel(errPullAbandoned)
		delete(r.pulls, image)
		abandoned = true
	}
	return abandoned
}
