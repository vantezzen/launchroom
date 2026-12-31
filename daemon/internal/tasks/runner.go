// Package tasks leases typed tasks from the dashboard and runs them
// (docs/03 §7): a lease loop (every ~10 s, jittered), dispatch by type to
// registered handlers, heartbeats while a task runs, and an idempotent
// completion keyed by (task id, attempt).
package tasks

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"math/rand/v2"
	"slices"
	"sync"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Client is the subset of the control-plane client the runner uses.
type Client interface {
	LeaseTasks(ctx context.Context, req *state.LeaseRequest) ([]state.Task, error)
	Heartbeat(ctx context.Context, id state.TaskID, hb *state.TaskHeartbeat) (*state.TaskHeartbeatResult, error)
	Complete(ctx context.Context, id state.TaskID, done *state.TaskCompletion) error
	ShipLogs(ctx context.Context, batch *state.LogBatch) error
}

// Handler runs one task. ctx is cancelled when the deadline passes, the
// dashboard cancels the task or the daemon shuts down.
type Handler func(ctx context.Context, t state.Task) (state.TaskResults, error)

// failureCarrier is a classified task error (a build error, docs/04 §6).
type failureCarrier interface {
	Failure() *state.TaskFailure
}

// ErrUnsupported is the failure for task types this daemon cannot run.
var ErrUnsupported = errors.New("task type is not supported by this launchroomd version")

// ErrHandoff is returned by a handler whose task outlives this process
// (self_update replaces launchroomd's container): the runner does not
// complete the attempt; the next launchroomd process reports it.
var ErrHandoff = errors.New("task handed over to the next launchroomd process")

type progressKey struct{}

type lostKey struct{}

// LeaseLost reports whether the runner stopped the task because its
// heartbeats kept failing (MaxHeartbeatFailures).
func LeaseLost(ctx context.Context) bool {
	l, ok := ctx.Value(lostKey{}).(*atomic.Bool)
	return ok && l.Load()
}

// progress holds a task's latest progress line (sent with heartbeats).
type progress struct {
	mu     sync.Mutex
	line   string
	copy   *state.CopyProgress
	access AccessReporter
	now    chan struct{}
}

// AccessReporter supplies the access status of an access task's heartbeat
// (docs/03 §12). done is called with whether the dashboard accepted it, so
// events are only dropped once delivered.
type AccessReporter interface {
	HeartbeatStatus() (status *state.AccessStatus, done func(delivered bool))
}

// ReportAccess makes the task's heartbeats carry r's status. It is a no-op
// outside a runner.
func ReportAccess(ctx context.Context, r AccessReporter) {
	if p, ok := ctx.Value(progressKey{}).(*progress); ok {
		p.mu.Lock()
		p.access = r
		p.mu.Unlock()
	}
}

// HeartbeatNow asks the runner to send the task's next heartbeat at once.
func HeartbeatNow(ctx context.Context) {
	if p, ok := ctx.Value(progressKey{}).(*progress); ok && p.now != nil {
		select {
		case p.now <- struct{}{}:
		default:
		}
	}
}

// SetProgress sets the short status line sent with the task's next
// heartbeat (docs/03 §7). It is a no-op outside a runner.
func SetProgress(ctx context.Context, line string) {
	if p, ok := ctx.Value(progressKey{}).(*progress); ok {
		line = state.Clip(line, state.MaxProgressLen)
		p.mu.Lock()
		p.line = line
		p.mu.Unlock()
	}
}

// SetCopyProgress sets how far a volume_copy is, sent with the task's next
// heartbeat. It is a no-op outside a runner.
func SetCopyProgress(ctx context.Context, c state.CopyProgress) {
	if p, ok := ctx.Value(progressKey{}).(*progress); ok {
		p.mu.Lock()
		p.copy = &c
		p.mu.Unlock()
	}
}

func (p *progress) copied() *state.CopyProgress {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.copy
}

func (p *progress) get() string {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.line
}

func (p *progress) reporter() AccessReporter {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.access
}

