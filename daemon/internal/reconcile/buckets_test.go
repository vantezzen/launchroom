package reconcile

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http/httptest"
	"net/netip"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/s3/s3test"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func bucketSpec() *state.BucketsSpec {
	return &state.BucketsSpec{Port: 7070, AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1",
		Buckets: []state.BucketSpec{{Name: "uploads"}, {Name: "public-assets", Public: true}}}
}

func TestSetupBucketsCreatesAndSetsPolicies(t *testing.T) {
	srv := s3test.New("ROOTKEY")
	hs := httptest.NewServer(srv)
	defer hs.Close()
	ap := netip.MustParseAddrPort(hs.Listener.Addr().String())
	spec := bucketSpec()
	for range 2 { // idempotent
		if err := SetupBuckets(context.Background(), ap, spec, "ROOTKEY", "secret"); err != nil {
			t.Fatal(err)
		}
	}
	if !srv.HasBucket("uploads") || !srv.HasBucket("public-assets") {
		t.Fatal("buckets missing")
	}
	if srv.Policy("uploads") != "" {
		t.Fatal("private bucket got a policy")
	}
	var doc struct {
		Statement []struct {
			Effect, Principal string
			Action, Resource  []string
		}
	}
	if err := json.Unmarshal([]byte(srv.Policy("public-assets")), &doc); err != nil || len(doc.Statement) != 1 {
		t.Fatalf("policy %q: %v", srv.Policy("public-assets"), err)
	}
	st := doc.Statement[0]
	if st.Effect != "Allow" || st.Principal != "*" || len(st.Action) != 1 || st.Action[0] != "s3:GetObject" || st.Resource[0] != "arn:aws:s3:::public-assets/*" {
		t.Fatalf("statement %+v", st)
	}
	spec.Buckets[1].Public = false
	if err := SetupBuckets(context.Background(), ap, spec, "ROOTKEY", "secret"); err != nil || srv.Policy("public-assets") != "" {
		t.Fatalf("making private: %v %q", err, srv.Policy("public-assets"))
	}
}

func TestBucketStepRunsOnceAndBacksOff(t *testing.T) {
	now := time.Date(2026, 12, 7, 10, 0, 0, 0, time.UTC)
	var mu sync.Mutex
	clock := func() time.Time { mu.Lock(); defer mu.Unlock(); return now }
	advance := func(d time.Duration) { mu.Lock(); now = now.Add(d); mu.Unlock() }
	var calls atomic.Int32
	fail := atomic.Bool{}
	fail.Store(true)
	done := make(chan struct{}, 16)
	r := &Reconciler{
		o: Options{
			Now: clock, Log: slog.New(slog.DiscardHandler), OnProgress: func() {},
			OpenEnv: func(*state.WorkloadSpec) (map[string]secret.Secret, error) {
				return map[string]secret.Secret{"ROOT_ACCESS_KEY": "a", "ROOT_SECRET_KEY": "b"}, nil
			},
			BucketSetup: func(_ context.Context, ap netip.AddrPort, _ *state.BucketsSpec, access, _ secret.Secret) error {
				defer func() { done <- struct{}{} }()
				calls.Add(1)
				if ap.Port() != 7070 || access.Reveal() != "a" {
					t.Errorf("setup got %v", ap)
				}
				if fail.Load() {
					return errors.New("not ready")
				}
				return nil
			},
		},
		observed: map[state.WorkloadID]observed{},
	}
	wl := state.WorkloadSpec{ID: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8", Role: state.RoleServing, Buckets: bucketSpec()}
	ns := &state.NodeState{Workloads: []state.WorkloadSpec{wl}}
	r.observed[wl.ID] = observed{c: docker.Container{ID: "c1", State: docker.StateRunning}, ip: netip.MustParseAddr("10.0.0.5")}
	pass := func() {
		r.buckets(context.Background(), ns)
	}
	wait := func() {
		select {
		case <-done:
		case <-time.After(5 * time.Second):
			t.Fatal("setup didn't run")
		}
		// let bucketDone record the outcome
		for range 100 {
			r.bucketBook.mu.Lock()
			busy := r.bucketBook.inflight[wl.ID]
			r.bucketBook.mu.Unlock()
			if !busy {
				return
			}
			time.Sleep(time.Millisecond)
		}
	}
	pass()
	wait()
	pass() // within the backoff: not again
	if calls.Load() != 1 {
		t.Fatalf("%d calls within the backoff", calls.Load())
	}
	if r.bucketIssue(wl.ID, clock()) != nil {
		t.Fatal("issue reported at once")
	}
	advance(20 * time.Second)
	pass()
	wait()
	advance(time.Minute)
	if is := r.bucketIssue(wl.ID, clock()); is == nil || is.Kind != state.IssueBucketSetup {
		t.Fatalf("issue %+v", is)
	}
	fail.Store(false)
	advance(time.Hour)
	pass()
	wait()
	if r.bucketIssue(wl.ID, clock()) != nil {
		t.Fatal("issue not cleared")
	}
	pass()
	if calls.Load() != 3 {
		t.Fatalf("%d calls, want 3", calls.Load())
	}
	// A new container runs the step again.
	r.observed[wl.ID] = observed{c: docker.Container{ID: "c2", State: docker.StateRunning}, ip: netip.MustParseAddr("10.0.0.6")}
	pass()
	wait()
	if calls.Load() != 4 {
		t.Fatalf("%d calls after a new container", calls.Load())
	}
}
