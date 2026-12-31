// Package logship ships the runtime logs of workloads whose NodeState asks
// for it (`workloads[].shipLogs`, runtime log retention, docs/08 §12):
// launchroomd follows each such container's logs through the Docker API and
// sends them as workload chunks ({kind: workload, id: <workload id>}) to
// POST /daemon/v1/logs, continuously.
//
// It is cheap and bounded on purpose:
//   - one follower goroutine per workload, batches of at most 500 lines,
//     the first within a second, then every 3 s while lines keep coming;
//   - a per-workload rate limit (200 lines/s sustained, 2,000 burst): lines
//     above it are dropped and the next batch says how many;
//   - at most 5,000 unshipped lines per workload while the dashboard is
//     unreachable (oldest dropped first);
//   - a cursor per workload (the last shipped line's time and seq) in
//     data/logship, so a restart neither loses nor repeats lines. Followers
//     of the same workload hand it to each other (startup output, then
//     runtime logs), and it goes when the workload does;
//   - a batch keeps its lines and seq until the dashboard accepted it: one
//     that was stored but whose answer was lost is ignored by its seq.
//
// Chunk seqs are time-based (Unix µs, strictly increasing) so they keep
// increasing across restarts and container replacements.
package logship

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Defaults (Options fields override them in tests).
const (
	DefaultFlushEvery = 3 * time.Second
	DefaultRate       = 200
	DefaultBurst      = 2000
	batchLines        = 500
	maxBuffered       = 5000
	retryMin          = 2 * time.Second
	retryMax          = time.Minute
)

// Shipper sends log batches to the control plane.
type Shipper interface {
	ShipLogs(ctx context.Context, batch *state.LogBatch) error
}

// Options configure a Manager.
type Options struct {
	Docker docker.Client
	Client Shipper
	// Dir keeps one cursor file per workload (created on demand).
	Dir string
	Log *slog.Logger
	Now func() time.Time
	// FlushEvery is the time between two shipments of a workload; lines after
	// a quiet time are shipped within a third of it. All workloads share
	// their requests (combiner), one per 5/3 of it at most.
	FlushEvery time.Duration
	// Rate and Burst limit lines per second per workload.
	Rate, Burst int
}

// Manager runs one follower per workload that ships logs.
type Manager struct {
	opts Options
	mu   sync.Mutex
	run  map[state.WorkloadID]context.CancelFunc
	// startup are the startup followers (SyncStartup).
	startup map[state.WorkloadID]context.CancelFunc
	// last is the newest follower of each workload, running or done: the
	// next one waits for it and goes on where it stopped.
	last map[state.WorkloadID]*follower
	out  *combiner
	wg   sync.WaitGroup
}

// Startup output (D68): every starting workload's output is shipped from its
// first line until it settled (health check passing for 30 s), also without
// runtime log retention, so a rollout shows what the container prints and a
// crash at start is never lost. Lines carry step StartupStep; at most
// StartupLines per start.
const (
	StartupStep  = "startup"
	StartupLines = 1000
)

