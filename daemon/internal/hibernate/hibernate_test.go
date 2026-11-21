package hibernate

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	envID   = state.EnvironmentID("env_01J9Z8X7W6V5T4S3R2Q1P0N9N0")
	envKey  = state.HibernationKey("env_01J9Z8X7W6V5T4S3R2Q1P0N9N0")
	svcDB   = state.ServiceID("svc_01J9Z8X7W6V5T4S3R2Q1P0N9D0")
	svcWeb  = state.ServiceID("svc_01J9Z8X7W6V5T4S3R2Q1P0N9W0")
	wlDB    = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9D1")
	wlWeb   = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9W1")
	routeID = state.RouteID("rt_01J9Z8X7W6V5T4S3R2Q1P0N9R1")
)

// ---- pure decisions ----

func TestDecide(t *testing.T) {
	boot := time.Date(2026, 11, 21, 12, 0, 0, 0, time.UTC)
	awake := view{State: state.HibernationAwake, IdleAfter: 30 * time.Minute, LastActivity: boot.Add(time.Minute)}
	for _, tc := range []struct {
		name string
		v    func(view) view
		now  time.Time
		want action
	}{
		{"idle long enough", nil, boot.Add(31 * time.Minute), doHibernate},
		{"not idle yet", nil, boot.Add(30 * time.Minute), doNothing},
		{"in flight", func(v view) view { v.InFlight = 1; return v }, boot.Add(2 * time.Hour), doNothing},
		{"hold", func(v view) view { v.Hold = state.HoldTask; return v }, boot.Add(2 * time.Hour), doNothing},
		{"busy", func(v view) view { v.Busy = true; return v }, boot.Add(2 * time.Hour), doNothing},
		{"woke later", func(v view) view { v.AwakeSince = boot.Add(time.Hour); return v }, boot.Add(80 * time.Minute), doNothing},
		{"boot grace", func(v view) view { v.LastActivity = boot.Add(-5 * time.Hour); return v }, boot.Add(29 * time.Minute), doNothing},
		{"asleep edge down briefly", func(view) view {
			return view{State: state.HibernationAsleep, Hold: state.HoldEdge, EdgeDown: 30 * time.Second}
		}, boot, doNothing},
		{"asleep edge down", func(view) view {
			return view{State: state.HibernationAsleep, Hold: state.HoldEdge, EdgeDown: EdgeGrace}
		}, boot, doWakeEdge},
		{"asleep stray", func(view) view { return view{State: state.HibernationAsleep, StrayRunning: true} }, boot, doRestop},
		{"asleep", func(view) view { return view{State: state.HibernationAsleep} }, boot, doNothing},
	} {
		v := awake
		if tc.v != nil {
			v = tc.v(v)
		}
		if got := decide(v, tc.now, boot); got != tc.want {
			t.Errorf("%s: %v, want %v", tc.name, got, tc.want)
		}
	}
	if at := hibernatesAt(awake, boot); at == nil || !at.Equal(boot.Add(31*time.Minute)) {
		t.Errorf("hibernatesAt %v", at)
	}
	held := awake
	held.Hold = state.HoldChanging
	if hibernatesAt(held, boot) != nil {
		t.Error("hibernatesAt with a hold")
	}
}

func TestAdmission(t *testing.T) {
	// Reserve: max(256 MB, 5 % of MemTotal).
	if !admission(100, 400, 1000) || admission(100, 350, 1000) {
		t.Error("256 MB reserve")
	}
	if !admission(100, 1100, 20000) || admission(100, 1099, 20000) {
		t.Error("5 % reserve")
	}
	for _, tr := range []state.HibernationTrigger{state.TriggerChange, state.TriggerPolicy, state.TriggerEdge} {
		if !bypassesAdmission(tr, false) {
			t.Errorf("%s checked", tr)
		}
	}
	if bypassesAdmission(state.TriggerRequest, false) || !bypassesAdmission(state.TriggerManual, true) || bypassesAdmission(state.TriggerManual, false) {
		t.Error("request / forced manual")
	}
	if memberNeed(180, 512) != 180 || memberNeed(0, 128) != 128 || memberNeed(0, 0) != 256 || memberNeed(0, 1024) != 256 {
		t.Error("member need")
	}
}

