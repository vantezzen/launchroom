package hibernate

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"slices"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Runtime starts and stops member containers (the reconciler: the same
// Docker client, guard and lifecycle bookkeeping as every other start and
// stop, docs/24 §4.2).
type Runtime interface {
	// StopMember stops a member's running container as launchroom (the exit
	// is byLaunchroom, the stopped event has reason hibernated); nothing
	// when it doesn't run.
	StopMember(ctx context.Context, id state.WorkloadID) error
	// StartMember starts a member's existing container (created or
	// exited; a running one is left as it is) and says where it runs.
	// ErrNoContainer: the workload has no container yet.
	StartMember(ctx context.Context, id state.WorkloadID) (Started, error)
	// AdoptHealth hands a member's first passing check to the health
	// monitor, so it counts as ready at once.
	AdoptHealth(id state.WorkloadID, t health.Target)
}

// Started is where a started member runs.
type Started struct {
	ContainerID string
	Addr        netip.Addr
	StartedAt   time.Time
}

// ErrNoContainer means the workload has no container (yet).
var ErrNoContainer = errors.New("hibernation: the workload has no container")

// Edge is the wake module's admin API (caddy.AdminClient).
type Edge interface {
	PutWakeState(ctx context.Context, t caddy.WakeTable) error
	WakeActivity(ctx context.Context) (caddy.WakeActivity, error)
}

// Fact is what the last reconcile pass saw of a workload.
type Fact struct {
	Exists    bool
	Running   bool
	StartedAt time.Time
	Phase     state.WorkloadPhase
}

// Options configures a Controller.
type Options struct {
	// Edge is the module's admin API; nil: no edge on this server.
	Edge Edge
	// EdgeApplied reports whether the applied Caddy config has the wake
	// handler on the group routes (caddy.Manager.WakeApplied).
	EdgeApplied func() bool
	// File is data/daemon/hibernation.json ("" = not persisted).
	File string
	// Memory is a workload's last memory sample (metrics).
	Memory func(state.WorkloadID) (int, bool)
	// MemInfo reads the memory with room for a wake (MemAvailable and part
	// of the free swap) and MemTotal (MB) at a wake decision.
	MemInfo func() (availableMB, totalMB int64, ok bool)
	// Probe runs one health check (default health.Probe).
	Probe func(ctx context.Context, t health.Target) error
	// OnChange is called (non-blocking) after a group changed (report).
	OnChange func()
	// OnWake is called (non-blocking) when a wake needs the reconciler
	// (a member without a container, a finished wake).
	OnWake func()
	// Off is LR_HIBERNATION=off: no groups, every group wakes.
	Off bool
	// Tick is how often groups are checked (default Tick; tests).
	Tick time.Duration
	Log  *slog.Logger
	Now  func() time.Time
}

// member is one workload of a group.
type member struct {
	id        state.WorkloadID
	service   state.ServiceID
	stage     int
	serving   bool
	scheduled bool
	spec      state.WorkloadSpec
}

// route is a route that reaches a group's members.
type route struct {
	spec    state.RouteSpec
	key     state.HibernationKey
	members []state.WorkloadID
	wake    caddy.RouteWake
}

// pendingWake is a wake trigger that arrived during a transition.
type pendingWake struct {
	trigger state.HibernationTrigger
	upTo    int
	force   bool
}

type group struct {
	spec    state.HibernationGroup
	members []member
	routes  []state.RouteID

	st      state.HibernationState
	since   time.Time
	partial bool
	// upTo is the highest stage allowed to run: -1 asleep, MaxStage awake.
	upTo         int
	lastActivity time.Time
	awakeSince   time.Time
	memMB        map[state.ServiceID]int
	freedMB      int
	lastWake     *state.HibernationWake
	hold         state.HibernationHold
	inFlight     int
	stray        bool
	busy         bool
	pending      *pendingWake
	// edgeAsleep: the routes are pushed asleep before the stop (step 2).
	edgeAsleep bool
	// woke are the members this wake found ready, with their address.
	woke map[state.WorkloadID]Started
	// refusedUntil: a refused wake's retryAfter; refusing marks an episode.
	refusedUntil time.Time
	refusing     bool
	settleUntil  time.Time
	// resume: a transition persisted before a restart continues.
	resume      state.HibernationState
	resumeCause state.HibernationTrigger
	wakeTrigger state.HibernationTrigger
}

// Controller owns the hibernation groups (docs/24 §4.2).
type Controller struct {
	o    Options
	rt   Runtime
	boot time.Time
	ctx  context.Context

	mu       sync.Mutex
	groups   map[state.HibernationKey]*group
	records  map[state.HibernationKey]groupRecord
	byWL     map[state.WorkloadID]state.HibernationKey
	routes   map[state.RouteID]*route
	facts    map[state.WorkloadID]Fact
	resolve  ingress.Resolver
	holds    map[state.HibernationKey]int
	changed  chan struct{}
	events   []state.HibernationEvent
	seq      uint64
	gen      uint64
	table    map[state.RouteID]caddy.WakeRouteState
	pushed   uint64
	savedAct time.Time
	pushKick chan struct{}
	// edgeDownSince is when the edge lost the wake handler (zero: it has it).
	edgeDownSince time.Time
	// token is the wake endpoint's bearer token; limiter bounds its calls.
	token   []byte
	limiter limiter
}

// New returns a Controller with the persisted groups loaded (before the
// first reconcile pass, so sleeping containers are never started).
func New(o Options) *Controller {
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Probe == nil {
		o.Probe = health.Probe
	}
	if o.OnChange == nil {
		o.OnChange = func() {}
	}
	if o.OnWake == nil {
		o.OnWake = func() {}
	}
	if o.Tick <= 0 {
		o.Tick = Tick
	}
	if o.EdgeApplied == nil {
		o.EdgeApplied = func() bool { return o.Edge != nil }
	}
	now := o.Now()
	c := &Controller{
		o: o, boot: now, ctx: context.Background(),
		groups: map[state.HibernationKey]*group{}, byWL: map[state.WorkloadID]state.HibernationKey{},
		routes: map[state.RouteID]*route{}, facts: map[state.WorkloadID]Fact{}, holds: map[state.HibernationKey]int{},
		changed: make(chan struct{}), pushKick: make(chan struct{}, 1),
		// Report and table numbers keep increasing across restarts (the
		// dashboard and the module drop older ones).
		seq: uint64(max(now.UnixMicro(), 1)), gen: uint64(max(now.UnixMicro(), 1)), //nolint:gosec // positive
	}
	recs, err := load(o.File)
	if err != nil {
		o.Log.Warn("cannot read the saved hibernation state; every group counts as awake", "err", err)
	}
	if o.Off {
		recs = map[state.HibernationKey]groupRecord{}
	}
	c.records = recs
	return c
}

// SetRuntime sets the reconciler (created after the controller).
func (c *Controller) SetRuntime(rt Runtime) {
	c.mu.Lock()
	c.rt = rt
	c.mu.Unlock()
}

// Off reports whether hibernation is turned off on this server.
func (c *Controller) Off() bool { return c.o.Off }

// Run checks the groups every Tick and keeps the edge table until ctx ends.
func (c *Controller) Run(ctx context.Context) {
	c.mu.Lock()
	c.ctx = ctx
	c.mu.Unlock()
	t := time.NewTicker(c.o.Tick)
	defer t.Stop()
	retry := time.NewTimer(time.Hour)
	defer retry.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			c.tick(ctx)
		case <-c.pushKick:
			if err := c.push(ctx); err != nil {
				retry.Reset(2 * time.Second)
			}
		case <-retry.C:
			_ = c.push(ctx)
		}
	}
}