// New returns a manager; nothing runs until Sync.
func New(o Options) *Manager {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.FlushEvery <= 0 {
		o.FlushEvery = DefaultFlushEvery
	}
	if o.Rate <= 0 {
		o.Rate = DefaultRate
	}
	if o.Burst <= 0 {
		o.Burst = DefaultBurst
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	return &Manager{opts: o, out: newCombiner(o.Client, o.FlushEvery*5/3, o.FlushEvery/12), run: map[state.WorkloadID]context.CancelFunc{}, startup: map[state.WorkloadID]context.CancelFunc{}, last: map[state.WorkloadID]*follower{}}
}

// Sync starts followers for workloads with shipLogs and stops the others.
// ctx is the daemon's run context: followers end with it.
func (m *Manager) Sync(ctx context.Context, ns *state.NodeState) {
	want, known := map[state.WorkloadID]bool{}, map[state.WorkloadID]bool{}
	if ns != nil {
		for i := range ns.Workloads {
			known[ns.Workloads[i].ID] = true
			if ns.Workloads[i].ShipLogs {
				want[ns.Workloads[i].ID] = true
			}
		}
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	for id, stop := range m.run {
		if !want[id] {
			stop()
			delete(m.run, id)
			m.opts.Log.Info("stopped shipping runtime logs", "workload", id)
		}
	}
	for id := range want {
		if _, ok := m.run[id]; ok {
			continue
		}
		// Still starting: its startup follower ends here and hands over.
		if stop, ok := m.startup[id]; ok {
			stop()
			delete(m.startup, id)
		}
		m.run[id] = m.follow(ctx, newFollower(m, id))
		m.opts.Log.Info("shipping runtime logs", "workload", id)
	}
	if ns != nil {
		m.forget(known)
	}
}

// follow runs f once the workload's previous follower ended (m.mu is held).
func (m *Manager) follow(ctx context.Context, f *follower) context.CancelFunc {
	fctx, cancel := context.WithCancel(ctx)
	prev := m.last[f.id]
	m.last[f.id] = f
	m.wg.Add(1)
	go func() {
		defer m.wg.Done()
		defer close(f.done)
		if prev != nil {
			<-prev.done
			f.takeOver(prev)
		} else {
			f.load()
		}
		f.loop(fctx)
	}()
	return cancel
}

// forget drops the cursors of workloads this server no longer has (m.mu is
// held). A follower that is still ending may write its file once more; the
// next pass removes it.
func (m *Manager) forget(known map[state.WorkloadID]bool) {
	keep := map[string]bool{}
	for id := range known {
		keep[filepath.Base(m.cursorPath(id))] = true
	}
	for id := range m.last {
		_, starting := m.startup[id]
		if !known[id] && !starting {
			delete(m.last, id)
		}
	}
	files, err := os.ReadDir(m.opts.Dir)
	if err != nil {
		return // nothing was shipped yet
	}
	for _, file := range files {
		if strings.HasSuffix(file.Name(), ".json") && !keep[file.Name()] {
			_ = os.Remove(filepath.Join(m.opts.Dir, file.Name()))
		}
	}
}

// SyncStartup ships the output of the given starting workloads (the
// reconciler's Starting) and stops startup followers of the others. A
// workload whose runtime logs are shipped anyway gets no startup follower.
func (m *Manager) SyncStartup(ctx context.Context, starting []state.WorkloadID) {
	m.mu.Lock()
	defer m.mu.Unlock()
	want := map[state.WorkloadID]bool{}
	for _, id := range starting {
		if _, shipped := m.run[id]; !shipped {
			want[id] = true
		}
	}
	for id, stop := range m.startup {
		if !want[id] {
			stop()
			delete(m.startup, id)
		}
	}
	for id := range want {
		if _, ok := m.startup[id]; ok {
			continue
		}
		f := newFollower(m, id)
		f.step, f.limit, f.thisRun = StartupStep, StartupLines, true
		m.startup[id] = m.follow(ctx, f)
	}
}

// Following lists the workloads being followed (tests, debugging).
func (m *Manager) Following() []state.WorkloadID {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := make([]state.WorkloadID, 0, len(m.run))
	for id := range m.run {
		out = append(out, id)
	}
	return out
}

// Stop ends every follower and waits for them (their last batch is flushed).
func (m *Manager) Stop() {
	m.mu.Lock()
	for id, stop := range m.run {
		stop()
		delete(m.run, id)
	}
	for id, stop := range m.startup {
		stop()
		delete(m.startup, id)
	}
	m.mu.Unlock()
	m.wg.Wait()
}

func (m *Manager) cursorPath(id state.WorkloadID) string {
	return filepath.Join(m.opts.Dir, strings.ToLower(string(id))+".json")
}

// cursor is the persisted position of a follower.
type cursor struct {
	Time time.Time `json:"time"`
	Seq  uint64    `json:"seq"`
}

type follower struct {
	m    *Manager
	id   state.WorkloadID
	done chan struct{}

	mu      sync.Mutex
	pending []state.LogLine
	dropped int
	// cur is the read position; shipped is what the dashboard accepted (the
	// saved cursor).
	cur, shipped cursor
	// inflight is the batch being shipped, unchanged until it is accepted.
	inflight *state.LogChunk
	// token bucket
	tokens float64
	last   time.Time
	// Startup followers: the step of every line, the line budget (0 = none),
	// lines taken so far, whether the budget's end was announced, and
	// whether a workload that was followed before is read from its current
	// run (a restart hours later must not spend the budget on what it
	// printed in between).
	step      string
	limit     int
	taken     int
	announced bool
	thisRun   bool
}

func newFollower(m *Manager, id state.WorkloadID) *follower {
	return &follower{m: m, id: id, done: make(chan struct{}), tokens: float64(m.opts.Burst), last: m.opts.Now()}
}

// load reads the cursor a previous launchroomd saved.
func (f *follower) load() {
	if data, err := os.ReadFile(f.m.cursorPath(f.id)); err == nil {
		_ = json.Unmarshal(data, &f.shipped)
	}
	f.cur = f.shipped
}

// takeOver goes on where the workload's previous follower (done) stopped:
// after its last accepted line, with the batch it couldn't get accepted.
// Lines it only buffered are read again.
func (f *follower) takeOver(prev *follower) {
	prev.mu.Lock()
	defer prev.mu.Unlock()
	f.shipped, f.inflight = prev.shipped, prev.inflight
	f.cur = f.shipped
	if f.inflight != nil {
		f.cur = after(f.shipped, f.inflight)
	}
}

// after is the cursor once chunk was accepted. launchroom's own lines don't
// count: their time is the clock's, which may be past lines not read yet.
func after(c cursor, chunk *state.LogChunk) cursor {
	c.Seq = chunk.Seq
	for i := range chunk.Lines {
		if chunk.Lines[i].Stream != state.StreamSystem {
			c.Time = chunk.Lines[i].Time
		}
	}
	return c
}

func (f *follower) loop(ctx context.Context) {
	every := f.m.opts.FlushEvery
	tick := time.NewTicker(every / 3)
	defer tick.Stop()
	done := make(chan struct{})
	go func() {
		defer close(done)
		retry := retryMin
		for ctx.Err() == nil {
			err := f.stream(ctx)
			if ctx.Err() != nil {
				return
			}
			if err != nil {
				f.m.opts.Log.Debug("runtime log stream ended", "workload", f.id, "err", err)
			}
			select {
			case <-ctx.Done():
				return
			case <-time.After(retry):
			}
			if err != nil {
				retry = min(retry*2, retryMax)
			} else {
				retry = retryMin
			}
		}
	}()
	backoff := time.Duration(0)
	var nextTry, sent time.Time
	for {
		select {
		case <-ctx.Done():
			<-done
			// Last flush with a short budget of its own.
			fctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 5*time.Second)
			_ = f.flush(fctx, true)
			cancel()
			return
		case <-tick.C:
		}
		// Half a tick early, or a late tick would add a whole one to the wait.
		now := f.m.opts.Now()
		if now.Before(nextTry) || now.Sub(sent) < every-every/6 || !f.waiting() {
			continue
		}
		sent = now
		if err := f.flush(ctx, false); err != nil && ctx.Err() == nil {
			backoff = min(max(backoff*2, retryMin), retryMax)
			nextTry, sent = f.m.opts.Now().Add(backoff), time.Time{}
			f.m.opts.Log.Warn("runtime logs not shipped; retrying", "workload", f.id, "retry_in", backoff, "err", err)
			continue
		}
		backoff = 0
	}
}

// stream follows the workload's running container from the cursor until the
// stream ends (container stopped or replaced) or ctx is done.
func (f *follower) stream(ctx context.Context) error {
	cs, err := f.m.opts.Docker.ListContainers(ctx, map[string]string{names.LabelWorkload: string(f.id)})
	if err != nil {
		return err
	}
	target := docker.PickWorkload(cs, f.id)
	// Startup output (a limit is set): a container that crashed at start, or
	// waits for Docker to restart it, still has the lines it printed.
	if target != nil && !target.Running() && f.limit <= 0 {
		target = nil
	}
	if target == nil {
		return errors.New("no running container")
	}
	f.mu.Lock()
	if f.thisRun && !f.cur.Time.IsZero() && target.StartedAt.After(f.cur.Time) {
		f.cur.Time = target.StartedAt
	}
	f.thisRun = false
	since := f.cur.Time
	f.mu.Unlock()
	opts := docker.LogsOptions{Tail: -1, Follow: true, Since: since}
	return f.m.opts.Docker.StreamLogs(ctx, target.ID, opts, func(l docker.LogLine) error {
		f.add(l)
		return nil
	})
}

func (f *follower) add(l docker.LogLine) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if l.Time.IsZero() {
		l.Time = f.m.opts.Now().UTC()
	}
	// Docker's `since` has second precision: skip what was shipped already.
	if !f.cur.Time.IsZero() && !l.Time.After(f.cur.Time) {
		return
	}
	if f.limit > 0 && f.taken >= f.limit {
		if !f.announced {
			f.announced = true
			f.pending = append(f.pending, state.LogLine{
				Time: l.Time.UTC(), Stream: state.StreamSystem, Step: f.step,
				Text: fmt.Sprintf("launchroom: the deployment log keeps the first %d lines of the container's output", f.limit),
			})
		}
		f.cur.Time = l.Time
		return
	}
	if !f.take() {
		f.dropped++
		return
	}
	f.taken++
	line := state.LogLine{Time: l.Time.UTC(), Stream: state.StreamStdout, Text: state.Clip(l.Text, state.MaxLogLineLen), Step: f.step}
	if l.Stream == "stderr" {
		line.Stream = state.StreamStderr
	}
	f.pending = append(f.pending, line)
	if over := len(f.pending) - maxBuffered; over > 0 {
		f.pending = f.pending[over:]
		f.dropped += over
	}
	// Advance the read position (not the shipped one) so a reconnect of
	// the stream doesn't read buffered lines twice.
	f.cur.Time = line.Time
}