// ---- persistence ----

func TestPersistence(t *testing.T) {
	dir := t.TempDir()
	p := filepath.Join(dir, "hibernation.json")
	at := time.Date(2026, 11, 21, 12, 0, 0, 0, time.UTC)
	recs := []groupRecord{{Key: envKey, State: state.HibernationAsleep, Since: at, UpTo: -1, FreedMB: 180,
		Members: []memberRecord{{Service: svcWeb, LastMemoryMB: 120}}}}
	if err := save(p, recs); err != nil {
		t.Fatal(err)
	}
	if fi, err := os.Stat(p); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("mode %v %v", fi, err)
	}
	got, err := load(p)
	if err != nil || got[envKey].State != state.HibernationAsleep || got[envKey].FreedMB != 180 || got[envKey].Members[0].LastMemoryMB != 120 {
		t.Fatalf("%v %+v", err, got)
	}
	// Missing: every group awake; corrupt or another version: an error, none loaded (fail open).
	if got, err := load(filepath.Join(dir, "none.json")); err != nil || len(got) != 0 {
		t.Fatal("missing file")
	}
	for _, raw := range []string{"{", `{"version":2,"groups":[]}`} {
		_ = os.WriteFile(p, []byte(raw), 0o600)
		if got, err := load(p); err == nil || len(got) != 0 {
			t.Errorf("%s: %v %v", raw, got, err)
		}
	}
	// Invalid entries are dropped.
	_ = os.WriteFile(p, []byte(`{"version":1,"groups":[{"key":"bad","state":"asleep","since":"2026-11-21T12:00:00Z"},{"key":"`+string(envKey)+`","state":"nap","since":"2026-11-21T12:00:00Z"}]}`), 0o600)
	if got, err := load(p); err != nil || len(got) != 0 {
		t.Errorf("invalid entries: %v %v", got, err)
	}
}

// ---- a controller with fakes ----

type fakeRuntime struct {
	mu      sync.Mutex
	running map[state.WorkloadID]bool
	missing map[state.WorkloadID]bool
	log     []string
	stopGap time.Duration
	adopted []state.WorkloadID
}

func (f *fakeRuntime) StopMember(_ context.Context, id state.WorkloadID) error {
	time.Sleep(f.stopGap)
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.running[id] {
		f.log = append(f.log, "stop "+string(id))
	}
	f.running[id] = false
	return nil
}

func (f *fakeRuntime) StartMember(_ context.Context, id state.WorkloadID) (Started, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.missing[id] {
		return Started{}, ErrNoContainer
	}
	if !f.running[id] {
		f.log = append(f.log, "start "+string(id))
	}
	f.running[id] = true
	return Started{ContainerID: strings.Repeat("c", 64), Addr: netip.MustParseAddr("10.231.4.7"), StartedAt: time.Now()}, nil
}

func (f *fakeRuntime) AdoptHealth(id state.WorkloadID, _ health.Target) {
	f.mu.Lock()
	f.adopted = append(f.adopted, id)
	f.mu.Unlock()
}

func (f *fakeRuntime) calls() []string {
	f.mu.Lock()
	defer f.mu.Unlock()
	return slices.Clone(f.log)
}

func (f *fakeRuntime) facts() map[state.WorkloadID]Fact {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := map[state.WorkloadID]Fact{}
	for _, id := range []state.WorkloadID{wlDB, wlWeb} {
		ph := state.PhaseHealthy
		if !f.running[id] {
			ph = state.PhaseHibernating
		}
		out[id] = Fact{Exists: true, Running: f.running[id], Phase: ph}
	}
	return out
}

type fakeEdge struct {
	mu       sync.Mutex
	tables   []caddy.WakeTable
	inFlight int
	last     *time.Time
	failPut  bool
}

func (e *fakeEdge) PutWakeState(_ context.Context, t caddy.WakeTable) error {
	e.mu.Lock()
	defer e.mu.Unlock()
	if e.failPut {
		return errors.New("down")
	}
	e.tables = append(e.tables, t)
	return nil
}