// ---- membership ----

// SetNodeState takes the groups, members and routes of ns (at the start
// of every reconcile pass).
func (c *Controller) SetNodeState(ns *state.NodeState) {
	var spec []state.HibernationGroup
	if ns != nil && ns.Hibernation != nil && !c.o.Off {
		spec = ns.Hibernation.Groups
	}
	now := c.o.Now()
	c.mu.Lock()
	defer c.mu.Unlock()
	type svcKey struct {
		env state.EnvironmentID
		svc state.ServiceID
	}
	stageOf := map[svcKey]struct {
		key   state.HibernationKey
		stage int
	}{}
	keep := map[state.HibernationKey]bool{}
	for _, gs := range spec {
		keep[gs.Key] = true
		for _, m := range gs.Members {
			stageOf[svcKey{gs.Environment, m.Service}] = struct {
				key   state.HibernationKey
				stage int
			}{gs.Key, m.Stage}
		}
		g := c.groups[gs.Key]
		if g == nil {
			g = c.newGroupLocked(gs.Key, now)
			c.groups[gs.Key] = g
		}
		g.spec, g.members, g.routes = gs, nil, nil
	}
	for key, g := range c.groups {
		if keep[key] {
			continue
		}
		delete(c.groups, key)
		if g.st != state.HibernationAwake || g.upTo < state.MaxHibernationStage {
			// Turned off (or out of this server): wake it, then forget it.
			c.startWakeLocked(g, state.TriggerPolicy, state.MaxHibernationStage)
		}
	}
	c.byWL = map[state.WorkloadID]state.HibernationKey{}
	if ns != nil {
		for i := range ns.Workloads {
			w := ns.Workloads[i]
			s, ok := stageOf[svcKey{w.Environment, w.Service}]
			if !ok {
				continue
			}
			g := c.groups[s.key]
			g.members = append(g.members, member{
				id: w.ID, service: w.Service, stage: s.stage, serving: w.Role == state.RoleServing,
				scheduled: w.Schedule != nil, spec: w,
			})
			c.byWL[w.ID] = s.key
		}
	}
	c.routes = map[state.RouteID]*route{}
	if ns != nil {
		for _, r := range ns.Routes {
			if r.Stopped || r.Maintenance {
				continue
			}
			var key state.HibernationKey
			var reached []state.WorkloadID
			for _, u := range r.Upstreams {
				if k, ok := c.byWL[u.Workload]; ok && u.Workload != "" {
					key = k
					reached = append(reached, u.Workload)
				}
			}
			if key == "" || len(reached) != len(r.Upstreams) {
				continue // validation refuses mixed routes; never reached
			}
			g := c.groups[key]
			rt := &route{spec: r, key: key, members: reached, wake: caddy.RouteWake{Screen: g.spec.WakeScreen, HealthPath: healthPath(g, reached)}}
			c.routes[r.ID] = rt
			g.routes = append(g.routes, r.ID)
		}
	}
	for _, g := range c.groups {
		slices.Sort(g.routes)
	}
	c.recomputeLocked(now)
}

// healthPath is the members' HTTP health path (the first one found).
func healthPath(g *group, reached []state.WorkloadID) string {
	for _, m := range g.members {
		if !slices.Contains(reached, m.id) || m.spec.Health == nil || m.spec.Health.Type != state.HealthHTTP {
			continue
		}
		return string(m.spec.Health.Path)
	}
	return ""
}

