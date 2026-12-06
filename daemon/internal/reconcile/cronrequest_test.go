package reconcile

import (
	"context"
	"crypto/rand"
	"errors"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/cronrequest"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	wlCron  = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9ND")
	svcCron = state.ServiceID("svc_01J9Z8X7W6V5T4S3R2Q1P0N9NE")
)

func cronReq(id state.WorkloadID, cron string) state.CronRequestSpec {
	return state.CronRequestSpec{
		ID: id, Service: svcCron, Environment: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Deployment: "dpl_01J9Z8X7W6V5T4S3R2Q1P0N9NF",
		Target: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9N2", Method: state.CronRequestGet, Path: "/api/cron",
		Schedule: state.ScheduleSpec{Cron: state.CronExpr(cron), TimeZone: "UTC"},
	}
}

func TestDueCronRequestsOncePerMinuteAndSkipWhileRunning(t *testing.T) {
	specs := []state.CronRequestSpec{cronReq(wlCron, "*/5 * * * *"), cronReq(wlA, "0 3 * * *")}
	at := time.Date(2026, 12, 6, 12, 5, 1, 0, time.UTC)
	last := map[state.WorkloadID]string{}
	runs, skipped := dueCronRequests(specs, last, nil, at)
	if len(runs) != 1 || runs[0].spec.ID != wlCron || runs[0].key != "2026-12-06T12:05" || len(skipped) != 0 {
		t.Fatalf("runs %+v skipped %v", runs, skipped)
	}
	last[wlCron] = runs[0].key
	if runs, _ := dueCronRequests(specs, last, nil, at.Add(20*time.Second)); len(runs) != 0 {
		t.Fatalf("ran twice in one minute: %+v", runs)
	}
	runs, skipped = dueCronRequests(specs, last, map[state.WorkloadID]bool{wlCron: true}, at.Add(5*time.Minute))
	if len(runs) != 0 || len(skipped) != 1 {
		t.Fatalf("overlap: runs %+v skipped %v", runs, skipped)
	}
	if runs, _ := dueCronRequests(specs, last, nil, at.Add(time.Minute)); len(runs) != 0 {
		t.Fatalf("not due: %+v", runs)
	}
}

// recorder is a Requester that records requests and answers from a channel.
type recorder struct {
	mu   sync.Mutex
	reqs []cronrequest.Request
	gate chan struct{}
	res  cronrequest.Result
}

func (r *recorder) do(ctx context.Context, req cronrequest.Request) cronrequest.Result {
	r.mu.Lock()
	r.reqs = append(r.reqs, req)
	gate := r.gate
	r.mu.Unlock()
	if gate != nil {
		select {
		case <-gate:
		case <-ctx.Done():
		}
	}
	return r.res
}

func (r *recorder) count() int {
	r.mu.Lock()
	defer r.mu.Unlock()
	return len(r.reqs)
}

