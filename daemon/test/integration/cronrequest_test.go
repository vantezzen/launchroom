//go:build integration

package integration

import (
	"context"
	"crypto/rand"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TestCronRequestReachesTheApp: a "Request a path" cron (D139) requests its
// path on the app's private address with its sealed headers, on Run now and
// at a due minute; whoami answers with the request it received, so the
// outcome's snippet shows the method, path, Host and Authorization header.
func TestCronRequestReachesTheApp(t *testing.T) {
	var e *env
	e = setupEdgeRec(t, caddy.Options{}, nil, nil, nil, func(o *reconcile.Options) {
		o.OpenHeaders = func(s *state.CronRequestSpec) (map[string]secret.Secret, error) {
			return sealed.OpenCronRequestHeaders(*s.Headers, e.key, e.serverID, s.ID)
		}
	})
	ns, app := e.nodeState(t, 1, true, false)
	cronID := state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9ND")
	headers, err := sealed.SealJSON(state.CronRequestHeaders{ServerID: e.serverID, WorkloadID: cronID,
		Headers: map[string]secret.Secret{"Authorization": "Bearer itest-secret"}}, e.key.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	ns.CronRequests = []state.CronRequestSpec{{
		ID: cronID, Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9NE", Environment: ns.Workloads[0].Environment, Deployment: "dpl_01J9Z8X7W6V5T4S3R2Q1P0N9NF",
		Target: ns.Workloads[0].Service, Method: state.CronRequestPost, Path: "/api/cron/run?batch=5", Host: "shop.example.com",
		Headers: &headers, Schedule: state.ScheduleSpec{Cron: "* * * * *", TimeZone: "UTC", TimeoutSeconds: 60},
	}}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	converge(t, e, ns, func() bool { return status(e.rec, app).Phase == state.PhaseHealthy })
	if st := status(e.rec, cronID); st.Phase != state.PhaseHealthy || st.Message != "scheduled: waiting for the first run" {
		t.Fatalf("cron status %+v", st)
	}

	check := func(what string, o state.CronRequestOutcome) {
		t.Helper()
		if o.Status != 200 || o.Error != "" {
			t.Fatalf("%s: outcome %+v", what, o)
		}
		for _, want := range []string{"POST /api/cron/run?batch=5 HTTP/1.1", "Host: shop.example.com", "Authorization: Bearer itest-secret"} {
			if !strings.Contains(o.Body, want) {
				t.Fatalf("%s: the app didn't see %q: %q", what, want, o.Body)
			}
		}
	}

	// Run now (task cron_request).
	ctx, cancel := context.WithTimeout(t.Context(), time.Minute)
	defer cancel()
	res, err := e.rec.RunCronRequestNow(ctx, cronID)
	if err != nil {
		t.Fatal(err)
	}
	check("run now", res.CronRequestOutcome)

	// A due minute: started, then exited 0 with the outcome.
	due := time.Now()
	if !e.rec.RunDue(ctx, due) {
		t.Fatal("the due minute started nothing")
	}
	deadline := time.Now().Add(30 * time.Second)
	for len(events(e, cronID, state.EventExited)) == 0 {
		if time.Now().After(deadline) {
			t.Fatalf("no exited event: %+v", e.rec.PendingEvents())
		}
		time.Sleep(100 * time.Millisecond)
	}
	if len(events(e, cronID, state.EventStarted)) != 1 {
		t.Fatalf("started events: %+v", events(e, cronID, state.EventStarted))
	}
	ev := events(e, cronID, state.EventExited)[0]
	if ev.ExitCode == nil || *ev.ExitCode != 0 || ev.Request == nil {
		t.Fatalf("exited event %+v", ev)
	}
	check("scheduled", *ev.Request)
	if st := status(e.rec, cronID); st.Message != "scheduled: the last request answered 200" {
		t.Fatalf("cron status %+v", st)
	}
	// The same minute is never run twice.
	if e.rec.RunDue(ctx, due) || len(events(e, cronID, state.EventStarted)) != 1 {
		t.Fatal("ran the same minute twice")
	}
}