func (c *Controller) newGroupLocked(key state.HibernationKey, now time.Time) *group {
	g := &group{st: state.HibernationAwake, since: now, upTo: state.MaxHibernationStage, memMB: map[state.ServiceID]int{}}
	rec, ok := c.records[key]
	if !ok {
		// A group that just appeared (hibernation turned on, a new
		// preview) starts its idle clock now: its routes' earlier requests
		// were never counted, so turning hibernation on never stops an
		// app at once.
		g.awakeSince = now
		return g
	}
	delete(c.records, key)
	g.st, g.since, g.partial, g.upTo, g.freedMB, g.lastWake = rec.State, rec.Since, rec.Partial, rec.UpTo, rec.FreedMB, rec.LastWake
	if rec.LastActivityAt != nil {
		g.lastActivity = *rec.LastActivityAt
	}
	if rec.AwakeSince != nil {
		g.awakeSince = *rec.AwakeSince
	}
	for _, m := range rec.Members {
		g.memMB[m.Service] = m.LastMemoryMB
	}
	switch rec.State {
	case state.HibernationStopping:
		// The stop continues (docs/24 §4.4).
		g.resume, g.upTo = state.HibernationStopping, -1
	case state.HibernationWaking:
		g.resume, g.resumeCause = state.HibernationWaking, rec.Trigger
		if g.resumeCause == "" {
			g.resumeCause = state.TriggerRequest
		}
	case state.HibernationAsleep:
		g.upTo = -1
	}
	return g
}

// Member reports the group and stage of a workload.
func (c *Controller) Member(id state.WorkloadID) (state.HibernationKey, int, bool) {
	c.mu.Lock()
	defer c.mu.Unlock()
	m, g := c.memberLocked(id)
	if g == nil {
		return "", 0, false
	}
	return g.spec.Key, m.stage, true
}

func (c *Controller) memberLocked(id state.WorkloadID) (member, *group) {
	key, ok := c.byWL[id]
	if !ok {
		return member{}, nil
	}
	g := c.groups[key]
	if g == nil {
		return member{}, nil
	}
	for _, m := range g.members {
		if m.id == id {
			return m, g
		}
	}
	return member{}, nil
}

// Suppressed reports whether the reconciler must leave a member's
// container stopped: its group is asleep (or its stage isn't woken yet).
// Scheduled members are started by their schedule.
func (c *Controller) Suppressed(id state.WorkloadID) bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	m, g := c.memberLocked(id)
	return g != nil && !m.scheduled && m.stage > g.upTo
}

// SuppressedSet are the members Suppressed reports.
func (c *Controller) SuppressedSet() map[state.WorkloadID]bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	out := map[state.WorkloadID]bool{}
	for _, g := range c.groups {
		for _, m := range g.members {
			if !m.scheduled && m.stage > g.upTo {
				out[m.id] = true
			}
		}
	}
	return out
}

// SettlingSet are the members Settling reports.
func (c *Controller) SettlingSet() map[state.WorkloadID]bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	now := c.o.Now()
	out := map[state.WorkloadID]bool{}
	for _, g := range c.groups {
		for _, m := range g.members {
			if g.st != state.HibernationAwake || m.stage > g.upTo || now.Before(g.settleUntil) {
				out[m.id] = true
			}
		}
	}
	return out
}

// Settling reports whether liveness restarts skip a member: its group
// isn't awake, or it woke less than a wake deadline ago (docs/24 §4.6).
func (c *Controller) Settling(id state.WorkloadID) bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	m, g := c.memberLocked(id)
	if g == nil {
		return false
	}
	return g.st != state.HibernationAwake || m.stage > g.upTo || c.o.Now().Before(g.settleUntil)
}

// Waking reports whether a member's container was started by a wake (the
// startup log follower doesn't run for wakes, docs/24 §4.6).
func (c *Controller) Waking(id state.WorkloadID) bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	_, g := c.memberLocked(id)
	return g != nil && (g.st == state.HibernationWaking || c.o.Now().Before(g.settleUntil))
}

// Created is called after the reconciler created a suppressed member's
// container without starting it (a deployment or a changed spec while the
// group sleeps): the group wakes (trigger change).
func (c *Controller) Created(id state.WorkloadID) {
	c.mu.Lock()
	defer c.mu.Unlock()
	m, g := c.memberLocked(id)
	if g == nil || m.stage <= g.upTo {
		return
	}
	c.o.Log.Info("a member of a hibernating group was created; waking it", "group", g.spec.Key, "workload", id)
	c.requestWakeLocked(g, state.TriggerChange, state.MaxHibernationStage, false)
}

// Routes are the group routes for the edge config (caddy.WakeRoutes).
func (c *Controller) Routes() map[state.RouteID]caddy.RouteWake {
	c.mu.Lock()
	defer c.mu.Unlock()
	if len(c.routes) == 0 {
		return nil
	}
	out := make(map[state.RouteID]caddy.RouteWake, len(c.routes))
	for id, r := range c.routes {
		out[id] = r.wake
	}
	return out
}

// ---- observation ----

// Observed takes the facts of a finished reconcile pass and its resolver
// (dials of awake routes), then decides.
func (c *Controller) Observed(facts map[state.WorkloadID]Fact, resolve ingress.Resolver) {
	c.mu.Lock()
	c.facts, c.resolve = facts, resolve
	now := c.o.Now()
	for _, g := range c.groups {
		for id, s := range g.woke {
			if f, ok := facts[id]; ok && f.Running && !f.StartedAt.Before(s.StartedAt) && g.st == state.HibernationAwake {
				delete(g.woke, id) // the reconciler sees it now
			}
		}
		switch g.resume {
		case state.HibernationStopping:
			g.resume = ""
			g.busy = true
			go c.runHibernate(g, state.TriggerIdle, true)
		case state.HibernationWaking:
			g.resume = ""
			c.startWakeLocked(g, g.resumeCause, state.MaxHibernationStage)
		}
	}
	c.recomputeLocked(now)
	acts := c.decideLocked(now)
	c.mu.Unlock()
	c.apply(acts) //nolint:contextcheck // transitions run on the controller's own long-lived context
}