func TestCronRequestsTargetTheAppAndReport(t *testing.T) {
	ctx := t.Context()
	h := newHarness(t)
	rec := &recorder{res: cronrequest.Result{CronRequestOutcome: state.CronRequestOutcome{Status: 200, DurationMs: 12, Body: "ok"}}}
	h.r.o.Request = rec.do
	h.r.o.OpenHeaders = func(s *state.CronRequestSpec) (map[string]secret.Secret, error) {
		return sealed.OpenCronRequestHeaders(*s.Headers, h.key, srvID, s.ID)
	}
	headers, err := sealed.SealJSON(state.CronRequestHeaders{ServerID: srvID, WorkloadID: wlCron, Headers: map[string]secret.Secret{"Authorization": "Bearer s3cret"}}, h.key.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	cr := cronReq(wlCron, "* * * * *")
	cr.Headers = &headers
	ns := h.nodeState(t, 1, h.workload(t, wlA, nil))
	ns.CronRequests = []state.CronRequestSpec{cr}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}

	// Before the app runs: the run fails with a reason, no request is sent.
	h.r.mu.Lock()
	h.r.ns = ns
	h.r.mu.Unlock()
	res, err := h.r.RunCronRequestNow(ctx, wlCron)
	if err != nil || res.Error != "the app has no running copy on this server" || rec.count() != 0 {
		t.Fatalf("no target: %+v %v", res, err)
	}

	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	eventually(t, func() bool {
		_ = h.r.Reconcile(ctx, ns)
		return phaseOf(h.r, wlA).Phase == state.PhaseHealthy
	})
	if st := phaseOf(h.r, wlCron); st.Phase != state.PhaseHealthy || st.ContainerID != "" {
		t.Fatalf("cron status %+v", st)
	}

	res, err = h.r.RunCronRequestNow(ctx, wlCron)
	if err != nil || res.Status != 200 || res.Body != "ok" || res.StartedAt.IsZero() {
		t.Fatalf("run now: %+v %v", res, err)
	}
	got := rec.reqs[0]
	h.r.mu.Lock()
	ip := h.r.observed[wlA].ip
	h.r.mu.Unlock()
	if got.Addr.Addr() != ip || got.Addr.Port() != 3000 || got.Path != "/api/cron" || got.Headers["Authorization"].Reveal() != "Bearer s3cret" || got.Timeout != time.Hour {
		t.Fatalf("request %+v", got)
	}
	if st := phaseOf(h.r, wlCron); st.Message != "scheduled: the last request answered 200" {
		t.Fatalf("status %+v", st)
	}
	if _, err := h.r.RunCronRequestNow(ctx, "wl_01J9Z8X7W6V5T4S3R2Q1P0N9NZ"); !errors.Is(err, ErrCronUnknown) {
		t.Fatalf("unknown: %v", err)
	}

	// A scheduled run: started, then exited with the outcome; a run still
	// going makes Run now and the next minute skip.
	before := len(h.r.PendingEvents())
	rec.mu.Lock()
	rec.gate = make(chan struct{})
	rec.res = cronrequest.Result{CronRequestOutcome: state.CronRequestOutcome{Status: 500, DurationMs: 3, Body: "boom"}}
	rec.mu.Unlock()
	if !h.r.RunDue(ctx, t0.Add(time.Minute+time.Second)) {
		t.Fatal("RunDue started nothing")
	}
	eventually(t, func() bool { return rec.count() == 2 })
	if _, err := h.r.RunCronRequestNow(ctx, wlCron); !errors.Is(err, ErrCronRunning) {
		t.Fatalf("overlap: %v", err)
	}
	if h.r.runDueRequests(ctx, t0.Add(2*time.Minute+time.Second)) {
		t.Fatal("a due minute started a second run while one is going")
	}
	close(rec.gate)
	eventually(t, func() bool { return phaseOf(h.r, wlCron).Message == "scheduled: the last request failed: HTTP 500" })
	evs := h.r.PendingEvents()[before:]
	var kinds []state.WorkloadEventKind
	var end *state.WorkloadEvent
	for i := range evs {
		if evs[i].Workload == wlCron {
			kinds = append(kinds, evs[i].Kind)
			end = &evs[i]
		}
	}
	if len(kinds) != 2 || kinds[0] != state.EventStarted || end.Kind != state.EventExited || *end.ExitCode != 1 ||
		end.Request == nil || end.Request.Status != 500 || end.Request.Body != "boom" || end.Deployment != cr.Deployment {
		t.Fatalf("events %+v", evs)
	}

	// Removed from the NodeState: reported as removed.
	ns2 := h.nodeState(t, 2, h.workload(t, wlA, nil))
	h.r.mu.Lock()
	h.r.ns = ns2
	h.r.mu.Unlock()
	if st := phaseOf(h.r, wlCron); st.Phase != state.PhaseRemoved {
		t.Fatalf("removed: %+v", st)
	}
}

func TestCronRequestWithUnopenableHeadersIsNeverSent(t *testing.T) {
	h := newHarness(t)
	rec := &recorder{}
	h.r.o.Request = rec.do
	h.r.o.OpenHeaders = func(*state.CronRequestSpec) (map[string]secret.Secret, error) { return nil, errors.New("sealed: nope") }
	cr := cronReq(wlCron, "* * * * *")
	cr.Headers = &state.Sealed{Sealed: "AAAA"}
	h.r.mu.Lock()
	h.r.ns = &state.NodeState{CronRequests: []state.CronRequestSpec{cr}}
	h.r.mu.Unlock()
	if _, err := h.r.RunCronRequestNow(t.Context(), wlCron); err == nil {
		t.Fatal("ran without its headers")
	}
	h.r.RunDue(t.Context(), t0.Add(time.Second))
	if rec.count() != 0 {
		t.Fatal("sent without its headers")
	}
	if st := phaseOf(h.r, wlCron); st.Phase != state.PhaseFailed {
		t.Fatalf("status %+v", st)
	}
}
