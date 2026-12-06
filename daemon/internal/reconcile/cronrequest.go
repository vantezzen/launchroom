package reconcile

import (
	"context"
	"errors"
	"fmt"
	"net/netip"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/cronexpr"
	"github.com/vantezzen/launchroom/daemon/internal/cronrequest"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// "Request a path" crons (D139, NodeState.cronRequests): no container; at
// every due minute launchroomd sends one HTTP request to a serving, ready
// workload of the target app in the same environment on this server. The
// minute loop (RunDue) starts them; a run still going makes the next due
// minute skip, and Run now (task cron_request) shares that rule.

// HeaderOpener decrypts a cron request's sealed headers
// (sealed.OpenCronRequestHeaders bound to the daemon key).
type HeaderOpener func(spec *state.CronRequestSpec) (map[string]secret.Secret, error)

// Requester sends one cron request (cronrequest.Do; replaced in tests).
type Requester func(ctx context.Context, r cronrequest.Request) cronrequest.Result

// ErrCronRunning is Run now's failure while the previous run still goes.
var ErrCronRunning = errors.New("the previous run is still going")

// ErrCronUnknown is Run now's failure for a cron this server doesn't run.
var ErrCronUnknown = errors.New("this cron isn't on this server")

// cronBook is what launchroomd knows about its cron requests (r.mu held).
type cronBook struct {
	inflight map[state.WorkloadID]bool
	// lastKey is the wall-clock minute of each cron's last due run.
	lastKey map[state.WorkloadID]string
	last    map[state.WorkloadID]cronRun
	// headerErr is set while a cron's headers can't be opened.
	headerErr map[state.WorkloadID]string
	// known are the crons of the last status pass; removed are those that
	// left the NodeState since, reported as removed for a while.
	known   map[state.WorkloadID]bool
	removed map[state.WorkloadID]time.Time
}

type cronRun struct {
	at     time.Time
	result cronrequest.Result
}

func (b *cronBook) init() {
	if b.inflight == nil {
		b.inflight = map[state.WorkloadID]bool{}
		b.lastKey = map[state.WorkloadID]string{}
		b.last = map[state.WorkloadID]cronRun{}
		b.headerErr = map[state.WorkloadID]string{}
		b.known = map[state.WorkloadID]bool{}
		b.removed = map[state.WorkloadID]time.Time{}
	}
}

// dueCronRequest is one request RunDue sends.
type dueCronRequest struct {
	spec state.CronRequestSpec
	key  string
}

// dueCronRequests lists the cron requests due at now. It is pure. A minute
// is due once per cron (lastKey); a run still in flight makes it skip.
func dueCronRequests(specs []state.CronRequestSpec, lastKey map[state.WorkloadID]string, inflight map[state.WorkloadID]bool, now time.Time) (runs []dueCronRequest, skipped []string) {
	for i := range specs {
		s := specs[i]
		sched, err := cronexpr.Parse(string(s.Schedule.Cron))
		if err != nil {
			continue // refused by validation; never reached
		}
		loc, err := cronexpr.LoadLocation(string(s.Schedule.TimeZone))
		if err != nil {
			continue
		}
		at := now.In(loc)
		if !sched.Matches(at) {
			continue
		}
		key := cronexpr.WallKey(at)
		if last, ok := lastKey[s.ID]; ok && last >= key {
			continue
		}
		if inflight[s.ID] {
			skipped = append(skipped, fmt.Sprintf("%s: the previous request is still going", s.ID))
			continue
		}
		runs = append(runs, dueCronRequest{spec: s, key: key})
	}
	return runs, skipped
}

// cronTarget picks the workload a cron request goes to (r.mu held): a
// serving workload of the target service in the cron's environment on this
// server, with a port, running with an address and ready; the lowest id
// wins. This is the local policy floor: nothing else is ever addressed.
func (r *Reconciler) cronTargetLocked(spec *state.CronRequestSpec, asleep map[state.WorkloadID]bool) (netip.AddrPort, error) {
	var ids []state.WorkloadID
	hibernating := false
	for i := range r.ns.Workloads {
		w := &r.ns.Workloads[i]
		if w.Service != spec.Target || w.Environment != spec.Environment || w.Role != state.RoleServing || w.Port == nil || w.Schedule != nil {
			continue
		}
		if asleep[w.ID] {
			hibernating = true
			continue
		}
		o, ok := r.observed[w.ID]
		if !ok || !o.ip.IsValid() || !r.readyLocked(w, o) {
			continue
		}
		ids = append(ids, w.ID)
	}
	if len(ids) == 0 {
		if hibernating {
			return netip.AddrPort{}, errors.New("the app is hibernating on this server")
		}
		return netip.AddrPort{}, errors.New("the app has no running copy on this server")
	}
	slices.Sort(ids)
	w := r.ns.Workload(ids[0])
	return netip.AddrPortFrom(r.observed[w.ID].ip, uint16(*w.Port)), nil //nolint:gosec // validated 1-65535
}

// prepareCronLocked resolves the target and opens the headers of one run
// and marks it in flight (r.mu held). A spec whose headers can't be opened
// is never sent without them.
func (r *Reconciler) prepareCronLocked(spec *state.CronRequestSpec, timeout time.Duration, asleep map[state.WorkloadID]bool) (cronPrep, error) {
	p := cronPrep{spec: *spec, req: cronrequest.Request{Method: spec.Method, Path: spec.Path, Host: spec.Host, Timeout: timeout}}
	if spec.Headers != nil {
		if r.o.OpenHeaders == nil {
			r.cron.headerErr[spec.ID] = "this server can't open the request's headers"
			return p, errors.New(r.cron.headerErr[spec.ID])
		}
		h, err := r.o.OpenHeaders(spec)
		if err != nil {
			r.o.Log.Warn("cron request headers could not be opened", "cron", spec.ID, "err", err)
			r.cron.headerErr[spec.ID] = "the request's headers couldn't be opened; deploy the cron again"
			return p, errors.New(r.cron.headerErr[spec.ID])
		}
		p.req.Headers = h
	}
	delete(r.cron.headerErr, spec.ID)
	p.req.Addr, p.targetErr = r.cronTargetLocked(spec, asleep)
	r.cron.inflight[spec.ID] = true
	return p, nil
}

// cronPrep is one run ready to send; targetErr: no target, the outcome says why.
type cronPrep struct {
	spec      state.CronRequestSpec
	req       cronrequest.Request
	targetErr error
}

func (r *Reconciler) request() Requester {
	if r.o.Request != nil {
		return r.o.Request
	}
	return cronrequest.Do
}

// send runs one prepared request (target error: the outcome says so).
func (r *Reconciler) send(ctx context.Context, p cronPrep) cronrequest.Result {
	if p.targetErr != nil {
		return cronrequest.Result{CronRequestOutcome: state.CronRequestOutcome{Error: p.targetErr.Error()}}
	}
	return r.request()(ctx, p.req)
}

// runDueRequests sends every cron request due at now, each in its own
// goroutine (the minute loop doesn't wait for answers). It reports whether
// it started anything.
func (r *Reconciler) runDueRequests(ctx context.Context, now time.Time) bool {
	asleep := r.suppressed()
	r.mu.Lock()
	if r.ns == nil || len(r.ns.CronRequests) == 0 {
		r.mu.Unlock()
		return false
	}
	r.cron.init()
	runs, skipped := dueCronRequests(r.ns.CronRequests, r.cron.lastKey, r.cron.inflight, now)
	var starts []cronPrep
	for _, run := range runs {
		r.cron.lastKey[run.spec.ID] = run.key
		p, err := r.prepareCronLocked(&run.spec, run.spec.Timeout(), asleep)
		if err != nil {
			continue
		}
		starts = append(starts, p)
	}
	for _, msg := range skipped {
		r.o.Log.Warn("cron request skipped", "reason", msg)
	}
	for _, p := range starts {
		r.o.Log.Info("cron request", "cron", p.spec.ID, "method", p.spec.Method, "path", p.spec.Path)
		r.emitLocked(state.WorkloadEvent{Workload: p.spec.ID, Deployment: p.spec.Deployment, At: r.o.Now(), Kind: state.EventStarted})
	}
	r.mu.Unlock()
	for _, p := range starts {
		go r.finishScheduled(context.WithoutCancel(ctx), p)
	}
	if len(starts) > 0 {
		r.o.OnProgress()
	}
	return len(starts) > 0
}

// finishScheduled sends one scheduled request and reports its end.
func (r *Reconciler) finishScheduled(ctx context.Context, p cronPrep) {
	spec := p.spec
	started := r.o.Now()
	res := r.send(ctx, p)
	out := res.CronRequestOutcome
	ev := state.WorkloadEvent{Workload: spec.ID, Deployment: spec.Deployment, Request: &out}
	switch {
	case res.TimedOut:
		ev.Kind, ev.Reason = state.EventStopped, state.ReasonTimedOut
	default:
		code := 1
		if out.Succeeded() {
			code = 0
		}
		ev.Kind, ev.ExitCode = state.EventExited, &code
	}
	r.mu.Lock()
	r.cron.init()
	delete(r.cron.inflight, spec.ID)
	r.cron.last[spec.ID] = cronRun{at: started, result: res}
	ev.At = r.o.Now()
	r.emitLocked(ev)
	r.mu.Unlock()
	r.o.Log.Info("cron request finished", "cron", spec.ID, "status", out.Status, "durationMs", out.DurationMs, "error", out.Error)
	r.o.OnProgress()
}

// RunCronRequestNow sends a cron's request now (task cron_request, Run
// now) and waits for the answer. It fails when the cron isn't in the
// verified NodeState, its headers can't be opened or its previous run is
// still going; any answer, also a failing one, is a result. The timeout is
// the cron's own, at most an hour and never past ctx's deadline. No events
// are emitted: the task result is the record.
func (r *Reconciler) RunCronRequestNow(ctx context.Context, id state.WorkloadID) (state.CronRequestResult, error) {
	asleep := r.suppressed()
	r.mu.Lock()
	r.cron.init()
	var spec *state.CronRequestSpec
	if r.ns != nil {
		for i := range r.ns.CronRequests {
			if r.ns.CronRequests[i].ID == id {
				s := r.ns.CronRequests[i]
				spec = &s
			}
		}
	}
	if spec == nil {
		r.mu.Unlock()
		return state.CronRequestResult{}, ErrCronUnknown
	}
	if r.cron.inflight[id] {
		r.mu.Unlock()
		return state.CronRequestResult{}, ErrCronRunning
	}
	timeout := min(spec.Timeout(), state.MaxCronRequestNowTimeout)
	if dl, ok := ctx.Deadline(); ok {
		timeout = min(timeout, time.Until(dl))
	}
	p, err := r.prepareCronLocked(spec, timeout, asleep)
	r.mu.Unlock()
	if err != nil {
		return state.CronRequestResult{}, err
	}
	started := r.o.Now().UTC()
	r.o.Log.Info("cron request (run now)", "cron", id, "method", spec.Method, "path", spec.Path)
	res := r.send(ctx, p)
	r.mu.Lock()
	delete(r.cron.inflight, id)
	r.cron.last[id] = cronRun{at: started, result: res}
	r.mu.Unlock()
	r.o.OnProgress()
	return state.CronRequestResult{StartedAt: started, TimedOut: res.TimedOut, CronRequestOutcome: res.CronRequestOutcome}, nil
}

// cronStatusesLocked is one status per cron request (r.mu held): healthy
// between runs with the last outcome in the message, failed while its
// headers can't be opened.
func (r *Reconciler) cronStatusesLocked(now time.Time) []state.WorkloadStatus {
	if r.ns == nil {
		return nil
	}
	r.cron.init()
	current := make(map[state.WorkloadID]bool, len(r.ns.CronRequests))
	for i := range r.ns.CronRequests {
		current[r.ns.CronRequests[i].ID] = true
	}
	for id := range r.cron.known {
		if !current[id] && !r.cron.inflight[id] {
			r.cron.removed[id] = now
			delete(r.cron.lastKey, id)
			delete(r.cron.last, id)
			delete(r.cron.headerErr, id)
		}
	}
	r.cron.known = current
	out := make([]state.WorkloadStatus, 0, len(r.ns.CronRequests)+len(r.cron.removed))
	for id, at := range r.cron.removed {
		switch {
		case current[id] || now.Sub(at) > removedRetention:
			delete(r.cron.removed, id)
		default:
			out = append(out, state.WorkloadStatus{ID: id, Phase: state.PhaseRemoved, ObservedAt: at.UTC()})
		}
	}
	for i := range r.ns.CronRequests {
		s := &r.ns.CronRequests[i]
		ws := state.WorkloadStatus{ID: s.ID, ObservedAt: now, Phase: state.PhaseHealthy}
		last, ran := r.cron.last[s.ID]
		switch {
		case r.cron.headerErr[s.ID] != "":
			ws.Phase, ws.Message = state.PhaseFailed, "scheduled: "+r.cron.headerErr[s.ID]
		case r.cron.inflight[s.ID]:
			ws.Message = "scheduled: requesting now"
		case !ran:
			ws.Message = "scheduled: waiting for the first run"
		default:
			ws.Message = "scheduled: " + describeCronRun(last.result)
			t := last.at.UTC()
			ws.StartedAt = &t
		}
		ws.Message = state.Clip(ws.Message, state.MaxStatusLen)
		out = append(out, ws)
	}
	return out
}

func describeCronRun(res cronrequest.Result) string {
	switch {
	case res.Succeeded():
		return fmt.Sprintf("the last request answered %d", res.Status)
	case res.Status != 0:
		return fmt.Sprintf("the last request failed: HTTP %d", res.Status)
	case res.Error != "":
		return "the last request failed: " + res.Error
	}
	return "the last request failed"
}