// recomputeLocked derives the holds and the edge table.
func (c *Controller) recomputeLocked(now time.Time) {
	edgeOK := c.o.Edge != nil && c.o.EdgeApplied()
	switch {
	case edgeOK:
		c.edgeDownSince = time.Time{}
	case c.edgeDownSince.IsZero():
		c.edgeDownSince = now
	}
	for _, g := range c.groups {
		g.hold, g.stray = "", false
		changing, scheduledRun := false, false
		for _, m := range g.members {
			f := c.facts[m.id]
			if m.scheduled && f.Running {
				scheduledRun = true
			}
			if !m.scheduled && f.Running && g.st == state.HibernationAsleep && !g.busy {
				g.stray = true
			}
			if m.serving && !m.scheduled && g.st == state.HibernationAwake && !g.busy && !now.Before(g.settleUntil) {
				switch f.Phase {
				case state.PhasePending, state.PhasePulling, state.PhaseStarting:
					changing = true
				}
			}
		}
		switch {
		case len(g.routes) == 0:
			g.hold = state.HoldNoRoute
		case !edgeOK:
			g.hold = state.HoldEdge
		case c.holds[g.spec.Key] > 0 || scheduledRun:
			g.hold = state.HoldTask
		case changing:
			g.hold = state.HoldChanging
		}
	}
	c.tableLocked()
}

type groupAction struct {
	g   *group
	act action
}

func (c *Controller) decideLocked(now time.Time) []groupAction {
	var out []groupAction
	for _, g := range c.groups {
		v := view{
			State: g.st, Busy: g.busy, Hold: g.hold, InFlight: g.inFlight, LastActivity: g.lastActivity,
			AwakeSince: g.awakeSince, IdleAfter: g.spec.IdleAfter.Std(), StrayRunning: g.stray,
		}
		if !c.edgeDownSince.IsZero() {
			v.EdgeDown = now.Sub(c.edgeDownSince)
		}
		if a := decide(v, now, c.boot); a != doNothing {
			out = append(out, groupAction{g, a})
		}
	}
	return out
}

func (c *Controller) apply(acts []groupAction) {
	for _, a := range acts {
		c.mu.Lock()
		switch a.act {
		case doHibernate:
			if !a.g.busy {
				a.g.busy = true
				go c.runHibernate(a.g, state.TriggerIdle, false)
			}
		case doWakeEdge:
			c.requestWakeLocked(a.g, state.TriggerEdge, state.MaxHibernationStage, false)
		case doRestop:
			if !a.g.busy {
				a.g.busy = true
				go c.runRestop(a.g)
			}
		}
		c.mu.Unlock()
	}
}

// tick reads the edge's activity, pushes the table when the module lost it
// and decides.
func (c *Controller) tick(ctx context.Context) {
	if c.o.Edge != nil && c.o.EdgeApplied() {
		if act, err := c.o.Edge.WakeActivity(ctx); err == nil {
			c.mu.Lock()
			c.mergeActivityLocked(act)
			lost := act.Gen != c.pushed
			c.mu.Unlock()
			if lost {
				_ = c.push(ctx)
			}
		} else {
			c.o.Log.Debug("reading the edge's wake activity failed", "err", err)
		}
	}
	c.mu.Lock()
	now := c.o.Now()
	c.recomputeLocked(now)
	acts := c.decideLocked(now)
	if now.Sub(c.savedAct) >= activityPersist {
		c.savedAct = now
		c.saveLocked()
	}
	c.mu.Unlock()
	c.apply(acts) //nolint:contextcheck // transitions run on the controller's own long-lived context
}

// mergeActivityLocked keeps the newest activity per group (a Caddy restart
// resets the module's counters, never the group's clock, docs/24 §7.2).
func (c *Controller) mergeActivityLocked(act caddy.WakeActivity) {
	for _, g := range c.groups {
		g.inFlight = 0
	}
	for id, a := range act.Routes {
		r := c.routes[id]
		if r == nil {
			continue
		}
		g := c.groups[r.key]
		if g == nil {
			continue
		}
		g.inFlight += max(a.InFlight, 0)
		if a.LastActivity != nil && a.LastActivity.After(g.lastActivity) && !a.LastActivity.After(c.o.Now().Add(time.Minute)) {
			g.lastActivity = a.LastActivity.UTC()
		}
	}
}

// ---- edge table ----

// tableLocked computes the edge table and bumps the generation when it
// changed (the push follows).
func (c *Controller) tableLocked() {
	t := make(map[state.RouteID]caddy.WakeRouteState, len(c.routes))
	for id, r := range c.routes {
		g := c.groups[r.key]
		if g == nil {
			continue
		}
		t[id] = c.routeStateLocked(g, r)
	}
	if mapsEqual(t, c.table) {
		return
	}
	c.table = t
	c.gen++
	c.notifyLocked()
	c.kickPush()
}

func (c *Controller) kickPush() {
	select {
	case c.pushKick <- struct{}{}:
	default:
	}
}

func mapsEqual(a, b map[state.RouteID]caddy.WakeRouteState) bool {
	if len(a) != len(b) || (a == nil) != (b == nil) {
		return false
	}
	for k, v := range a {
		w, ok := b[k]
		if !ok || v.State != w.State || !slices.Equal(v.Dials, w.Dials) {
			return false
		}
	}
	return true
}

