package tasks

import (
	"context"
	"os"
	"path/filepath"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks/taskstest"
)

// countingRunner returns a runner whose logs handler counts its runs.
func countingRunner(cp *taskstest.ControlPlane, j *Journal, now func() time.Time) (*Runner, *atomic.Int32) {
	var runs atomic.Int32
	r := New(Options{Client: cp, Journal: j, Now: now, Handlers: map[state.TaskType]Handler{
		state.TaskLogs: func(context.Context, state.Task) (state.TaskResults, error) {
			runs.Add(1)
			return state.TaskResults{}, nil
		},
	}})
	return r, &runs
}

// TestReplayedLeaseIsNotRunAgain: the same (task, attempt) leased again,
// after the first run finished or after a restart, is never started a
// second time; a new attempt of the task is (PROTOCOL-2).
func TestReplayedLeaseIsNotRunAgain(t *testing.T) {
	path := filepath.Join(t.TempDir(), "tasks-started.json")
	j, err := OpenJournal(path, nil)
	if err != nil {
		t.Fatal(err)
	}
	cp := &taskstest.ControlPlane{}
	r, runs := countingRunner(cp, j, nil)
	task := taskstest.Task(bTask, state.TaskLogs, &state.LogsSpec{Workload: wl}, time.Hour)

	cp.Lease = []state.Task{task}
	r.LeaseOnce(t.Context())
	r.Wait()
	cp.Lease = []state.Task{task}
	r.LeaseOnce(t.Context())
	r.Wait()
	if got := runs.Load(); got != 1 {
		t.Fatalf("replayed lease ran %d times", got)
	}

	// A restarted launchroomd reads the journal.
	j2, err := OpenJournal(path, nil)
	if err != nil {
		t.Fatal(err)
	}
	r2, runs2 := countingRunner(cp, j2, nil)
	cp.Lease = []state.Task{task}
	r2.LeaseOnce(t.Context())
	r2.Wait()
	if got := runs2.Load(); got != 0 {
		t.Fatalf("replayed lease ran after a restart (%d)", got)
	}

	next := task
	next.Attempt++
	cp.Lease = []state.Task{next}
	r2.LeaseOnce(t.Context())
	r2.Wait()
	if got := runs2.Load(); got != 1 {
		t.Fatalf("new attempt ran %d times", got)
	}
}

// TestExpiredLeaseIsNotStarted: a lease past leaseExpiresAt plus the
// tolerated clock skew is not started (PROTOCOL-2).
func TestExpiredLeaseIsNotStarted(t *testing.T) {
	now := time.Now()
	cases := map[string]struct {
		expires time.Time
		runs    int32
	}{
		"current":           {now.Add(time.Minute), 1},
		"within skew":       {now.Add(-LeaseSkewTolerance + time.Second), 1},
		"expired long ago":  {now.Add(-LeaseSkewTolerance - time.Second), 0},
		"zero (never sent)": {time.Time{}, 0},
	}
	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			cp := &taskstest.ControlPlane{}
			r, runs := countingRunner(cp, nil, func() time.Time { return now })
			task := taskstest.Task(bTask, state.TaskLogs, &state.LogsSpec{Workload: wl}, time.Hour)
			task.LeaseExpiresAt = tc.expires
			cp.Lease = []state.Task{task}
			r.LeaseOnce(t.Context())
			r.Wait()
			if got := runs.Load(); got != tc.runs {
				t.Fatalf("runs = %d, want %d", got, tc.runs)
			}
		})
	}
}

func TestJournalForgetsAfterDeadlineAndFailsClosed(t *testing.T) {
	now := time.Now()
	clock := now
	j, err := OpenJournal("", func() time.Time { return clock })
	if err != nil {
		t.Fatal(err)
	}
	task := taskstest.Task(bTask, state.TaskLogs, &state.LogsSpec{Workload: wl}, time.Minute)
	task.Deadline = now.Add(time.Minute)
	if err := j.Start(task); err != nil {
		t.Fatal(err)
	}
	if err := j.Start(task); err == nil {
		t.Fatal("second start accepted")
	}
	clock = now.Add(2 * time.Minute)
	if err := j.Start(task); err != nil {
		t.Fatalf("not forgotten after its deadline: %v", err)
	}

	// A journal that can't be written refuses the start.
	dir := filepath.Join(t.TempDir(), "missing", "dir")
	bad, err := OpenJournal(filepath.Join(dir, "tasks-started.json"), nil)
	if err != nil {
		t.Fatal(err)
	}
	if err := bad.Start(task); err == nil {
		t.Fatal("start accepted although it could not be recorded")
	}

	corrupt := filepath.Join(t.TempDir(), "tasks-started.json")
	if err := os.WriteFile(corrupt, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := OpenJournal(corrupt, nil); err == nil {
		t.Fatal("corrupt journal opened")
	}
}
