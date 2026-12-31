package reconcile

import (
	"context"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type nopEdge struct{}

func (nopEdge) PutWakeState(context.Context, caddy.WakeTable) error { return nil }
func (nopEdge) WakeActivity(context.Context) (caddy.WakeActivity, error) {
	return caddy.WakeActivity{}, nil
}

func hibernationState(t *testing.T, h *harness, version int64, w state.WorkloadSpec) *state.NodeState {
	t.Helper()
	ns := h.nodeState(t, version, w)
	ns.Hibernation = &state.HibernationSpec{Groups: []state.HibernationGroup{{
		Key: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Environment: w.Environment, IdleAfter: "30m",
		Members: []state.HibernationMember{{Service: w.Service, Stage: 1}},
	}}}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	return ns
}

// docs/24 §4.6: a sleeping member is stopped by launchroom, reported as
// hibernating and never started by a pass; a recreate while it sleeps
// creates the container stopped and wakes the group.
func TestReconcileHibernation(t *testing.T) {
	ctx := t.Context()
	h := newHarness(t)
	ctrl := hibernate.New(hibernate.Options{
		Edge: nopEdge{}, Tick: time.Hour, Now: func() time.Time { return h.now },
		Probe: func(context.Context, health.Target) error { return nil },
	})
	h.r.o.Hibernation = ctrl
	ctrl.SetRuntime(h.r)
	w := h.workload(t, wlA, map[string]secret.Secret{"GREETING": "hi"})
	ns := hibernationState(t, h, 1, w)
	name := "lr-" + strings.ToLower(string(wlA))

	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	eventually(t, func() bool { return phaseOf(h.r, wlA).Phase == state.PhaseHealthy })
	if err := h.r.Reconcile(ctx, ns); err != nil { // the facts the controller holds
		t.Fatal(err)
	}
	h.d.Calls()

	if err := ctrl.Task(&state.HibernationTaskSpec{Group: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	eventually(t, func() bool { st := ctrl.Status(); return len(st) == 1 && st[0].State == state.HibernationAsleep })
	if calls := h.d.Calls(); !slices.ContainsFunc(calls, func(c string) bool { return strings.HasPrefix(c, "stop "+name) }) {
		t.Fatalf("calls %q", calls)
	}
	// A pass never starts it again, and it is reported as hibernating.
	if err := h.r.Reconcile(ctx, ns); err != nil {
		t.Fatal(err)
	}
	if calls := h.d.Calls(); slices.ContainsFunc(calls, func(c string) bool { return strings.HasPrefix(c, "start ") }) {
		t.Fatalf("a pass started a sleeping member: %q", calls)
	}
	if st := phaseOf(h.r, wlA); st.Phase != state.PhaseHibernating || st.ExitCode != nil {
		t.Fatalf("status %+v", st)
	}
	var stopped bool
	for _, ev := range h.r.PendingEvents() {
		if ev.Workload == wlA && ev.Kind == state.EventStopped && ev.Reason == state.ReasonHibernated {
			stopped = true
		}
	}
	if !stopped {
		t.Fatalf("no stopped {hibernated} event: %+v", h.r.PendingEvents())
	}

	// A changed env while asleep: recreated stopped, then the group wakes.
	w2 := w
	w2.Env = h.seal(t, wlA, map[string]secret.Secret{"GREETING": "hello"})
	if err := h.r.Reconcile(ctx, hibernationState(t, h, 2, w2)); err != nil {
		t.Fatal(err)
	}
	eventually(t, func() bool {
		st := ctrl.Status()
		return len(st) == 1 && st[0].State == state.HibernationAwake && st[0].LastWake != nil && st[0].LastWake.Trigger == state.TriggerChange
	})
	calls := h.d.Calls()
	ic, is := slices.Index(calls, "create "+name), slices.Index(calls, "start "+name)
	if ic < 0 || is < ic {
		t.Fatalf("calls %q", calls)
	}
	if err := h.r.Reconcile(ctx, hibernationState(t, h, 2, w2)); err != nil {
		t.Fatal(err)
	}
	eventually(t, func() bool { return phaseOf(h.r, wlA).Phase == state.PhaseHealthy }) // the new check answers
}