// routeStateLocked is a route's edge state: awake (with its dials) when
// its group is awake, or waking and every member the route reaches is
// ready; asleep otherwise (docs/24 §4.3, §6.3).
func (c *Controller) routeStateLocked(g *group, r *route) caddy.WakeRouteState {
	asleep := caddy.WakeRouteState{State: caddy.WakeAsleep}
	if g.edgeAsleep || (g.st != state.HibernationAwake && g.st != state.HibernationWaking) {
		return asleep
	}
	for _, id := range r.members {
		m, mg := c.memberLocked(id)
		if mg == nil {
			continue
		}
		if m.serving && m.stage > g.upTo {
			return asleep
		}
		if g.st == state.HibernationWaking && m.serving {
			if _, ok := g.woke[id]; !ok {
				return asleep
			}
		}
	}
	routes := caddy.ResolveRoutes([]state.RouteSpec{r.spec}, func(id state.WorkloadID) (ingress.Endpoint, bool) {
		if s, ok := g.woke[id]; ok {
			m, _ := c.memberLocked(id)
			return ingress.Endpoint{Addr: s.Addr, Serving: m.serving, Ready: true, Running: true}, true
		}
		if c.resolve == nil {
			return ingress.Endpoint{}, false
		}
		return c.resolve(id)
	})
	dials := routes[0].Dial
	slices.Sort(dials)
	return caddy.WakeRouteState{State: caddy.WakeAwake, Dials: dials}
}

// push sends the current table to the module.
func (c *Controller) push(ctx context.Context) error {
	if c.o.Edge == nil || !c.o.EdgeApplied() {
		return nil
	}
	c.mu.Lock()
	t := caddy.WakeTable{Gen: c.gen, Routes: make(map[state.RouteID]caddy.WakeRouteState, len(c.table))}
	for k, v := range c.table {
		t.Routes[k] = v
	}
	c.mu.Unlock()
	pctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	if err := c.o.Edge.PutWakeState(pctx, t); err != nil {
		var se *caddy.AdminStatusError
		var held struct {
			Gen uint64 `json:"gen"`
		}
		if errors.As(err, &se) && se.Status == http.StatusConflict && json.Unmarshal([]byte(se.Body), &held) == nil && held.Gen >= t.Gen {
			// The module holds a newer generation (launchroomd's clock went
			// back across a restart): continue above it.
			c.mu.Lock()
			c.gen = max(c.gen, held.Gen+1)
			c.mu.Unlock()
			c.kickPush()
		}
		c.o.Log.Debug("pushing the wake table to the edge failed", "err", err)
		return err
	}
	c.mu.Lock()
	c.pushed = max(c.pushed, t.Gen)
	c.mu.Unlock()
	return nil
}

func (c *Controller) notifyLocked() {
	close(c.changed)
	c.changed = make(chan struct{})
}

// ---- wakes ----

// refusal is a wake the memory check refused.
type refusal struct {
	needMB, availableMB int64
}

// requestWakeLocked wakes g up to stage upTo (coalesced with a running
// transition). It returns the refusal of the memory check.
func (c *Controller) requestWakeLocked(g *group, trigger state.HibernationTrigger, upTo int, force bool) *refusal {
	if g.st == state.HibernationAwake && g.upTo >= upTo && !g.edgeAsleep {
		return nil
	}
	if g.busy {
		if p := g.pending; p != nil {
			p.upTo, p.force = max(p.upTo, upTo), p.force || force
		} else {
			g.pending = &pendingWake{trigger: trigger, upTo: upTo, force: force}
		}
		return nil
	}
	if !bypassesAdmission(trigger, force) {
		if r := c.admitLocked(g, upTo); r != nil {
			c.refuseLocked(g, trigger, r)
			return r
		}
	}
	c.startWakeLocked(g, trigger, upTo)
	return nil
}

// admitLocked is the memory check (nil: admitted, or unknown memory).
func (c *Controller) admitLocked(g *group, upTo int) *refusal {
	if c.o.MemInfo == nil {
		return nil
	}
	var need int64
	seen := map[state.ServiceID]bool{}
	for _, m := range g.members {
		if m.scheduled || !m.serving || m.stage > upTo || c.facts[m.id].Running {
			continue
		}
		// lastMemoryMb is per service (all its replicas before the stop).
		if last := g.memMB[m.service]; last > 0 {
			if !seen[m.service] {
				need += int64(last)
			}
			seen[m.service] = true
			continue
		}
		need += memberNeed(0, m.spec.Resources.MemoryMB)
	}
	if need == 0 {
		return nil
	}
	avail, total, ok := c.o.MemInfo()
	if !ok || admission(need, avail, total) {
		return nil
	}
	return &refusal{needMB: need, availableMB: max(avail, 0)}
}

func (c *Controller) refuseLocked(g *group, trigger state.HibernationTrigger, r *refusal) {
	now := c.o.Now().UTC()
	g.refusedUntil = now.Add(RefusedRetry)
	g.lastWake = &state.HibernationWake{At: now, Trigger: trigger, Outcome: state.WakeRefused}
	if !g.refusing {
		g.refusing = true
		c.o.Log.Warn("not enough free memory to wake a hibernating group", "group", g.spec.Key, "needMb", r.needMB, "availableMb", r.availableMB)
		c.eventLocked(state.HibernationEvent{
			Group: g.spec.Key, Kind: state.EventWakeRefused, Trigger: trigger,
			NeedMB: int(r.needMB), AvailableMB: int(r.availableMB),
			Message: fmt.Sprintf("needs about %d MB, %d MB available", r.needMB, r.availableMB),
		})
	}
	if g.st == state.HibernationWaking {
		g.st, g.since = state.HibernationAsleep, now
	}
	c.saveLocked()
	c.notifyLocked()
	c.o.OnChange()
}

