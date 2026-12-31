package main

import (
	"context"
	"errors"
	"testing"
	"testing/synctest"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
	"github.com/vantezzen/launchroom/daemon/internal/tasks/taskstest"
)

func TestReportTimer(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		rt := newReportTimer()
		start := time.Now()
		next := func(want time.Duration) {
			t.Helper()
			if !rt.wait(t.Context()) || time.Since(start) != want {
				t.Fatalf("report after %s, want %s", time.Since(start), want)
			}
		}
		none := func(d time.Duration) {
			t.Helper()
			ctx, cancel := context.WithTimeout(t.Context(), d)
			defer cancel()
			if rt.wait(ctx) {
				t.Fatalf("a report nobody asked for after %s", time.Since(start))
			}
			start = time.Now()
		}
		rt.now()
		next(0)
		rt.now()
		next(minReportGap)
		none(time.Minute)

		rt.later()
		next(laterReport)
		none(time.Minute)

		// An immediate report takes the waiting one with it.
		rt.later()
		time.AfterFunc(4*time.Second, rt.now)
		next(4 * time.Second)
		none(time.Minute)

		// So does one that is about to be sent.
		rt.now()
		next(0)
		rt.now()
		time.AfterFunc(minReportGap/2, func() { rt.now(); rt.later() })
		next(minReportGap)
		none(time.Minute)
	})
}

func TestTaskPollingFollowsTheNudgeConnection(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		rt := &daemonRuntime{}
		cp := &taskstest.ControlPlane{}
		runner := tasks.New(tasks.Options{Client: cp, Announced: rt.nudged.Load, Handlers: map[state.TaskType]tasks.Handler{state.TaskBuild: nil}})
		runners := []*tasks.Runner{runner}
		ctx, cancel := context.WithCancel(t.Context())
		defer cancel()
		go runner.Run(ctx)
		leases := func(d time.Duration, low, high int) {
			t.Helper()
			time.Sleep(d)
			synctest.Wait()
			cp.Mu.Lock()
			defer cp.Mu.Unlock()
			if n := len(cp.LeaseReqs); n < low || n > high {
				t.Fatalf("%d leases, want %d to %d", n, low, high)
			}
			cp.LeaseReqs = nil
		}
		leases(0, 1, 1)
		leases(5*time.Minute, 27, 34) // every 10 s, 10 % jitter

		rt.setNudged(true, runners)
		leases(time.Second, 1, 1)
		leases(5*time.Minute, 4, 6)

		// Lost: every 10 s again at once, and failed attempts to connect
		// add nothing.
		rt.setNudged(false, runners)
		leases(time.Second, 1, 1)
		rt.setNudged(false, runners)
		leases(time.Second, 0, 0)
		leases(10*time.Second, 1, 1)
	})
}

// A pass that only checked again is not worth a report of its own; anything
// a person or a deployment waits for is.
func TestPassFingerprint(t *testing.T) {
	at := time.Date(2026, 12, 30, 12, 0, 0, 0, time.UTC)
	status := func(edit func(*state.WorkloadStatus)) string {
		checked := at
		w := state.WorkloadStatus{ID: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9Q4", Phase: state.PhaseHealthy, ObservedAt: at,
			Health: &state.ProbeStatus{State: state.ProbePassing, LastCheckedAt: &checked, Attempts: 3}}
		if edit != nil {
			edit(&w)
		}
		return passFingerprint(nil, 7, []state.WorkloadStatus{w}, &state.IngressStatus{State: state.IngressApplied, Routes: 1}, nil)
	}
	base := status(nil)
	if got := status(func(w *state.WorkloadStatus) {
		later := at.Add(time.Minute)
		w.ObservedAt, w.Health.LastCheckedAt, w.Health.Attempts = later, &later, 9
	}); got != base {
		t.Error("new times and counters alone are reported at once")
	}
	for name, got := range map[string]string{
		"phase":   status(func(w *state.WorkloadStatus) { w.Phase = state.PhaseStarting }),
		"health":  status(func(w *state.WorkloadStatus) { w.Health.State = state.ProbeFailing }),
		"message": status(func(w *state.WorkloadStatus) { w.Message = "exited" }),
		"failure": passFingerprint(errors.New("docker"), 7, nil, nil, nil),
		"version": passFingerprint(nil, 8, nil, nil, nil),
	} {
		if got == base {
			t.Errorf("a changed %s waits for the next report", name)
		}
	}
}
