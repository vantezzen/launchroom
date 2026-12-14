package bucketmirror

import (
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/objectcopy"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/s3/s3test"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	mirrorID state.ServiceInstanceID = "sin_01J9Z8X7W6V5T4S3R2Q1P0N9N5"
	bucketWL state.WorkloadID        = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8"
)

type loopback struct{}

func (loopback) WorkloadAddress(context.Context, state.WorkloadID) (string, netip.Addr, error) {
	return "c", netip.MustParseAddr("127.0.0.1"), nil
}

func port(t *testing.T, raw string) int {
	t.Helper()
	u, _ := url.Parse(raw)
	p, err := strconv.Atoi(u.Port())
	if err != nil {
		t.Fatal(err)
	}
	return p
}

type rig struct {
	primary, copy *s3test.Server
	ns            *state.NodeState
	m             *Manager
	kicks         atomic.Int64
}

func newRig(t *testing.T, copyAddr string) *rig {
	t.Helper()
	r := &rig{primary: s3test.New("ROOTKEY"), copy: s3test.New("ROOTKEY")}
	hp := httptest.NewServer(r.primary)
	t.Cleanup(hp.Close)
	if copyAddr == "" {
		hc := httptest.NewServer(r.copy)
		t.Cleanup(hc.Close)
		copyAddr = fmt.Sprintf("127.0.0.1:%d", port(t, hc.URL))
	}
	r.primary.CreateBucket("uploads")
	r.ns = &state.NodeState{
		ServerID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK",
		Workloads: []state.WorkloadSpec{{ID: bucketWL, Role: state.RoleServing, Buckets: &state.BucketsSpec{
			Port: state.Port(port(t, hp.URL)), AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1",
			Buckets: []state.BucketSpec{{Name: "uploads"}},
		}}},
		BucketMirrors: []state.BucketMirrorSpec{{ID: mirrorID, Workload: bucketWL, Target: state.AddrPort(copyAddr), TargetServer: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MZ", Interval: "30s"}},
	}
	r.m = New(Options{
		Runtime: loopback{},
		WorkloadEnv: func(state.WorkloadID) (map[string]secret.Secret, error) {
			return map[string]secret.Secret{"ROOT_ACCESS_KEY": "ROOTKEY", "ROOT_SECRET_KEY": "root-secret"}, nil
		},
		AllowTarget: func(a state.AddrPort) (netip.AddrPort, error) { return a.Parse() },
		OnChange:    func() { r.kicks.Add(1) },
		Copy:        objectcopy.Options{PartSize: 1 << 20, RetryDelay: time.Millisecond, Tries: 1},
	})
	t.Cleanup(func() { r.m.Stop(context.Background()) })
	return r
}

func (r *rig) waitFor(t *testing.T, what string, ok func(s state.BucketMirrorStatus) bool) state.BucketMirrorStatus {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		if st := r.m.Status(); len(st) == 1 && ok(st[0]) {
			return st[0]
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatalf("timed out waiting for %s: %+v", what, r.m.Status())
	return state.BucketMirrorStatus{}
}

func TestManagerSyncsAndReports(t *testing.T) {
	r := newRig(t, "")
	for i := range 20 {
		r.primary.Put("uploads", fmt.Sprintf("f/%02d", i), []byte(strings.Repeat("z", i+1)), nil)
	}
	ctx := context.Background()
	r.m.Sync(ctx, r.ns)
	st := r.waitFor(t, "the first pass", func(s state.BucketMirrorStatus) bool {
		return s.State == state.BucketMirrorIdle && s.LastSyncedAt != nil
	})
	if st.Objects != 20 || st.ObjectsBehind != 0 || st.Guard || st.Error != "" || st.LastPassAt == nil || len(r.copy.Keys("uploads")) != 20 {
		t.Fatalf("status %+v, copy %v", st, r.copy.Keys("uploads"))
	}
	if r.kicks.Load() == 0 {
		t.Fatal("no report kicked")
	}

	// A mass deletion: the guard holds it; a confirmation wakes the loop
	// and the deletions go through.
	for i := range 15 {
		r.primary.Delete("uploads", fmt.Sprintf("f/%02d", i))
	}
	// A changed approval wakes the loop; 1 doesn't cover the 15.
	r.m.Sync(ctx, withApproval(r.ns, 1))
	st = r.waitFor(t, "the guard", func(s state.BucketMirrorStatus) bool { return s.Guard })
	if st.PendingDeletes != 15 || len(r.copy.Keys("uploads")) != 20 || st.LastSyncedAt == nil {
		t.Fatalf("guard status %+v", st)
	}
	r.m.Sync(ctx, withApproval(r.ns, 15))
	st = r.waitFor(t, "the approved deletions", func(s state.BucketMirrorStatus) bool {
		return !s.Guard && s.PendingDeletes == 0 && s.State == state.BucketMirrorIdle
	})
	if len(r.copy.Keys("uploads")) != 5 {
		t.Fatalf("copy %v", r.copy.Keys("uploads"))
	}

	// Removed from the NodeState: the loop stops and its status goes.
	r.m.Sync(ctx, &state.NodeState{})
	if st := r.m.Status(); len(st) != 0 {
		t.Fatalf("status after removal %+v", st)
	}
}

func withApproval(ns *state.NodeState, n int64) *state.NodeState {
	c := *ns
	c.BucketMirrors = []state.BucketMirrorSpec{ns.BucketMirrors[0]}
	c.BucketMirrors[0].ApprovedDeletes = n
	return &c
}

func TestManagerReportsFailures(t *testing.T) {
	// Nothing listens on the copy's address.
	l := httptest.NewServer(http.NotFoundHandler())
	addr := fmt.Sprintf("127.0.0.1:%d", port(t, l.URL))
	l.Close()
	r := newRig(t, addr)
	r.m.Sync(context.Background(), r.ns)
	st := r.waitFor(t, "the failure", func(s state.BucketMirrorStatus) bool { return s.State == state.BucketMirrorFailing })
	if !strings.Contains(st.Error, "can't reach the copy") || st.ErrorSince == nil || st.LastSyncedAt != nil {
		t.Fatalf("status %+v", st)
	}
	if err := (&state.Report{BucketMirrors: []state.BucketMirrorStatus{st}}).Validate(); err != nil && strings.Contains(err.Error(), "bucketMirrors") {
		t.Fatalf("the status doesn't validate: %v", err)
	}

	// The primary isn't in the desired state any more.
	ns := *r.ns
	ns.Workloads = nil
	r2 := newRig(t, addr)
	r2.m.Sync(context.Background(), &ns)
	st = r2.waitFor(t, "the missing bucket", func(s state.BucketMirrorStatus) bool { return s.State == state.BucketMirrorFailing })
	if !strings.Contains(st.Error, "desired state") {
		t.Fatalf("status %+v", st)
	}
}

func TestManagerRefusesNonMeshTargets(t *testing.T) {
	r := newRig(t, "192.168.1.5:31004")
	r.m.o.AllowTarget = policy.MeshUpstream // the real policy floor
	r.m.Sync(context.Background(), r.ns)
	st := r.waitFor(t, "the refusal", func(s state.BucketMirrorStatus) bool { return s.State == state.BucketMirrorFailing })
	if !strings.Contains(st.Error, "refused") {
		t.Fatalf("status %+v", st)
	}
}