// Options configures a Runner.
type Options struct {
	Client   Client
	Handlers map[state.TaskType]Handler
	// Interval is the lease poll interval (default 10 s, jittered ±10%).
	Interval time.Duration
	// Announced reports whether new tasks are announced right now (the nudge
	// connection is up): polling is then only the safety net and runs at a
	// sixth of the rate (docs/03 §4).
	Announced func() bool
	// HeartbeatEvery is the heartbeat interval while a task runs (default 20 s; leases last 60 s).
	HeartbeatEvery time.Duration
	// MaxConcurrent bounds running tasks (default 4).
	MaxConcurrent int
	// ShutdownGrace is how long running tasks may still finish after the
	// daemon starts shutting down (default 0: stop at once). Tasks that do
	// not finish in time are stopped and completed as "released": the
	// dashboard re-queues them instead of failing or cancelling them.
	ShutdownGrace time.Duration
	// MaxHeartbeatFailures stops a running task after this many heartbeats
	// in a row failed (0: never; interactive sessions fail closed after 2,
	// docs/03 §11.3). LeaseLost reports it to the handler.
	MaxHeartbeatFailures int
	// Journal remembers started attempts across restarts (default: in
	// memory only). Share one between the runners of a process.
	Journal *Journal
	Log     *slog.Logger
	Now     func() time.Time
}

// LeaseSkewTolerance is how far past its leaseExpiresAt a leased task may
// still be started: the clock difference the request signatures allow
// (protocol/SIGNING.md §2.4). An older lease is a replay or arrived far too
// late; it is not started and the dashboard re-queues it when it expires.
const LeaseSkewTolerance = 60 * time.Second

// announcedFactor stretches the poll interval while tasks are announced.
const announcedFactor = 6

// Runner leases and runs tasks.
type Runner struct {
	o Options

	mu      sync.Mutex
	running map[state.TaskID]*progress
	wg      sync.WaitGroup
	kick    chan struct{}
}

