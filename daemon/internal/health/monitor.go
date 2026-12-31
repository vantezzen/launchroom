package health

import (
	"context"
	"errors"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Status is the probe state of one workload.
type Status struct {
	State               state.ProbeState
	ConsecutiveFailures int
	LastCheckedAt       time.Time
	LastError           string
	// Attempts counts the checks since the container started (start period included).
	Attempts int
	// EverPassed: the check passed at least once since the container
	// started (it also ends the start period early, as in Docker).
	EverPassed bool
	// FailingSince is when the state last became failing (zero otherwise).
	FailingSince time.Time
	// Body and Hint describe the last failing HTTP answer (HTTPError).
	Body string
	Hint state.ProbeHint
}

// Next folds one probe result into st. Failures during the start period do
// not count until the first success; afterwards failureThreshold consecutive
// failures make the probe failing, and one success makes it passing again.
func Next(st Status, probeErr error, now, startedAt time.Time, spec state.HealthSpec) Status {
	st.LastCheckedAt = now
	st.Attempts++
	if st.State == "" {
		st.State = state.ProbeStarting
	}
	if probeErr == nil {
		st.State, st.ConsecutiveFailures, st.LastError, st.EverPassed = state.ProbePassing, 0, "", true
		st.FailingSince, st.Body, st.Hint = time.Time{}, "", ""
		return st
	}
	st.LastError = probeErr.Error()
	st.Body, st.Hint = "", ""
	var he *HTTPError
	if errors.As(probeErr, &he) {
		st.Body, st.Hint = he.Body, he.Hint
	}
	if !st.EverPassed && now.Before(startedAt.Add(spec.StartPeriod.Std())) {
		return st // still starting; failures don't count yet
	}
	st.ConsecutiveFailures++
	if st.ConsecutiveFailures >= max(spec.FailureThreshold, 1) {
		if st.State != state.ProbeFailing {
			st.FailingSince = now
		}
		st.State = state.ProbeFailing
	}
	return st
}

// ProbeFunc performs one check (Probe in production).
type ProbeFunc func(ctx context.Context, t Target) error

// Monitor runs one probe goroutine per target. Sync replaces the target set;
// Close stops everything.
type Monitor struct {
	ctx      context.Context
	cancel   context.CancelFunc
	probe    ProbeFunc
	onChange func()
	onProbe  func()
	now      func() time.Time

	mu      sync.Mutex
	running map[state.WorkloadID]*runner
	status  map[state.WorkloadID]Status
	wg      sync.WaitGroup
}

type runner struct {
	key    string
	cancel context.CancelFunc
}

// MonitorOptions configures a Monitor.
type MonitorOptions struct {
	// Probe performs a check (default Probe).
	Probe ProbeFunc
	// OnChange is called (from a probe goroutine) whenever a workload's probe
	// state changes. It must not block.
	OnChange func()
	// OnProbe is called (from a probe goroutine) once per interval while a
	// target hasn't passed yet, so its attempts and last error reach the
	// dashboard while it starts (D68). It must not block.
	OnProbe func()
	// Now is the clock (default time.Now).
	Now func() time.Time
}

// NewMonitor returns a monitor whose goroutines live until ctx is done or Close is called.
func NewMonitor(ctx context.Context, opts MonitorOptions) *Monitor {
	ctx, cancel := context.WithCancel(ctx)
	m := &Monitor{
		ctx: ctx, cancel: cancel, probe: opts.Probe, onChange: opts.OnChange, onProbe: opts.OnProbe, now: opts.Now,
		running: map[state.WorkloadID]*runner{}, status: map[state.WorkloadID]Status{},
	}
	if m.probe == nil {
		m.probe = Probe
	}
	if m.now == nil {
		m.now = time.Now
	}
	if m.onChange == nil {
		m.onChange = func() {}
	}
	if m.onProbe == nil {
		m.onProbe = func() {}
	}
	return m
}

// Sync makes the monitor probe exactly targets. Unchanged targets keep their
// state; changed ones (new container, address or spec) restart from "starting".
func (m *Monitor) Sync(targets []Target) {
	m.mu.Lock()
	defer m.mu.Unlock()
	want := make(map[state.WorkloadID]Target, len(targets))
	for _, t := range targets {
		want[t.Workload] = t
	}
	for id, r := range m.running {
		if t, ok := want[id]; !ok || t.key() != r.key {
			r.cancel()
			delete(m.running, id)
			delete(m.status, id)
		}
	}
	for id, t := range want {
		if _, ok := m.running[id]; ok || m.ctx.Err() != nil {
			continue
		}
		ctx, cancel := context.WithCancel(m.ctx)
		m.running[id] = &runner{key: t.key(), cancel: cancel}
		m.status[id] = Status{State: state.ProbeStarting}
		m.wg.Add(1)
		go m.loop(ctx, t)
	}
}

// Adopt starts probing t with a check that already passed (a hibernation
// wake checks readiness itself, docs/24 §4.3): the workload counts as ready
// at once, and the next Sync with the same target keeps it.
func (m *Monitor) Adopt(t Target) {
	m.mu.Lock()
	if r, ok := m.running[t.Workload]; ok {
		if r.key == t.key() {
			if st := m.status[t.Workload]; !st.EverPassed {
				m.status[t.Workload] = Status{State: state.ProbePassing, EverPassed: true, LastCheckedAt: m.now(), Attempts: st.Attempts + 1}
			}
			m.mu.Unlock()
			m.onChange()
			return
		}
		r.cancel()
		delete(m.running, t.Workload)
	}
	if m.ctx.Err() != nil {
		m.mu.Unlock()
		return
	}
	ctx, cancel := context.WithCancel(m.ctx)
	m.running[t.Workload] = &runner{key: t.key(), cancel: cancel}
	m.status[t.Workload] = Status{State: state.ProbePassing, EverPassed: true, LastCheckedAt: m.now(), Attempts: 1}
	m.wg.Add(1)
	go m.loop(ctx, t)
	m.mu.Unlock()
	m.onChange()
}

// firstCheck is the shortest wait between two checks of a starting app.
const firstCheck = 100 * time.Millisecond

// nextCheck is how long to wait for the next check. An app that hasn't
// answered yet is asked again after a quarter of the time it has been
// running: one that starts in half a second goes live then, not at the next
// interval, and a slow one isn't asked more often than its interval.
func nextCheck(st Status, now, startedAt time.Time, startPeriod, interval time.Duration) time.Duration {
	age := now.Sub(startedAt)
	if st.EverPassed || startedAt.IsZero() || age >= startPeriod {
		return interval
	}
	return min(max(age/4, firstCheck), interval)
}

func (m *Monitor) loop(ctx context.Context, t Target) {
	defer m.wg.Done()
	interval := t.Spec.Interval.Std()
	if interval <= 0 {
		interval = 5 * time.Second
	}
	key := t.key()
	told := m.now() // when onProbe was last called
	timer := time.NewTimer(0)
	defer timer.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-timer.C:
		}
		err := m.probe(ctx, t)
		if ctx.Err() != nil {
			return
		}
		m.mu.Lock()
		r, ok := m.running[t.Workload]
		if !ok || r.key != key {
			m.mu.Unlock()
			return
		}
		prev := m.status[t.Workload]
		next := Next(prev, err, m.now(), t.StartedAt, t.Spec)
		m.status[t.Workload] = next
		m.mu.Unlock()
		if next.State != prev.State {
			m.onChange()
		}
		if now := m.now(); !next.EverPassed && now.Sub(told) >= interval {
			told = now
			m.onProbe()
		}
		timer.Reset(nextCheck(next, m.now(), t.StartedAt, t.Spec.StartPeriod.Std(), interval))
	}
}

// Status returns the probe state of a workload (ok=false if not probed).
func (m *Monitor) Status(id state.WorkloadID) (Status, bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.status[id]
	return s, ok
}

// Close stops all probes and waits for them.
func (m *Monitor) Close() {
	m.cancel()
	m.wg.Wait()
}