func (f *follower) take() bool {
	now := f.m.opts.Now()
	f.tokens = min(float64(f.m.opts.Burst), f.tokens+now.Sub(f.last).Seconds()*float64(f.m.opts.Rate))
	f.last = now
	if f.tokens < 1 {
		return false
	}
	f.tokens--
	return true
}

// flush ships the buffered lines in batches. A batch that fails is sent
// again as it was, with its seq; with a full buffer behind it, it is the
// oldest and dropped like other lines beyond the buffer.
func (f *follower) flush(ctx context.Context, last bool) error {
	for {
		chunk := f.nextBatch()
		if chunk == nil {
			return nil
		}
		err := f.m.out.ship(ctx, *chunk, last || f.step != "" || len(chunk.Lines) == batchLines)

		f.mu.Lock()
		if err != nil {
			if len(f.pending) >= maxBuffered {
				f.dropped += len(chunk.Lines)
				f.inflight = nil
			}
			f.mu.Unlock()
			return err
		}
		f.inflight = nil
		f.shipped = after(f.shipped, chunk)
		saved := f.shipped
		f.mu.Unlock()
		f.save(saved)
	}
}

// waiting reports whether there is anything to ship.
func (f *follower) waiting() bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.inflight != nil || len(f.pending) > 0 || f.dropped > 0
}