func (e *fakeEdge) WakeActivity(context.Context) (caddy.WakeActivity, error) {
	e.mu.Lock()
	defer e.mu.Unlock()
	gen := uint64(0)
	if n := len(e.tables); n > 0 {
		gen = e.tables[n-1].Gen
	}
	return caddy.WakeActivity{Gen: gen, Routes: map[state.RouteID]caddy.WakeRouteActivity{
		routeID: {InFlight: e.inFlight, LastActivity: e.last},
	}}, nil
}

func (e *fakeEdge) lastState(id state.RouteID) caddy.WakeRouteState {
	e.mu.Lock()
	defer e.mu.Unlock()
	if len(e.tables) == 0 {
		return caddy.WakeRouteState{}
	}
	return e.tables[len(e.tables)-1].Routes[id]
}

func port(p int) *state.Port { v := state.Port(p); return &v }

func groupState() *state.NodeState {
	hc := &state.HealthSpec{Type: state.HealthHTTP, Path: "/up", Interval: "5s", Timeout: "2s", StartPeriod: "0s", FailureThreshold: 3}
	return &state.NodeState{
		Workloads: []state.WorkloadSpec{
			{ID: wlDB, Service: svcDB, Environment: envID, Role: state.RoleServing, Port: port(5432), Health: &state.HealthSpec{Type: state.HealthTCP, Interval: "5s", Timeout: "2s", StartPeriod: "0s", FailureThreshold: 3}},
			{ID: wlWeb, Service: svcWeb, Environment: envID, Role: state.RoleServing, Port: port(3000), Health: hc},
		},
		Routes: []state.RouteSpec{{ID: routeID, Hosts: []state.Hostname{"pr-1.example.com"}, TLS: state.TLSACME, Upstreams: []state.RouteUpstream{{Workload: wlWeb, Port: 3000}}}},
		Hibernation: &state.HibernationSpec{Groups: []state.HibernationGroup{{
			Key: envKey, Environment: envID, IdleAfter: "30m", WakeScreen: true,
			Members: []state.HibernationMember{{Service: svcDB, Stage: 0}, {Service: svcWeb, Stage: 1}},
		}}},
	}
}

type harness struct {
	c    *Controller
	rt   *fakeRuntime
	edge *fakeEdge
	ns   *state.NodeState
	mem  struct {
		sync.Mutex
		avail int64
	}
}

func newHarness(t *testing.T, file string) *harness {
	t.Helper()
	h := &harness{rt: &fakeRuntime{running: map[state.WorkloadID]bool{wlDB: true, wlWeb: true}, missing: map[state.WorkloadID]bool{}}, edge: &fakeEdge{}, ns: groupState()}
	h.mem.avail = 8000
	h.c = New(Options{
		Edge: h.edge, File: file, Tick: time.Hour,
		Memory: func(id state.WorkloadID) (int, bool) {
			if id == wlWeb {
				return 180, true
			}
			return 20, true
		},
		MemInfo: func() (int64, int64, bool) {
			h.mem.Lock()
			defer h.mem.Unlock()
			return h.mem.avail, 8000, true
		},
		Probe: func(context.Context, health.Target) error { return nil },
	})
	h.c.SetRuntime(h.rt)
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	go h.c.Run(ctx)
	h.pass()
	return h
}

// pass is one reconcile pass as the controller sees it.
func (h *harness) pass() {
	h.c.SetNodeState(h.ns)
	h.c.Observed(h.rt.facts(), func(id state.WorkloadID) (ingress.Endpoint, bool) {
		h.rt.mu.Lock()
		defer h.rt.mu.Unlock()
		return ingress.Endpoint{Addr: netip.MustParseAddr("10.231.4.9"), Serving: true, Ready: h.rt.running[id], Running: h.rt.running[id]}, true
	})
}

func (h *harness) status(t *testing.T) state.HibernationGroupStatus {
	t.Helper()
	st := h.c.Status()
	if len(st) != 1 {
		t.Fatalf("status %+v", st)
	}
	return st[0]
}

func waitFor(t *testing.T, what string, cond func() bool) {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for !cond() {
		if time.Now().After(deadline) {
			t.Fatalf("timed out waiting for %s", what)
		}
		time.Sleep(10 * time.Millisecond)
	}
}