// New returns a Runner.
func New(o Options) *Runner {
	if o.Interval <= 0 {
		o.Interval = 10 * time.Second
	}
	if o.HeartbeatEvery <= 0 {
		o.HeartbeatEvery = 20 * time.Second
	}
	if o.MaxConcurrent <= 0 {
		o.MaxConcurrent = 4
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Journal == nil {
		o.Journal, _ = OpenJournal("", o.Now)
	}
	return &Runner{o: o, running: map[state.TaskID]*progress{}, kick: make(chan struct{}, 1)}
}

// Wait blocks until every running task finished and was reported.
func (r *Runner) Wait() { r.wg.Wait() }

// Kick asks for an immediate lease (e.g. after a "task available" nudge).
func (r *Runner) Kick() {
	select {
	case r.kick <- struct{}{}:
	default:
	}
}

// HeartbeatAll sends the next heartbeat of every running task at once (a
// "task.cancelled" nudge): a task the dashboard cancelled stops within a
// round trip instead of at its next scheduled heartbeat.
func (r *Runner) HeartbeatAll() {
	r.mu.Lock()
	defer r.mu.Unlock()
	for _, p := range r.running {
		select {
		case p.now <- struct{}{}:
		default:
		}
	}
}

// Run leases until ctx is done, then waits for running tasks: they get
// ShutdownGrace to finish, then their contexts are cancelled and they
// complete as released (handed back for another attempt).
func (r *Runner) Run(ctx context.Context) {
	defer r.wg.Wait()
	for {
		r.LeaseOnce(ctx)
		f := 0.9 + 0.2*rand.Float64() //nolint:gosec // jitter does not need a CSPRNG
		t := time.NewTimer(time.Duration(float64(r.interval()) * f))
		select {
		case <-ctx.Done():
			t.Stop()
			return
		case <-r.kick:
			t.Stop()
		case <-t.C:
		}
	}
}

// interval is the current time between two leases without a kick.
func (r *Runner) interval() time.Duration {
	if r.o.Announced != nil && r.o.Announced() {
		return announcedFactor * r.o.Interval
	}
	return r.o.Interval
}

func (r *Runner) types() []state.TaskType {
	out := make([]state.TaskType, 0, len(r.o.Handlers))
	for t := range r.o.Handlers {
		out = append(out, t)
	}
	slices.Sort(out)
	return out
}

// LeaseOnce leases up to the free capacity and starts the tasks.
func (r *Runner) LeaseOnce(ctx context.Context) {
	r.mu.Lock()
	free := r.o.MaxConcurrent - len(r.running)
	r.mu.Unlock()
	types := r.types()
	if free <= 0 || len(types) == 0 || ctx.Err() != nil {
		return
	}
	tasks, err := r.o.Client.LeaseTasks(ctx, &state.LeaseRequest{
		TypeMeta: state.NewTypeMeta(state.KindLeaseRequest), Max: min(free, 16), Types: types,
	})
	if err != nil {
		if ctx.Err() == nil {
			r.o.Log.Warn("leasing tasks failed", "err", err)
		}
		return
	}
	for _, t := range tasks {
		if late := r.o.Now().Sub(t.LeaseExpiresAt); late > LeaseSkewTolerance {
			r.o.Log.Warn("not starting a task whose lease already expired", "task", t.ID, "attempt", t.Attempt, "expiredFor", late.Round(time.Second).String())
			continue
		}
		prog := &progress{now: make(chan struct{}, 1)}
		r.mu.Lock()
		_, dup := r.running[t.ID]
		if !dup {
			r.running[t.ID] = prog
		}
		r.mu.Unlock()
		if dup {
			continue // still running from an earlier lease
		}
		if err := r.o.Journal.Start(t); err != nil {
			r.o.Log.Warn("not starting a task attempt", "task", t.ID, "attempt", t.Attempt, "err", err)
			r.mu.Lock()
			delete(r.running, t.ID)
			r.mu.Unlock()
			continue
		}
		r.wg.Add(1)
		go r.run(ctx, t, prog)
	}
}

func (r *Runner) run(parent context.Context, t state.Task, prog *progress) {
	defer r.wg.Done()
	defer func() {
		r.mu.Lock()
		full := len(r.running) >= r.o.MaxConcurrent
		delete(r.running, t.ID)
		r.mu.Unlock()
		if full {
			r.Kick() // a task may have waited for this slot
		}
	}()
	log := r.o.Log.With("task", t.ID, "type", t.Type, "attempt", t.Attempt)
	log.Info("task started")

	// The task does not stop the moment the daemon starts shutting down: it
	// gets ShutdownGrace to finish (stopAfterGrace), then it is released.
	lost := &atomic.Bool{}
	base := context.WithValue(context.WithValue(context.WithoutCancel(parent), progressKey{}, prog), lostKey{}, lost)
	ctx, cancel := context.WithDeadline(base, t.Deadline)
	defer cancel()
	finished := make(chan struct{})
	defer close(finished)
	go r.stopAfterGrace(parent, ctx, cancel, finished, log)
	var cancelled sync.Once
	var cancelledByCP bool

	hbDone := make(chan struct{})
	go func() {
		defer close(hbDone)
		tick := time.NewTicker(r.o.HeartbeatEvery)
		defer tick.Stop()
		failures := 0
		for {
			select {
			case <-ctx.Done():
				return
			case <-tick.C:
			case <-prog.now:
			}
			hb := &state.TaskHeartbeat{TypeMeta: state.NewTypeMeta(state.KindHeartbeat), Attempt: t.Attempt, Progress: prog.get(), Copy: prog.copied()}
			var delivered func(bool)
			if rep := prog.reporter(); rep != nil {
				hb.Access, delivered = rep.HeartbeatStatus()
			}
			res, err := r.o.Client.Heartbeat(ctx, t.ID, hb)
			if delivered != nil {
				delivered(err == nil)
			}
			switch {
			case err == nil && res.Cancel:
				log.Info("dashboard cancelled the task")
				cancelled.Do(func() { cancelledByCP = true })
				cancel()
				return
			case controlplane.IsLeaseLost(err):
				log.Warn("task lease lost; stopping", "err", err)
				cancelled.Do(func() { cancelledByCP = true })
				cancel()
				return
			case err != nil && ctx.Err() == nil:
				log.Warn("task heartbeat failed", "err", err)
				failures++
				if r.o.MaxHeartbeatFailures > 0 && failures >= r.o.MaxHeartbeatFailures {
					log.Warn("too many failed heartbeats; stopping the task", "failures", failures)
					lost.Store(true)
					cancel()
					return
				}
				continue
			}
			failures = 0
		}
	}()

	var res state.TaskResults
	var err error
	if h, ok := r.o.Handlers[t.Type]; ok {
		res, err = safeRun(ctx, h, t)
	} else {
		err = ErrUnsupported
	}
	expired := errors.Is(ctx.Err(), context.DeadlineExceeded)
	cancel()
	<-hbDone

	if errors.Is(err, ErrHandoff) {
		log.Info("task handed over to the next launchroomd process")
		return
	}
	done := &state.TaskCompletion{TypeMeta: state.NewTypeMeta(state.KindTaskCompletion), Attempt: t.Attempt}
	switch {
	case err == nil:
		done.Outcome = state.OutcomeSucceeded
	case cancelledByCP:
		done.Outcome, done.Error = state.OutcomeCancelled, state.Clip(err.Error(), state.MaxMessageLen)
	case parent.Err() != nil:
		// Shutting down (restart, upgrade): hand the lease back so the task
		// is retried instead of failed or cancelled.
		done.Outcome, done.Error = state.OutcomeReleased, state.Clip("launchroomd stopped before the task finished: "+err.Error(), state.MaxMessageLen)
	case expired || errors.Is(err, context.DeadlineExceeded) && err.Error() == context.DeadlineExceeded.Error():
		// The task's own time is over; a single call's limit keeps its message.
		done.Outcome, done.Error = state.OutcomeFailed, "deadline exceeded"
	default:
		done.Outcome, done.Error = state.OutcomeFailed, state.Clip(err.Error(), state.MaxMessageLen)
	}
	done.TaskResults = res.ForOutcome(done.Outcome)
	var fc failureCarrier
	if err != nil && done.Outcome == state.OutcomeFailed && errors.As(err, &fc) {
		done.Failure = fc.Failure()
		if done.Failure.Class != state.FailureTimeout && errors.Is(err, context.DeadlineExceeded) {
			done.Failure.Class = state.FailureTimeout
		}
	}
	r.complete(parent, t, done, log)
}

// stopAfterGrace cancels a running task ShutdownGrace after parent (the
// daemon) is done, unless the task finishes first.
func (r *Runner) stopAfterGrace(parent, task context.Context, cancel context.CancelFunc, finished <-chan struct{}, log *slog.Logger) {
	select {
	case <-finished:
		return
	case <-task.Done():
		return
	case <-parent.Done():
	}
	if r.o.ShutdownGrace > 0 {
		log.Info("launchroomd is stopping; letting the task finish", "grace", r.o.ShutdownGrace.String())
		t := time.NewTimer(r.o.ShutdownGrace)
		defer t.Stop()
		select {
		case <-finished:
			return
		case <-task.Done():
			return
		case <-t.C:
		}
	}
	log.Info("launchroomd is stopping; releasing the task")
	cancel()
}

func safeRun(ctx context.Context, h Handler, t state.Task) (res state.TaskResults, err error) {
	defer func() {
		if p := recover(); p != nil {
			err = fmt.Errorf("handler panicked: %v", p)
		}
	}()
	return h(ctx, t)
}

// complete reports the outcome, retrying transient failures a few times. It
// uses a fresh context so completion still happens during shutdown.
func (r *Runner) complete(parent context.Context, t state.Task, done *state.TaskCompletion, log *slog.Logger) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(parent), 2*time.Minute)
	defer cancel()
	err := controlplane.Retry(ctx, controlplane.Backoff{Attempts: 5, Initial: time.Second}, func() error {
		return r.o.Client.Complete(ctx, t.ID, done)
	})
	if err != nil {
		log.Error("could not report task completion", "err", err, "outcome", done.Outcome)
		return
	}
	log.Info("task completed", "outcome", done.Outcome)
}

// HandlerProbe exposes what a handler registered on a context from
// HandlerContext (tests of handlers outside a runner).
type HandlerProbe struct{ p *progress }

// HandlerContext returns ctx as a runner hands it to a handler.
func HandlerContext(ctx context.Context) (context.Context, *HandlerProbe) {
	p := &progress{now: make(chan struct{}, 1)}
	return context.WithValue(ctx, progressKey{}, p), &HandlerProbe{p: p}
}

// Reporter is the AccessReporter the handler registered (nil: none yet).
func (h *HandlerProbe) Reporter() AccessReporter { return h.p.reporter() }

// Heartbeats receives when the handler asked for a heartbeat now.
func (h *HandlerProbe) Heartbeats() <-chan struct{} { return h.p.now }