func (c *Controller) startWakeLocked(g *group, trigger state.HibernationTrigger, upTo int) {
	if g.busy {
		g.pending = &pendingWake{trigger: trigger, upTo: upTo}
		return
	}
	g.busy = true
	go c.runWake(g, trigger, upTo)
}

// finish ends a transition: a wake requested meanwhile starts now.
func (c *Controller) finish(g *group) {
	c.mu.Lock()
	defer c.mu.Unlock()
	g.busy = false
	if p := g.pending; p != nil {
		g.pending = nil
		if c.groups[g.spec.Key] == g {
			c.requestWakeLocked(g, p.trigger, p.upTo, p.force)
		}
	}
	c.recomputeLocked(c.o.Now())
	c.notifyLocked()
}

func (c *Controller) runtime() Runtime {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.rt
}

// runWake starts the members stage by stage (docs/24 §4.3).
func (c *Controller) runWake(g *group, trigger state.HibernationTrigger, upTo int) {
	defer c.finish(g)
	c.wake(g, trigger, upTo)
}

func (c *Controller) wake(g *group, trigger state.HibernationTrigger, upTo int) {
	rt := c.runtime()
	c.mu.Lock()
	ctx := c.ctx
	start := c.o.Now()
	from := g.st
	g.st, g.since, g.edgeAsleep, g.wakeTrigger = state.HibernationWaking, start.UTC(), false, trigger
	g.woke = map[state.WorkloadID]Started{}
	g.lastWake = &state.HibernationWake{At: start.UTC(), Trigger: trigger}
	g.refusing = false
	members := slices.Clone(g.members)
	c.saveLocked()
	c.tableLocked()
	c.mu.Unlock()
	c.o.OnChange()
	c.o.Log.Info("waking a hibernating group", "group", g.spec.Key, "trigger", trigger, "from", from)

	deadline := start.Add(WakeDeadline)
	var failedWL state.WorkloadID
	var failedMsg string
	maxStage := 0
	for _, m := range members {
		if !m.scheduled {
			maxStage = max(maxStage, m.stage)
		}
	}
	upTo = min(upTo, state.MaxHibernationStage)
	for stage := 0; stage <= upTo && rt != nil; stage++ {
		c.mu.Lock()
		g.upTo = max(g.upTo, stage)
		c.tableLocked()
		c.mu.Unlock()
		var wg sync.WaitGroup
		var fmu sync.Mutex
		for _, m := range members {
			if m.stage != stage || m.scheduled || !m.serving {
				continue
			}
			wg.Add(1)
			go func() {
				defer wg.Done()
				s, err := c.startAndWait(ctx, rt, m, deadline)
				if err != nil {
					fmu.Lock()
					if failedWL == "" {
						failedWL, failedMsg = m.id, err.Error()
					}
					fmu.Unlock()
					return
				}
				c.mu.Lock()
				g.woke[m.id] = s
				c.tableLocked()
				c.mu.Unlock()
			}()
		}
		wg.Wait()
	}
	end := c.o.Now()
	c.mu.Lock()
	defer c.mu.Unlock()
	g.upTo = max(g.upTo, upTo)
	g.st, g.since, g.awakeSince, g.partial = state.HibernationAwake, end.UTC(), end.UTC(), upTo < maxStage
	g.freedMB, g.settleUntil = 0, end.Add(WakeDeadline)
	ms := int(end.Sub(start) / time.Millisecond)
	ev := state.HibernationEvent{Group: g.spec.Key, Kind: state.EventWoke, Trigger: trigger, DurationMs: ms}
	g.lastWake.Outcome, g.lastWake.ReadyMs = state.WakeReady, ms
	if failedWL != "" {
		g.lastWake.Outcome, g.lastWake.ReadyMs = state.WakeFailed, 0
		ev.Kind, ev.Workload, ev.Message = state.EventWakeFailed, failedWL, state.Clip(failedMsg, 1024)
		c.o.Log.Warn("a hibernating group didn't wake in time; the usual health rules apply", "group", g.spec.Key, "workload", failedWL, "err", failedMsg)
	} else {
		c.o.Log.Info("hibernating group woke", "group", g.spec.Key, "trigger", trigger, "readyMs", ms)
	}
	c.eventLocked(ev)
	c.saveLocked()
	c.tableLocked()
	c.o.OnChange()
	c.o.OnWake()
}