func (h *harness) stateIs(t *testing.T, want state.HibernationState) {
	t.Helper()
	waitFor(t, string(want), func() bool { st := h.c.Status(); return len(st) == 1 && st[0].State == want && !h.busy() })
}

func (h *harness) busy() bool {
	h.c.mu.Lock()
	defer h.c.mu.Unlock()
	g := h.c.groups[envKey]
	return g != nil && g.busy
}

func eventKinds(evs []state.HibernationEvent) []state.HibernationEventKind {
	var out []state.HibernationEventKind
	for _, e := range evs {
		out = append(out, e.Kind)
	}
	return out
}

// Hibernate now, then a request wakes the group stage by stage.
func TestHibernateAndWake(t *testing.T) {
	file := filepath.Join(t.TempDir(), "hibernation.json")
	h := newHarness(t, file)
	if st := h.status(t); st.State != state.HibernationAwake || st.Hold != "" || st.HibernatesAt == nil {
		t.Fatalf("awake: %+v", st)
	}
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	if got := h.rt.calls(); !slices.Equal(got, []string{"stop " + string(wlWeb), "stop " + string(wlDB)}) {
		t.Fatalf("stop order %v", got)
	}
	st := h.status(t)
	if st.FreedMB != 200 || st.HibernatesAt != nil {
		t.Errorf("asleep: %+v", st)
	}
	if !h.c.SuppressedSet()[wlWeb] || !h.c.SuppressedSet()[wlDB] {
		t.Error("members not suppressed while asleep")
	}
	if s := h.edge.lastState(routeID); s.State != caddy.WakeAsleep {
		t.Errorf("edge table %+v", s)
	}
	h.pass()

	// A request: the endpoint long-polls until the route is awake.
	ans, ok := h.c.wakeRoute(t.Context(), routeID, true)
	if !ok || ans.State != caddy.WakeAwake || !slices.Equal(ans.Dials, []string{"10.231.4.7:3000"}) || ans.Gen == 0 {
		t.Fatalf("wake answer %+v", ans)
	}
	h.stateIs(t, state.HibernationAwake)
	calls := h.rt.calls()
	if !slices.Equal(calls[2:], []string{"start " + string(wlDB), "start " + string(wlWeb)}) {
		t.Fatalf("start order %v", calls)
	}
	st = h.status(t)
	if st.LastWake == nil || st.LastWake.Trigger != state.TriggerRequest || st.LastWake.Outcome != state.WakeReady || st.FreedMB != 0 {
		t.Errorf("woke: %+v", st)
	}
	evs := h.c.PendingEvents()
	if !slices.Equal(eventKinds(evs), []state.HibernationEventKind{state.EventHibernated, state.EventWoke}) || evs[0].FreedMB != 200 || evs[1].Trigger != state.TriggerRequest {
		t.Fatalf("events %+v", evs)
	}
	if evs[0].Seq >= evs[1].Seq {
		t.Error("seq not increasing")
	}
	h.c.AckEvents(evs[:1])
	if got := h.c.PendingEvents(); len(got) != 1 || got[0].Kind != state.EventWoke {
		t.Errorf("after ack %v", got)
	}
	if len(h.rt.adopted) != 2 {
		t.Errorf("adopted %v", h.rt.adopted)
	}
	// The state was persisted on every transition.
	recs, err := load(file)
	if err != nil || recs[envKey].State != state.HibernationAwake {
		t.Fatalf("persisted %+v %v", recs, err)
	}
}

// A request between the idle decision and the stop keeps the group awake.
func TestHibernateRace(t *testing.T) {
	h := newHarness(t, "")
	now := time.Now().Add(time.Second)
	h.edge.mu.Lock()
	h.edge.last = &now
	h.edge.mu.Unlock()
	h.c.mu.Lock()
	g := h.c.groups[envKey]
	g.busy = true
	h.c.mu.Unlock()
	h.c.runHibernate(g, state.TriggerIdle, false)
	if st := h.status(t); st.State != state.HibernationAwake || len(h.rt.calls()) != 0 {
		t.Fatalf("hibernated despite a request: %+v %v", st, h.rt.calls())
	}
	waitFor(t, "the table awake again", func() bool { return h.edge.lastState(routeID).State == caddy.WakeAwake })
	// In-flight requests block it too.
	h.edge.mu.Lock()
	h.edge.last, h.edge.inFlight = nil, 1
	h.edge.mu.Unlock()
	h.c.mu.Lock()
	g.busy = true
	g.lastActivity = time.Time{}
	h.c.mu.Unlock()
	h.c.runHibernate(g, state.TriggerIdle, false)
	if st := h.status(t); st.State != state.HibernationAwake {
		t.Fatalf("hibernated with a request in flight: %+v", st)
	}
}

