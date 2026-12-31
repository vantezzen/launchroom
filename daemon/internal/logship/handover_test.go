package logship

import (
	"context"
	"errors"
	"fmt"
	"os"
	"slices"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// dashboard stores batches like the control plane: a chunk whose seq it has
// is ignored. While lost > 0 it stores a batch but the answer never arrives.
type dashboard struct {
	mu     sync.Mutex
	seen   map[uint64]bool
	stored []state.LogLine
	lost   int
	down   bool
	calls  int
}

func (d *dashboard) ShipLogs(_ context.Context, b *state.LogBatch) error {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.calls++
	if d.down {
		return errors.New("connection refused")
	}
	for _, c := range b.Chunks {
		if d.seen[c.Seq] {
			continue
		}
		if d.seen == nil {
			d.seen = map[uint64]bool{}
		}
		d.seen[c.Seq] = true
		d.stored = append(d.stored, c.Lines...)
	}
	if d.lost > 0 {
		d.lost--
		return errors.New("timeout awaiting response headers")
	}
	return nil
}

func (d *dashboard) texts() []string {
	d.mu.Lock()
	defer d.mu.Unlock()
	out := make([]string, 0, len(d.stored))
	for _, l := range d.stored {
		out = append(out, l.Text)
	}
	return out
}

func (d *dashboard) shipCalls() int {
	d.mu.Lock()
	defer d.mu.Unlock()
	return d.calls
}

func (d *dashboard) setDown(down bool) {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.down = down
}

func numbered(t0 time.Time, from, to int) []docker.LogLine {
	var out []docker.LogLine
	for i := from; i < to; i++ {
		out = append(out, docker.LogLine{Stream: "stdout", Time: t0.Add(time.Duration(i) * time.Millisecond), Text: fmt.Sprintf("line %d", i)})
	}
	return out
}

func wantOnce(t *testing.T, got []string, n int) {
	t.Helper()
	want := make([]string, 0, n)
	for i := range n {
		want = append(want, fmt.Sprintf("line %d", i))
	}
	if !slices.Equal(got, want) {
		t.Fatalf("stored %d lines, want every one of %d once in order: %v", len(got), n, got)
	}
}

// A batch that was stored but whose answer was lost is sent again unchanged.
func TestLostAnswerStoresLinesOnce(t *testing.T) {
	d := dockerfake.New(srvID)
	id := running(t, d)
	d.Logs[id] = numbered(time.Now().Add(-time.Minute).UTC(), 0, 20)
	cp := &dashboard{lost: 1}
	m := New(Options{Docker: d, Client: cp, Dir: t.TempDir(), FlushEvery: 10 * time.Millisecond})
	m.Sync(t.Context(), nodeState(true))
	waitFor(t, "the retry", func() bool { return cp.shipCalls() >= 2 })
	m.Stop()
	wantOnce(t, cp.texts(), 20)
}

// A starting workload's output is not shipped again when its runtime logs
// start being shipped, whether it is still starting or settled before.
func TestStartupHandsOverItsPosition(t *testing.T) {
	for _, settled := range []bool{false, true} {
		t.Run(fmt.Sprintf("settled=%v", settled), func(t *testing.T) {
			d := dockerfake.New(srvID)
			id := running(t, d)
			d.Logs[id] = numbered(time.Now().Add(-time.Minute).UTC(), 0, 20)
			cp := &dashboard{}
			m := New(Options{Docker: d, Client: cp, Dir: t.TempDir(), FlushEvery: 10 * time.Millisecond})
			m.SyncStartup(t.Context(), []state.WorkloadID{wl})
			waitFor(t, "the startup lines", func() bool { return len(cp.texts()) >= 20 })
			if settled {
				m.SyncStartup(t.Context(), nil)
			}
			m.Sync(t.Context(), nodeState(true))
			time.Sleep(300 * time.Millisecond)
			m.Stop()
			wantOnce(t, cp.texts(), 20)
		})
	}
}

// Lines beyond the startup budget are still shipped once the runtime
// follower takes over, and a batch the startup follower couldn't get an
// answer for is stored once.
func TestHandoverContinuesAfterTheBudgetAndALostAnswer(t *testing.T) {
	d := dockerfake.New(srvID)
	id := running(t, d)
	d.Logs[id] = numbered(time.Now().Add(-time.Minute).UTC(), 0, StartupLines+50)
	cp := &dashboard{lost: 1}
	m := New(Options{Docker: d, Client: cp, Dir: t.TempDir(), FlushEvery: 10 * time.Millisecond, Rate: 100000, Burst: 100000})
	m.SyncStartup(t.Context(), []state.WorkloadID{wl})
	waitFor(t, "the first batch", func() bool { return cp.shipCalls() >= 1 })
	m.Sync(t.Context(), nodeState(true))
	want := func() []string {
		var app []string
		for _, text := range cp.texts() {
			if text != "launchroom: the deployment log keeps the first 1000 lines of the container's output" {
				app = append(app, text)
			}
		}
		return app
	}
	waitFor(t, "every line", func() bool { return len(want()) >= StartupLines+50 })
	m.Stop()
	wantOnce(t, want(), StartupLines+50)
}

// A workload that starts again after it settled ships the new run, not its
// whole history.
func TestSecondStartShipsTheNewRunOnly(t *testing.T) {
	d := dockerfake.New(srvID)
	id := running(t, d)
	t0 := time.Now().Add(-time.Hour).UTC()
	d.Logs[id] = numbered(t0, 0, 5)
	cp := &dashboard{}
	m := New(Options{Docker: d, Client: cp, Dir: t.TempDir(), FlushEvery: 10 * time.Millisecond})
	m.SyncStartup(t.Context(), []state.WorkloadID{wl})
	waitFor(t, "the first start", func() bool { return len(cp.texts()) == 5 })
	m.SyncStartup(t.Context(), nil)
	m.Stop()

	// The fake container started just now, after "between" was printed.
	d.Logs[id] = append(d.Logs[id],
		docker.LogLine{Stream: "stdout", Time: t0.Add(time.Minute), Text: "between"},
		docker.LogLine{Stream: "stdout", Time: time.Now().Add(time.Second).UTC(), Text: "second start"})
	m.SyncStartup(t.Context(), []state.WorkloadID{wl})
	waitFor(t, "the second start", func() bool { return len(cp.texts()) == 6 })
	m.Stop()
	if got := cp.texts()[5]; got != "second start" {
		t.Fatalf("got %q", got)
	}
}

// While the dashboard is away the batch in flight is the oldest: a full
// buffer drops it too, so a batch that is never accepted can't block.
func TestFullBufferDropsTheBatchInFlight(t *testing.T) {
	d := dockerfake.New(srvID)
	id := running(t, d)
	n := maxBuffered + batchLines + 10
	d.Logs[id] = numbered(time.Now().Add(-time.Minute).UTC(), 0, n)
	cp := &dashboard{}
	cp.setDown(true)
	f := newFollower(New(Options{Docker: d, Client: cp, Dir: t.TempDir(), Rate: 100000, Burst: 100000}), wl)
	for _, l := range d.Logs[id][:batchLines] {
		f.add(l)
	}
	if err := f.flush(t.Context(), false); err == nil || f.inflight == nil {
		t.Fatal("the failed batch is not kept")
	}
	for _, l := range d.Logs[id][batchLines:] {
		f.add(l)
	}
	if err := f.flush(t.Context(), false); err == nil || f.inflight != nil {
		t.Fatal("the batch in flight still blocks a full buffer")
	}
	cp.setDown(false)
	if err := f.flush(t.Context(), false); err != nil {
		t.Fatal(err)
	}
	got := cp.texts()
	notice := fmt.Sprintf("launchroom: %d log lines were dropped (more than 100000 lines per second, or the dashboard was unreachable)", batchLines+10)
	if want := []string{fmt.Sprintf("line %d", n-1), notice}; !slices.Equal(got[len(got)-2:], want) {
		t.Fatalf("last lines %q, want %q", got[len(got)-2:], want)
	}
}

// Cursors go with their workload, not with the setting.
func TestCursorsAreForgottenWithTheWorkload(t *testing.T) {
	d := dockerfake.New(srvID)
	id := running(t, d)
	d.Logs[id] = numbered(time.Now().Add(-time.Minute).UTC(), 0, 3)
	cp := &dashboard{}
	m := New(Options{Docker: d, Client: cp, Dir: t.TempDir(), FlushEvery: 10 * time.Millisecond})
	exists := func() bool { _, err := os.Stat(m.cursorPath(wl)); return err == nil }
	m.Sync(t.Context(), nodeState(true))
	waitFor(t, "the cursor", exists)
	m.Sync(t.Context(), nodeState(false))
	if !exists() {
		t.Fatal("turning shipping off forgot the position")
	}
	m.Stop()
	m.Sync(t.Context(), &state.NodeState{})
	if exists() {
		t.Fatal("the cursor outlived its workload")
	}
}