// startAndWait starts a member and waits until it is ready (docs/24 §4.3
// step 3): its health check passes (checked every 100 ms), its port
// accepts a connection when it has no check, or it runs when it has no port.
func (c *Controller) startAndWait(ctx context.Context, rt Runtime, m member, deadline time.Time) (Started, error) {
	var s Started
	var err error
	for {
		s, err = rt.StartMember(ctx, m.id)
		if !errors.Is(err, ErrNoContainer) {
			break
		}
		c.o.OnWake() // the reconciler creates it
		if !c.sleepUntil(ctx, deadline, time.Second) {
			return s, fmt.Errorf("%s has no container yet", m.id)
		}
	}
	if err != nil {
		return s, err
	}
	if m.spec.Port == nil || !s.Addr.IsValid() {
		return s, nil
	}
	addr := netip.AddrPortFrom(s.Addr, uint16(*m.spec.Port)) //nolint:gosec // validated 1-65535
	var last error
	for {
		if m.spec.Health != nil {
			probe := netip.AddrPortFrom(s.Addr, uint16(m.spec.Health.ProbePort(*m.spec.Port))) //nolint:gosec // validated 1-65535
			t := health.Target{Workload: m.id, ContainerID: s.ContainerID, Addr: probe, Spec: *m.spec.Health, StartedAt: s.StartedAt}
			timeout := min(max(m.spec.Health.Timeout.Std(), 100*time.Millisecond), 2*time.Second)
			pctx, cancel := context.WithTimeout(ctx, timeout)
			last = c.o.Probe(pctx, t)
			cancel()
			if last == nil {
				rt.AdoptHealth(m.id, t)
				return s, nil
			}
		} else {
			d := net.Dialer{Timeout: 2 * time.Second}
			conn, err := d.DialContext(ctx, "tcp", addr.String())
			if err == nil {
				_ = conn.Close()
				return s, nil
			}
			last = err
		}
		if !c.sleepUntil(ctx, deadline, readyInterval) {
			return s, fmt.Errorf("not ready after %s: %w", WakeDeadline, last)
		}
	}
}

// sleepUntil waits d; false once the deadline passed or ctx ended.
func (c *Controller) sleepUntil(ctx context.Context, deadline time.Time, d time.Duration) bool {
	if !c.o.Now().Add(d).Before(deadline) {
		return false
	}
	select {
	case <-ctx.Done():
		return false
	case <-time.After(d):
		return true
	}
}

// ---- hibernation ----

// runHibernate stops a group (docs/24 §4.3 "Hibernating, step by step").
// resumed: a stop persisted before a restart continues without the edge
// steps.
func (c *Controller) runHibernate(g *group, trigger state.HibernationTrigger, resumed bool) {
	defer c.finish(g)
	ctx := c.context()
	start := c.o.Now()
	if !resumed && !c.edgeAsleep(ctx, g, trigger) {
		return
	}
	rt := c.runtime()
	c.mu.Lock()
	if c.groups[g.spec.Key] != g || (!resumed && g.pending != nil) {
		g.edgeAsleep = false
		c.tableLocked()
		c.mu.Unlock()
		return
	}
	g.st, g.since, g.upTo = state.HibernationStopping, start.UTC(), -1
	freed, used := 0, map[state.ServiceID]int{}
	for _, m := range g.members {
		if m.scheduled || !c.facts[m.id].Running {
			continue
		}
		if mb, ok := c.memory(m.id); ok && mb > 0 {
			used[m.service] += mb
			freed += mb
		}
	}
	for svc, mb := range used {
		g.memMB[svc] = mb // the wake estimate (docs/24 §8.1)
	}
	if !resumed || g.freedMB == 0 {
		g.freedMB = freed
	}
	members := slices.Clone(g.members)
	c.saveLocked()
	c.tableLocked()
	c.mu.Unlock()
	c.o.OnChange()
	c.o.Log.Info("hibernating a group", "group", g.spec.Key, "trigger", trigger)

	cancelled := false
	for stage := state.MaxHibernationStage; stage >= 0 && rt != nil; stage-- {
		c.mu.Lock()
		if g.pending != nil {
			cancelled = true // a wake arrived: stops not begun are cancelled
		}
		c.mu.Unlock()
		if cancelled {
			break
		}
		var wg sync.WaitGroup
		for _, m := range members {
			if m.stage != stage || m.scheduled {
				continue
			}
			wg.Add(1)
			go func() {
				defer wg.Done()
				sctx, cancel := context.WithTimeout(ctx, 5*time.Minute)
				defer cancel()
				if err := rt.StopMember(sctx, m.id); err != nil {
					c.o.Log.Warn("hibernation: stop failed", "group", g.spec.Key, "workload", m.id, "err", err)
				}
			}()
		}
		wg.Wait()
	}
	end := c.o.Now()
	c.mu.Lock()
	if cancelled {
		p := g.pending
		g.pending = nil
		c.mu.Unlock()
		c.wake(g, p.trigger, p.upTo)
		return
	}
	g.st, g.since = state.HibernationAsleep, end.UTC()
	c.eventLocked(state.HibernationEvent{
		Group: g.spec.Key, Kind: state.EventHibernated, Trigger: trigger,
		DurationMs: int(end.Sub(start) / time.Millisecond), FreedMB: g.freedMB,
	})
	c.saveLocked()
	c.tableLocked()
	c.mu.Unlock()
	c.o.Log.Info("group hibernated", "group", g.spec.Key, "freedMb", g.freedMB)
	c.o.OnChange()
}

// edgeAsleep pushes the group's routes asleep and checks that no request
// came in meanwhile (steps 2 and 3). false: the group stays awake.
func (c *Controller) edgeAsleep(ctx context.Context, g *group, trigger state.HibernationTrigger) bool {
	c.mu.Lock()
	if g.st != state.HibernationAwake || c.groups[g.spec.Key] != g {
		c.mu.Unlock()
		return false
	}
	before := g.lastActivity
	g.edgeAsleep = true
	c.tableLocked()
	c.mu.Unlock()
	stay := func(why string) bool {
		c.o.Log.Info("hibernation postponed", "group", g.spec.Key, "reason", why)
		c.mu.Lock()
		g.edgeAsleep = false
		c.tableLocked()
		c.mu.Unlock()
		return false
	}
	if c.o.Edge == nil || !c.o.EdgeApplied() {
		return trigger == state.TriggerManual || stay("the edge has no wake handler")
	}
	if err := c.push(ctx); err != nil {
		return stay("the edge didn't take the table: " + err.Error())
	}
	waitUntil := c.o.Now().Add(ManualWait)
	for {
		act, err := c.o.Edge.WakeActivity(ctx)
		if err != nil {
			return stay("the edge's activity couldn't be read: " + err.Error())
		}
		c.mu.Lock()
		c.mergeActivityLocked(act)
		busy := g.inFlight > 0
		newer := g.lastActivity.After(before)
		c.mu.Unlock()
		if !busy && (!newer || trigger == state.TriggerManual) {
			return true
		}
		if trigger != state.TriggerManual {
			return stay("a request arrived")
		}
		if !c.o.Now().Before(waitUntil) {
			return true
		}
		select {
		case <-ctx.Done():
			return stay("shutting down")
		case <-time.After(250 * time.Millisecond):
		}
	}
}