// Wake triggers during a stop join it: the stops not begun are cancelled
// and the wake follows.
func TestWakeDuringStop(t *testing.T) {
	h := newHarness(t, "")
	h.rt.stopGap = 200 * time.Millisecond
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "stopping", func() bool { return h.status(t).State == state.HibernationStopping })
	ans, _ := h.c.wakeRoute(t.Context(), routeID, false)
	if ans.State != "waking" {
		t.Fatalf("answer %+v", ans)
	}
	h.stateIs(t, state.HibernationAwake)
	if slices.Contains(h.rt.calls(), "stop "+string(wlDB)) {
		t.Errorf("the database was stopped after the wake request: %v", h.rt.calls())
	}
}

func TestWakeRefusedAndForced(t *testing.T) {
	h := newHarness(t, "")
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	h.pass()
	h.mem.Lock()
	h.mem.avail = 300 // 300 − 200 < 400 (5 % of 8000)
	h.mem.Unlock()
	for range 2 {
		ans, _ := h.c.wakeRoute(t.Context(), routeID, true)
		if ans.State != "refused" || ans.RetryAfter != 30 {
			t.Fatalf("answer %+v", ans)
		}
	}
	st := h.status(t)
	if st.State != state.HibernationAsleep || st.LastWake.Outcome != state.WakeRefused {
		t.Fatalf("refused: %+v", st)
	}
	evs := h.c.PendingEvents()
	if got := eventKinds(evs); !slices.Equal(got, []state.HibernationEventKind{state.EventHibernated, state.EventWakeRefused}) || evs[1].NeedMB != 200 || evs[1].AvailableMB != 300 {
		t.Fatalf("one refusal event per episode: %+v", evs)
	}
	// Wake anyway.
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionWake, Force: true}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAwake)
}

func TestTaskErrors(t *testing.T) {
	h := newHarness(t, "")
	err := h.c.Task(&state.HibernationTaskSpec{Group: "sin_01J9Z8X7W6V5T4S3R2Q1P0N9N0", Action: state.ActionWake})
	var te *TaskError
	if !errors.As(err, &te) || te.Failure().Class != state.FailureConfig {
		t.Fatalf("unknown group: %v", err)
	}
	// No route: nothing could wake it again.
	h.ns.Routes = nil
	h.pass()
	if st := h.status(t); st.Hold != state.HoldNoRoute {
		t.Fatalf("hold %+v", st)
	}
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); !errors.As(err, &te) {
		t.Fatalf("hibernate with no route: %v", err)
	}
}

// A task holds the group and wakes the stages it needs.
func TestEnsureAwake(t *testing.T) {
	h := newHarness(t, "")
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	h.pass()
	// A one-off command of web: only the database wakes (partial).
	release, err := h.c.EnsureServiceAwake(t.Context(), envID, svcWeb, state.TriggerTask)
	if err != nil {
		t.Fatal(err)
	}
	h.pass()
	st := h.status(t)
	if st.State != state.HibernationAwake || !st.Partial || st.Hold != state.HoldTask {
		t.Fatalf("partial: %+v", st)
	}
	if h.c.SuppressedSet()[wlDB] || !h.c.SuppressedSet()[wlWeb] {
		t.Error("suppression after a partial wake")
	}
	if s := h.edge.lastState(routeID); s.State != caddy.WakeAsleep {
		t.Errorf("web's route is awake in a partial wake: %+v", s)
	}
	release()
	h.pass()
	if st := h.status(t); st.Hold != "" {
		t.Errorf("hold after release: %+v", st)
	}
	// A console session in web wakes everything.
	release, err = h.c.EnsureAwake(t.Context(), wlWeb, state.TriggerTask, false)
	if err != nil {
		t.Fatal(err)
	}
	release()
	if st := h.status(t); st.Partial || st.State != state.HibernationAwake {
		t.Fatalf("full: %+v", st)
	}
	// Workloads of no group return at once.
	if _, err := h.c.EnsureAwake(t.Context(), "wl_01J9Z8X7W6V5T4S3R2Q1P0N9XX", state.TriggerTask, false); err != nil {
		t.Fatal(err)
	}
}

