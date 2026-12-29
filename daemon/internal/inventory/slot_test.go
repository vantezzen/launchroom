package inventory

import (
	"context"
	"errors"
	"sync/atomic"
	"testing"
	"testing/synctest"
	"time"
)

// scanFor is a scan that needs d and stops when canceled.
func scanFor(d time.Duration, runs *atomic.Int32) func(context.Context) error {
	return func(ctx context.Context) error {
		runs.Add(1)
		select {
		case <-time.After(d):
			return nil
		case <-ctx.Done():
			return ctx.Err()
		}
	}
}

func TestScanMakesWayForBuilds(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		slots, preempt := make(chan struct{}, 1), make(chan struct{})
		var runs atomic.Int32
		done := make(chan error, 1)
		go func() { done <- inSlot(t.Context(), slots, preempt, scanFor(3*time.Minute, &runs)) }()
		for i := range maxYields {
			time.Sleep(time.Minute)
			start := time.Now()
			preempt <- struct{}{}
			slots <- struct{}{}
			if waited := time.Since(start); waited != 0 {
				t.Fatalf("build %d waited %s", i, waited)
			}
			time.Sleep(time.Minute) // the build
			<-slots
			before := runs.Load()
			time.Sleep(settle - time.Second)
			if runs.Load() != before {
				t.Fatal("the scan started again while the new version starts")
			}
			time.Sleep(2 * time.Second)
		}
		// It gave way often enough: the next build waits for its end.
		time.Sleep(time.Minute)
		select {
		case preempt <- struct{}{}:
			t.Fatal("the scan gave way again")
		case <-time.After(time.Second):
		}
		if err := <-done; err != nil || runs.Load() != maxYields+1 {
			t.Fatalf("scan: %v after %d runs", err, runs.Load())
		}
		if len(slots) != 0 {
			t.Fatal("the scan kept its slot")
		}
	})
}

func TestScanErrorsAreKept(t *testing.T) {
	want := errors.New("no such image")
	if err := inSlot(t.Context(), make(chan struct{}, 1), make(chan struct{}), func(context.Context) error { return want }); !errors.Is(err, want) {
		t.Fatalf("err = %v", err)
	}
	ctx, cancel := context.WithCancel(t.Context())
	cancel()
	var runs atomic.Int32
	if err := inSlot(ctx, make(chan struct{}, 1), nil, scanFor(time.Minute, &runs)); err == nil {
		t.Fatal("a canceled task succeeded")
	}
}