// runRestop stops members of an asleep group that Docker started on its
// own (an "always" restart policy after a reboot).
func (c *Controller) runRestop(g *group) {
	defer c.finish(g)
	rt := c.runtime()
	if rt == nil {
		return
	}
	ctx := c.context()
	c.mu.Lock()
	var ids []state.WorkloadID
	for _, m := range g.members {
		if !m.scheduled && c.facts[m.id].Running {
			ids = append(ids, m.id)
		}
	}
	c.mu.Unlock()
	for _, id := range ids {
		c.o.Log.Info("stopping a member of a hibernating group that was started outside launchroom", "group", g.spec.Key, "workload", id)
		if err := rt.StopMember(ctx, id); err != nil {
			c.o.Log.Warn("hibernation: stop failed", "workload", id, "err", err)
		}
	}
}

func (c *Controller) context() context.Context {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.ctx
}

func (c *Controller) memory(id state.WorkloadID) (int, bool) {
	if c.o.Memory == nil {
		return 0, false
	}
	return c.o.Memory(id)
}

// ---- events, persistence, report ----

func (c *Controller) eventLocked(ev state.HibernationEvent) {
	now := c.o.Now().UTC()
	c.seq = max(c.seq+1, uint64(max(now.UnixMicro(), 1))) //nolint:gosec // positive
	ev.Seq, ev.At = c.seq, now
	c.events = append(c.events, ev)
	if over := len(c.events) - eventBuffer; over > 0 {
		c.events = c.events[over:]
	}
}

// PendingEvents are the undelivered events, oldest first (≤ 64).
func (c *Controller) PendingEvents() []state.HibernationEvent {
	c.mu.Lock()
	defer c.mu.Unlock()
	n := min(len(c.events), state.MaxHibernationEvents)
	if n == 0 {
		return nil
	}
	return slices.Clone(c.events[:n])
}

// AckEvents drops the events of an accepted report.
func (c *Controller) AckEvents(evs []state.HibernationEvent) {
	if len(evs) == 0 {
		return
	}
	sent := make(map[uint64]bool, len(evs))
	for _, e := range evs {
		sent[e.Seq] = true
	}
	c.mu.Lock()
	c.events = slices.DeleteFunc(c.events, func(e state.HibernationEvent) bool { return sent[e.Seq] })
	c.mu.Unlock()
}

// Status is Report.hibernation: every group of the current NodeState.
func (c *Controller) Status() []state.HibernationGroupStatus {
	c.mu.Lock()
	defer c.mu.Unlock()
	if len(c.groups) == 0 {
		return nil
	}
	out := make([]state.HibernationGroupStatus, 0, len(c.groups))
	for _, g := range c.groups {
		st := state.HibernationGroupStatus{Key: g.spec.Key, State: g.st, Since: g.since.UTC()}
		if g.st == state.HibernationAwake {
			st.Partial, st.Hold = g.partial, g.hold
			v := view{State: g.st, Hold: g.hold, LastActivity: g.lastActivity, AwakeSince: g.awakeSince, IdleAfter: g.spec.IdleAfter.Std()}
			st.HibernatesAt = hibernatesAt(v, c.boot)
		}
		if !g.lastActivity.IsZero() {
			t := g.lastActivity.UTC()
			st.LastActivityAt = &t
		}
		if g.st == state.HibernationAsleep || g.st == state.HibernationStopping {
			st.FreedMB = g.freedMB
		}
		if g.lastWake != nil {
			w := *g.lastWake
			st.LastWake = &w
		}
		out = append(out, st)
	}
	slices.SortFunc(out, func(a, b state.HibernationGroupStatus) int {
		switch {
		case a.Key < b.Key:
			return -1
		case a.Key > b.Key:
			return 1
		}
		return 0
	})
	return out
}

func (c *Controller) saveLocked() {
	recs := make([]groupRecord, 0, len(c.groups))
	for _, g := range c.groups {
		r := groupRecord{
			Key: g.spec.Key, State: g.st, Since: g.since.UTC(), Partial: g.partial, UpTo: g.upTo,
			FreedMB: g.freedMB, LastWake: g.lastWake, Trigger: g.wakeTrigger,
		}
		if !g.lastActivity.IsZero() {
			t := g.lastActivity.UTC()
			r.LastActivityAt = &t
		}
		if !g.awakeSince.IsZero() {
			t := g.awakeSince.UTC()
			r.AwakeSince = &t
		}
		svcs := make([]state.ServiceID, 0, len(g.memMB))
		for s := range g.memMB {
			svcs = append(svcs, s)
		}
		slices.Sort(svcs)
		for _, s := range svcs {
			r.Members = append(r.Members, memberRecord{Service: s, LastMemoryMB: g.memMB[s]})
		}
		recs = append(recs, r)
	}
	if err := save(c.o.File, recs); err != nil {
		c.o.Log.Warn("cannot save the hibernation state", "err", err)
	}
}