// A created member of an asleep group (a deployment) wakes it.
func TestCreatedWakes(t *testing.T) {
	h := newHarness(t, "")
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	h.c.Created(wlWeb)
	h.stateIs(t, state.HibernationAwake)
	if st := h.status(t); st.LastWake.Trigger != state.TriggerChange {
		t.Errorf("trigger %+v", st.LastWake)
	}
}

// A restarted launchroomd keeps an asleep group asleep and resumes a wake.
func TestRestartRecovery(t *testing.T) {
	file := filepath.Join(t.TempDir(), "hibernation.json")
	h := newHarness(t, file)
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)

	h2 := &harness{rt: h.rt, edge: &fakeEdge{}, ns: groupState()}
	h2.c = New(Options{Edge: h2.edge, File: file, Tick: time.Hour, Probe: func(context.Context, health.Target) error { return nil }})
	h2.c.SetRuntime(h2.rt)
	h2.c.SetNodeState(h2.ns)
	if !h2.c.SuppressedSet()[wlWeb] {
		t.Fatal("an asleep member isn't suppressed after a restart (before the first pass's facts)")
	}
	h2.pass()
	if st := h2.status(t); st.State != state.HibernationAsleep || st.FreedMB != 200 {
		t.Fatalf("after restart: %+v", st)
	}

	// A wake persisted as waking starts again.
	recs, _ := load(file)
	r := recs[envKey]
	r.State, r.Trigger = state.HibernationWaking, state.TriggerRequest
	if err := save(file, []groupRecord{r}); err != nil {
		t.Fatal(err)
	}
	h3 := &harness{rt: h.rt, edge: &fakeEdge{}, ns: groupState()}
	h3.c = New(Options{Edge: h3.edge, File: file, Tick: time.Hour, Probe: func(context.Context, health.Target) error { return nil }})
	h3.c.SetRuntime(h3.rt)
	h3.pass()
	h3.stateIs(t, state.HibernationAwake)

	// Off: no groups at all.
	h4 := &harness{rt: h.rt, edge: &fakeEdge{}, ns: groupState()}
	h4.c = New(Options{Edge: h4.edge, File: file, Off: true})
	h4.c.SetRuntime(h4.rt)
	h4.pass()
	if len(h4.c.Status()) != 0 || len(h4.c.Routes()) != 0 {
		t.Fatal("groups while off")
	}
}

// A group that leaves the NodeState wakes (trigger policy).
func TestGroupLeavesWakes(t *testing.T) {
	h := newHarness(t, "")
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	h.ns.Hibernation = nil
	h.pass()
	waitFor(t, "policy wake", func() bool {
		evs := h.c.PendingEvents()
		return len(evs) > 0 && evs[len(evs)-1].Kind == state.EventWoke && evs[len(evs)-1].Trigger == state.TriggerPolicy
	})
	if len(h.c.Status()) != 0 {
		t.Fatal("a removed group is still reported")
	}
}

// ---- the wake endpoint ----

