package lrwake

import (
	"sync"
	"time"
)

// The edge table (docs/24 §6.3): per route its state ("awake" with dials,
// "asleep", or unknown), the activity counters launchroomd reads (§7.2) and
// the waiters of a wake. It lives in the process, so config reloads keep it;
// a Caddy restart empties it (gen 0).

// Route states in the table.
const (
	stateAwake  = "awake"
	stateAsleep = "asleep"
)

// Caps of waiting requests (docs/24 §6.4).
var (
	maxWaitersPerRoute = 512
	maxWaitersTotal    = 4096
)

type routeState struct {
	state string // stateAwake, stateAsleep or "" (unknown)
	dials []string
	// gen is the generation of state and dials: a PUT or a wake answer
	// with an older one never replaces them.
	gen uint64
	// refusedUntil: launchroomd refused the wake (memory) until then.
	refusedUntil time.Time

	inFlight     int64
	lastActivity time.Time
	requests     uint64

	waiters int
	// waking: a wake loop runs for this route.
	waking bool
	// changed is closed (and replaced) on every change of state, dials or
	// refusal, so waiters wake up.
	changed chan struct{}
}

type store struct {
	mu      sync.Mutex
	gen     uint64
	routes  map[string]*routeState
	waiters int
}

// table is the process-wide edge table.
var table = newStore()

func newStore() *store { return &store{routes: map[string]*routeState{}} }

// get returns the route's entry, creating it (s.mu held).
func (s *store) get(route string) *routeState {
	rs := s.routes[route]
	if rs == nil {
		rs = &routeState{changed: make(chan struct{})}
		s.routes[route] = rs
	}
	return rs
}

func (rs *routeState) notify() {
	close(rs.changed)
	rs.changed = make(chan struct{})
}

func (rs *routeState) awake() bool { return rs.state == stateAwake && len(rs.dials) > 0 }

// status is the word of the wake status path.
func (rs *routeState) status(now time.Time) string {
	switch {
	case rs.awake():
		return "awake"
	case now.Before(rs.refusedUntil):
		return "refused"
	}
	return "waking"
}

// admit counts a request when the route is awake (one lock with the state
// read, docs/24 §4.3 step 3) and reports whether it was.
func (s *store) admit(route string, now time.Time) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	if !rs.awake() {
		return false
	}
	rs.inFlight++
	rs.requests++
	rs.lastActivity = now
	return true
}

// enterWait counts a request that waits for a wake; false when the caps are
// reached (nothing counted then).
func (s *store) enterWait(route string, now time.Time) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	if rs.waiters >= maxWaitersPerRoute || s.waiters >= maxWaitersTotal {
		return false
	}
	rs.waiters++
	s.waiters++
	rs.inFlight++
	rs.requests++
	rs.lastActivity = now
	return true
}

// stopWaiting ends a request's wait (it stays in flight).
func (s *store) stopWaiting(route string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	rs.waiters--
	s.waiters--
}

// done ends a counted request.
func (s *store) done(route string, now time.Time) {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	rs.inFlight--
	rs.lastActivity = now
}

// snapshot returns whether the route is awake, its status word and the
// channel closed on its next change.
func (s *store) snapshot(route string, now time.Time) (awake bool, status string, changed <-chan struct{}) {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	return rs.awake(), rs.status(now), rs.changed
}

func (s *store) dials(route string) []string {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.routes[route]
	if rs == nil || rs.state != stateAwake {
		return nil
	}
	return append([]string(nil), rs.dials...)
}

// tableRoute is one route of a PUT.
type tableRoute struct {
	State string   `json:"state"`
	Dials []string `json:"dials,omitempty"`
}

// replace applies a PUT: false when gen is older than the table's.
// Routes missing from the PUT become unknown; their counters stay.
func (s *store) replace(gen uint64, routes map[string]tableRoute) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	if gen < s.gen {
		return false
	}
	s.gen = gen
	for id, rs := range s.routes {
		if _, ok := routes[id]; ok || gen < rs.gen {
			continue
		}
		if rs.state != "" || rs.dials != nil {
			rs.state, rs.dials, rs.gen = "", nil, gen
			rs.notify()
		}
	}
	for id, tr := range routes {
		rs := s.get(id)
		if gen < rs.gen {
			continue // a newer wake answer for this route
		}
		rs.state, rs.dials, rs.gen = tr.State, append([]string(nil), tr.Dials...), gen
		if rs.awake() {
			rs.refusedUntil = time.Time{}
		}
		rs.notify()
	}
	return true
}

// woke applies a wake answer "awake"; false when the route holds a newer
// generation.
func (s *store) woke(route string, gen uint64, dials []string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	if gen < rs.gen {
		return false
	}
	rs.state, rs.dials, rs.gen, rs.refusedUntil = stateAwake, append([]string(nil), dials...), gen, time.Time{}
	rs.notify()
	return true
}

func (s *store) refused(route string, until time.Time) {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	rs.refusedUntil = until
	rs.notify()
}

// startLoop marks a wake loop as running; false when one already runs.
func (s *store) startLoop(route string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	if rs.waking {
		return false
	}
	rs.waking = true
	return true
}

// loopState is what a wake loop needs to decide its next step.
func (s *store) loopState(route string) (awake bool, waiters int) {
	s.mu.Lock()
	defer s.mu.Unlock()
	rs := s.get(route)
	return rs.awake(), rs.waiters
}

func (s *store) endLoop(route string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.get(route).waking = false
}

// activityRoute is one route of GET /launchroom/wake/activity.
type activityRoute struct {
	InFlight     int64   `json:"inFlight"`
	LastActivity *string `json:"lastActivity,omitempty"`
	Requests     uint64  `json:"requests"`
}

type activity struct {
	Gen    uint64                   `json:"gen"`
	Routes map[string]activityRoute `json:"routes"`
}

func (s *store) activity() activity {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := activity{Gen: s.gen, Routes: make(map[string]activityRoute, len(s.routes))}
	for id, rs := range s.routes {
		a := activityRoute{InFlight: max(rs.inFlight, 0), Requests: rs.requests}
		if !rs.lastActivity.IsZero() {
			t := rs.lastActivity.UTC().Format(time.RFC3339Nano)
			a.LastActivity = &t
		}
		out.Routes[id] = a
	}
	return out
}