// nextBatch is the batch in flight, else a new one from the buffer (nil:
// nothing to ship).
func (f *follower) nextBatch() *state.LogChunk {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.inflight != nil {
		return f.inflight
	}
	if f.dropped > 0 && len(f.pending) < maxBuffered {
		f.pending = append(f.pending, state.LogLine{
			Time: f.m.opts.Now().UTC(), Stream: state.StreamSystem, Step: f.step,
			Text: fmt.Sprintf("launchroom: %d log lines were dropped (more than %d lines per second, or the dashboard was unreachable)", f.dropped, f.m.opts.Rate),
		})
		f.dropped = 0
	}
	if len(f.pending) == 0 {
		return nil
	}
	n := min(len(f.pending), batchLines)
	seq := max(f.cur.Seq+1, uint64(max(f.m.opts.Now().UnixMicro(), 1))) //nolint:gosec // positive
	f.cur.Seq = seq
	f.inflight = &state.LogChunk{
		Source: state.LogSource{Kind: state.LogSourceWorkload, ID: string(f.id)}, Seq: seq,
		Lines: append([]state.LogLine(nil), f.pending[:n]...),
	}
	f.pending = f.pending[n:]
	return f.inflight
}

func (f *follower) save(c cursor) {
	data, err := json.Marshal(c)
	if err != nil {
		return
	}
	if err := os.MkdirAll(f.m.opts.Dir, 0o700); err != nil {
		return
	}
	if err := atomicfile.Write(f.m.cursorPath(f.id), data, 0o600); err != nil {
		f.m.opts.Log.Debug("runtime log cursor not saved", "workload", f.id, "err", err)
	}
}