func TestWakeEndpoint(t *testing.T) {
	h := newHarness(t, "")
	tokFile := filepath.Join(t.TempDir(), "wake-token")
	if err := h.c.LoadToken(tokFile); err != nil {
		t.Fatal(err)
	}
	tok := string(h.c.Token())
	if fi, err := os.Stat(tokFile); err != nil || fi.Mode().Perm() != 0o600 || len(tok) != 44 {
		t.Fatalf("token file: %v", err)
	}
	// The same token after a restart.
	c2 := New(Options{})
	if err := c2.LoadToken(tokFile); err != nil || string(c2.Token()) != tok {
		t.Fatal("token not kept")
	}
	srv := httptest.NewServer(h.c.Handler())
	defer srv.Close()
	call := func(path, token string) (int, wakeAnswer) {
		req, _ := http.NewRequestWithContext(t.Context(), http.MethodPost, srv.URL+path, http.NoBody)
		if token != "" {
			req.Header.Set("Authorization", "Bearer "+token)
		}
		resp, err := srv.Client().Do(req)
		if err != nil {
			t.Fatal(err)
		}
		defer func() { _ = resp.Body.Close() }()
		var a wakeAnswer
		_ = json.NewDecoder(resp.Body).Decode(&a)
		if resp.Header.Get("Cache-Control") != "no-store" {
			t.Errorf("cache-control %q", resp.Header.Get("Cache-Control"))
		}
		return resp.StatusCode, a
	}
	if code, _ := call("/wake/v1/routes/"+string(routeID)+"?wait=0", ""); code != 401 {
		t.Errorf("no token: %d", code)
	}
	if code, _ := call("/wake/v1/routes/"+string(routeID)+"?wait=0", tok+"x"); code != 401 {
		t.Errorf("wrong token: %d", code)
	}
	if code, _ := call("/wake/v1/routes/rt_bad", tok); code != 404 {
		t.Errorf("grammar: %d", code)
	}
	if code, _ := call("/wake/v1/routes/rt_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ", tok); code != 404 {
		t.Errorf("unknown route: %d", code)
	}
	code, a := call("/wake/v1/routes/"+string(routeID)+"?wait=1", tok)
	if code != 200 || a.State != caddy.WakeAwake || len(a.Dials) != 1 {
		t.Errorf("awake: %d %+v", code, a)
	}
	// Rate limit: 50/s, burst 100.
	var l limiter
	now := time.Now()
	n := 0
	for range 150 {
		if l.allow(now) {
			n++
		}
	}
	if n != 100 || !l.allow(now.Add(20*time.Millisecond)) {
		t.Errorf("limiter allowed %d", n)
	}
}

// The long poll gives up after LongPoll with "waking" (here: the context).
func TestWakeLongPollTimeout(t *testing.T) {
	h := newHarness(t, "")
	if err := h.c.Task(&state.HibernationTaskSpec{Group: envKey, Action: state.ActionHibernate}); err != nil {
		t.Fatal(err)
	}
	h.stateIs(t, state.HibernationAsleep)
	h.rt.mu.Lock()
	h.rt.missing[wlWeb] = true // never comes up
	h.rt.mu.Unlock()
	ctx, cancel := context.WithTimeout(t.Context(), 300*time.Millisecond)
	defer cancel()
	ans, ok := h.c.wakeRoute(ctx, routeID, true)
	if !ok || ans.State != "waking" {
		t.Fatalf("answer %+v", ans)
	}
}

// A group that appears long after launchroomd started (hibernation turned
// on, a new preview) starts its idle clock then, not at launchroomd's start:
// turning hibernation on never stops an idle app at once.
func TestNewGroupIdleClockStartsWhenItAppears(t *testing.T) {
	var mu sync.Mutex
	now := time.Date(2026, 11, 21, 12, 0, 0, 0, time.UTC)
	clock := func() time.Time { mu.Lock(); defer mu.Unlock(); return now }
	c := New(Options{Edge: &fakeEdge{}, File: filepath.Join(t.TempDir(), "hibernation.json"), Tick: time.Hour, Now: clock,
		Probe: func(context.Context, health.Target) error { return nil }})
	c.SetRuntime(&fakeRuntime{running: map[state.WorkloadID]bool{wlDB: true, wlWeb: true}, missing: map[state.WorkloadID]bool{}})

	mu.Lock()
	now = now.Add(2 * time.Hour)
	mu.Unlock()
	c.SetNodeState(groupState())

	st := c.Status()
	if len(st) != 1 || st[0].HibernatesAt == nil {
		t.Fatalf("status %+v", st)
	}
	if want := time.Date(2026, 11, 21, 14, 30, 0, 0, time.UTC); !st[0].HibernatesAt.Equal(want) {
		t.Errorf("hibernatesAt %v, want %v (30 min after the group appeared)", st[0].HibernatesAt, want)
	}
}
