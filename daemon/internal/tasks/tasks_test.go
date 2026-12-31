package tasks

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks/taskstest"
)

const (
	wl      = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7")
	bServer = state.ServerID("srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK")
	bTask   = state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9P0")
)

func TestUnsupportedAndLeaseTypes(t *testing.T) {
	cp := &taskstest.ControlPlane{}
	r := New(Options{Client: cp, Handlers: map[state.TaskType]Handler{state.TaskLogs: func(context.Context, state.Task) (state.TaskResults, error) { return state.TaskResults{}, nil }}})
	const id = state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N1")
	cp.Lease = []state.Task{taskstest.Task(id, state.TaskBuild, &state.BuildSpec{}, time.Minute)}
	r.LeaseOnce(t.Context())
	r.wg.Wait()
	done := cp.Completion(id)
	if done == nil || done.Outcome != state.OutcomeFailed || !strings.Contains(done.Error, "not supported") || done.Attempt != 2 {
		t.Fatalf("%+v", done)
	}
	if got := cp.LeaseReqs[0].Types; len(got) != 1 || got[0] != state.TaskLogs {
		t.Fatalf("leased types %v", got)
	}
	if err := cp.LeaseReqs[0].Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestHandlerOutcomes(t *testing.T) {
	cp := &taskstest.ControlPlane{CompleteErr: []error{&controlplane.APIError{Status: 503}}} // first completion attempt fails transiently
	r := New(Options{Client: cp, HeartbeatEvery: 10 * time.Millisecond, Handlers: map[state.TaskType]Handler{
		state.TaskLogs: func(ctx context.Context, t state.Task) (state.TaskResults, error) {
			switch t.ID {
			case "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N2":
				return state.TaskResults{}, errors.New("boom")
			case "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N3":
				panic("bug")
			case "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N4":
				<-ctx.Done()
				return state.TaskResults{}, ctx.Err()
			case "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N5":
				return state.TaskResults{}, fmt.Errorf("one call: %w", context.DeadlineExceeded)
			}
			return state.TaskResults{}, nil
		},
	}})
	ids := []state.TaskID{"tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N1", "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N2", "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N3", "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N4", "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N5"}
	for i, id := range ids {
		d := time.Minute
		if i == 3 {
			d = 100 * time.Millisecond
		}
		cp.Lease = append(cp.Lease, taskstest.Task(id, state.TaskLogs, &state.LogsSpec{Workload: wl}, d))
	}
	r.LeaseOnce(t.Context())
	r.wg.Wait()
	want := []state.TaskOutcome{state.OutcomeSucceeded, state.OutcomeFailed, state.OutcomeFailed, state.OutcomeFailed, state.OutcomeFailed}
	for i, id := range ids {
		if got := cp.Completion(id); got == nil || got.Outcome != want[i] {
			t.Errorf("%s: %+v", id, got)
		}
	}
	if !strings.Contains(cp.Completion(ids[2]).Error, "panicked") || cp.Completion(ids[3]).Error != "deadline exceeded" ||
		!strings.HasPrefix(cp.Completion(ids[4]).Error, "one call: ") {
		t.Error("error messages")
	}
}

func TestCancelledByDashboard(t *testing.T) {
	cp := &taskstest.ControlPlane{Cancel: true}
	r := New(Options{Client: cp, HeartbeatEvery: 10 * time.Millisecond, Handlers: map[state.TaskType]Handler{
		state.TaskLogs: func(ctx context.Context, _ state.Task) (state.TaskResults, error) {
			<-ctx.Done()
			return state.TaskResults{}, ctx.Err()
		},
	}})
	const id = state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N5")
	cp.Lease = []state.Task{taskstest.Task(id, state.TaskLogs, &state.LogsSpec{Workload: wl}, time.Minute)}
	r.LeaseOnce(t.Context())
	r.wg.Wait()
	if got := cp.Completion(id); got == nil || got.Outcome != state.OutcomeCancelled {
		t.Fatalf("%+v", got)
	}
}

// A "task.cancelled" nudge (HeartbeatAll) makes a running task learn of its
// cancellation at once, not at its next scheduled heartbeat.
func TestHeartbeatAllDeliversCancellationAtOnce(t *testing.T) {
	cp := &taskstest.ControlPlane{Cancel: true}
	started := make(chan struct{})
	r := New(Options{Client: cp, HeartbeatEvery: time.Hour, Handlers: map[state.TaskType]Handler{
		state.TaskLogs: func(ctx context.Context, _ state.Task) (state.TaskResults, error) {
			close(started)
			<-ctx.Done()
			return state.TaskResults{}, ctx.Err()
		},
	}})
	const id = state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9N6")
	cp.Lease = []state.Task{taskstest.Task(id, state.TaskLogs, &state.LogsSpec{Workload: wl}, time.Minute)}
	r.LeaseOnce(t.Context())
	<-started
	r.HeartbeatAll()
	done := make(chan struct{})
	go func() { r.Wait(); close(done) }()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("the task did not stop after HeartbeatAll")
	}
	if got := cp.Completion(id); got == nil || got.Outcome != state.OutcomeCancelled {
		t.Fatalf("%+v", got)
	}
}

// While new tasks are announced, polling is the safety net and runs less often.
func TestPollsLessWhileTasksAreAnnounced(t *testing.T) {
	announced := false
	r := New(Options{Interval: 10 * time.Second, Announced: func() bool { return announced }})
	if got := r.interval(); got != 10*time.Second {
		t.Fatalf("without announcements: %s", got)
	}
	announced = true
	if got := r.interval(); got != time.Minute {
		t.Fatalf("with announcements: %s", got)
	}
}

// A build that waited for the slot is leased when the slot frees up, not at
// the next poll.
func TestLeasesAgainWhenASlotFreesUp(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		cp := &taskstest.ControlPlane{Lease: []state.Task{taskstest.Task(bTask, state.TaskBuild, &state.BuildSpec{}, time.Hour)}}
		r := New(Options{Client: cp, Interval: time.Hour, MaxConcurrent: 1, Handlers: map[state.TaskType]Handler{
			state.TaskBuild: func(context.Context, state.Task) (state.TaskResults, error) {
				time.Sleep(20 * time.Second)
				return state.TaskResults{}, nil
			},
		}})
		ctx, cancel := context.WithCancel(t.Context())
		defer cancel()
		go r.Run(ctx)
		time.Sleep(21 * time.Second)
		synctest.Wait()
		cp.Mu.Lock()
		defer cp.Mu.Unlock()
		if len(cp.LeaseReqs) != 2 {
			t.Fatalf("%d leases, want one at the start and one after the build", len(cp.LeaseReqs))
		}
	})
}

// The first lines ship within a second, the following ones together.
func TestTaskLogBatches(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		cp := &taskstest.ControlPlane{}
		s := NewTaskLogShipper(t.Context(), cp, bTask, 1)
		var shipped []int // batches after each second
		for range 10 {
			s.Line("build", state.StreamStdout, "a line")
			time.Sleep(time.Second)
			synctest.Wait()
			shipped = append(shipped, len(cp.ShippedBatches()))
		}
		if want := []int{1, 1, 1, 2, 2, 2, 3, 3, 3, 4}; !slices.Equal(shipped, want) {
			t.Fatalf("batches after each second %v, want %v", shipped, want)
		}
		s.Line("build", state.StreamStdout, "the last line")
		s.Close()
		if n := len(cp.ShippedLines()); n != 11 {
			t.Fatalf("%d lines after Close, want 11", n)
		}
	})
}
