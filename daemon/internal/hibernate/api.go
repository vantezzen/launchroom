package hibernate

import (
	"context"
	"crypto/rand"
	"crypto/subtle"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"os"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ---- the hibernation task (Wake now, Hibernate now) ----

// TaskError is a hibernation task the server refuses (failure class
// config_error, docs/24 §4.1).
type TaskError struct{ Msg string }

func (e *TaskError) Error() string { return e.Msg }

// Failure classifies the task failure (tasks.Runner).
func (e *TaskError) Failure() *state.TaskFailure {
	return &state.TaskFailure{Class: state.FailureConfig}
}

// holdText says why a group can't hibernate now.
func holdText(h state.HibernationHold) string {
	switch h {
	case state.HoldNoRoute:
		return "Nothing could wake this service again: no domain on this server routes to it."
	case state.HoldEdge:
		return "This server's edge can't wake services right now, so it stays awake."
	case state.HoldTask:
		return "A task uses this service right now."
	case state.HoldChanging:
		return "This service is being deployed or changed right now."
	}
	return ""
}

// Task runs the hibernation task: it succeeds once the action is accepted;
// the outcome shows in the report (docs/24 §4.1).
func (c *Controller) Task(spec *state.HibernationTaskSpec) error {
	c.mu.Lock()
	defer c.mu.Unlock()
	g := c.groups[spec.Group]
	if g == nil {
		return &TaskError{Msg: "This service doesn't hibernate on this server."}
	}
	switch spec.Action {
	case state.ActionWake:
		g.refusing = false // a manual wake starts a new refusal episode
		c.requestWakeLocked(g, state.TriggerManual, state.MaxHibernationStage, spec.Force)
		return nil
	case state.ActionHibernate:
		if g.st == state.HibernationAsleep || g.st == state.HibernationStopping {
			return nil
		}
		c.recomputeLocked(c.o.Now())
		if g.hold != "" {
			return &TaskError{Msg: holdText(g.hold)}
		}
		if g.busy {
			return &TaskError{Msg: "This service is waking up. Try again when it is awake."}
		}
		g.busy = true
		go c.runHibernate(g, state.TriggerManual, false)
		return nil
	}
	return &TaskError{Msg: "unknown hibernation action"}
}

// ---- tasks and schedules that need members running ----

// EnsureAwake wakes the stages of a member's group up to the member's
// stage (upToBelow: only the stages below it, for a one-off command) and
// waits for them; the group doesn't hibernate until release is called
// (docs/24 §4.6). Workloads of no group return at once.
func (c *Controller) EnsureAwake(ctx context.Context, id state.WorkloadID, trigger state.HibernationTrigger, below bool) (release func(), err error) {
	c.mu.Lock()
	m, g := c.memberLocked(id)
	if g == nil {
		c.mu.Unlock()
		return func() {}, nil
	}
	return c.ensureLocked(ctx, g, m.stage, trigger, below)
}

// EnsureServiceAwake is EnsureAwake for a service of an environment (a
// one-off command runs in its own container: only the stages below the
// service wake).
func (c *Controller) EnsureServiceAwake(ctx context.Context, env state.EnvironmentID, svc state.ServiceID, trigger state.HibernationTrigger) (release func(), err error) {
	c.mu.Lock()
	for _, g := range c.groups {
		if g.spec.Environment != env {
			continue
		}
		for _, m := range g.members {
			if m.service == svc {
				return c.ensureLocked(ctx, g, m.stage, trigger, true)
			}
		}
	}
	c.mu.Unlock()
	return func() {}, nil
}

// ensureLocked holds g, wakes it up to the stage and waits (unlocks c.mu).
func (c *Controller) ensureLocked(ctx context.Context, g *group, stage int, trigger state.HibernationTrigger, below bool) (func(), error) {
	key := g.spec.Key
	c.holds[key]++
	var once sync.Once
	release := func() {
		once.Do(func() {
			c.mu.Lock()
			if c.holds[key]--; c.holds[key] <= 0 {
				delete(c.holds, key)
			}
			// The idle clock restarts when the task ends.
			if g.st == state.HibernationAwake {
				g.awakeSince = c.o.Now().UTC()
			}
			c.mu.Unlock()
		})
	}
	want := stage
	if below {
		want = stage - 1
	}
	if want < 0 {
		c.mu.Unlock()
		return release, nil
	}
	if r := c.requestWakeLocked(g, trigger, want, false); r != nil { //nolint:contextcheck // transitions run on the controller's own long-lived context
		c.mu.Unlock()
		release()
		return func() {}, fmt.Errorf("the server is short on memory: the service needs about %d MB, %d MB are available", r.needMB, r.availableMB)
	}
	c.mu.Unlock()
	wait := WakeDeadline + 5*time.Second
	if trigger == state.TriggerSchedule {
		wait = ScheduleWait
	}
	if err := c.waitAwake(ctx, g, want, wait); err != nil {
		release()
		return func() {}, err
	}
	return release, nil
}

// waitAwake waits until g is awake up to stage want.
func (c *Controller) waitAwake(ctx context.Context, g *group, want int, d time.Duration) error {
	deadline := time.NewTimer(d)
	defer deadline.Stop()
	for {
		c.mu.Lock()
		done := g.st == state.HibernationAwake && g.upTo >= want && !g.busy
		ch := c.changed
		c.mu.Unlock()
		if done {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-deadline.C:
			return errors.New("the service didn't wake up in time")
		case <-ch:
		}
	}
}

// ScheduleWake prepares a due scheduled member of a group that isn't fully
// awake: the stages below it wake (trigger schedule, partial) within 60 s.
// false: they didn't, the run is skipped (docs/24 §4.6). The run holds the
// group while it runs (its container is running).
func (c *Controller) ScheduleWake(ctx context.Context, id state.WorkloadID) bool {
	release, err := c.EnsureAwake(ctx, id, state.TriggerSchedule, true)
	if err != nil {
		c.o.Log.Warn("scheduled run skipped: its hibernating group didn't wake", "workload", id, "err", err)
		return false
	}
	release()
	return true
}

// ---- the loopback wake endpoint (docs/24 §6.2) ----

// Token returns the wake endpoint's bearer token (caddy.WakeRoutes).
func (c *Controller) Token() []byte {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.token
}

// LoadToken reads data/daemon/wake-token, creating it once (32 random
// bytes, standard base64, 0600).
func (c *Controller) LoadToken(path string) error {
	raw, err := os.ReadFile(path) //nolint:gosec // G304: launchroomd's own data dir, never from input
	if err == nil {
		tok := []byte(strings.TrimSpace(string(raw)))
		if b, derr := base64.StdEncoding.DecodeString(string(tok)); derr == nil && len(b) == 32 {
			c.mu.Lock()
			c.token = tok
			c.mu.Unlock()
			return nil
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return err
	}
	tok := []byte(base64.StdEncoding.EncodeToString(b))
	if err := atomicfile.Write(path, tok, 0o600); err != nil {
		return err
	}
	c.mu.Lock()
	c.token = tok
	c.mu.Unlock()
	return nil
}

// wakeAnswer is the endpoint's JSON answer.
type wakeAnswer struct {
	State      string   `json:"state"`
	Dials      []string `json:"dials,omitempty"`
	Gen        uint64   `json:"gen,omitempty"`
	RetryAfter int      `json:"retryAfter,omitempty"`
}

// Serve answers the edge's wake requests on addr (loopback only) until
// ctx ends.
func (c *Controller) Serve(ctx context.Context, addr netip.AddrPort) error {
	if !addr.Addr().IsLoopback() || addr.Port() == 0 {
		return errors.New("hibernation: the wake endpoint must listen on a loopback ip:port")
	}
	var lc net.ListenConfig
	l, err := lc.Listen(ctx, "tcp", addr.String())
	if err != nil {
		return err
	}
	srv := &http.Server{
		Handler: c.Handler(), ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second,
		WriteTimeout: LongPoll + 10*time.Second, IdleTimeout: time.Minute, MaxHeaderBytes: 8 << 10,
	}
	go func() {
		<-ctx.Done()
		sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Second)
		defer cancel()
		_ = srv.Shutdown(sctx)
	}()
	if err := srv.Serve(l); err != nil && !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

// Handler is the wake endpoint: POST /wake/v1/routes/{routeId}?wait=0|1.
func (c *Controller) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("POST /wake/v1/routes/{route}", c.serveWake)
	return mux
}

func writeJSON(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(v)
}

func (c *Controller) serveWake(w http.ResponseWriter, r *http.Request) {
	c.mu.Lock()
	tok := c.token
	c.mu.Unlock()
	got, ok := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	if len(tok) == 0 || !ok || subtle.ConstantTimeCompare([]byte(got), tok) != 1 {
		writeJSON(w, http.StatusUnauthorized, map[string]string{"error": "unauthorized"})
		return
	}
	if !c.limiter.allow(c.o.Now()) {
		writeJSON(w, http.StatusTooManyRequests, map[string]string{"error": "too many wake requests"})
		return
	}
	id := state.RouteID(r.PathValue("route"))
	if id.Validate() != nil {
		writeJSON(w, http.StatusNotFound, map[string]string{"error": "unknown route"})
		return
	}
	wait := r.URL.Query().Get("wait") == "1"
	ctx, cancel := context.WithTimeout(r.Context(), LongPoll)
	defer cancel()
	ans, found := c.wakeRoute(ctx, id, wait)
	if !found {
		writeJSON(w, http.StatusNotFound, map[string]string{"error": "unknown route"})
		return
	}
	writeJSON(w, http.StatusOK, ans)
}

// wakeRoute asks a route's group awake and, with wait, long-polls until
// the route is.
func (c *Controller) wakeRoute(ctx context.Context, id state.RouteID, wait bool) (wakeAnswer, bool) {
	asked := false
	for {
		c.mu.Lock()
		r := c.routes[id]
		if r == nil {
			c.mu.Unlock()
			return wakeAnswer{}, false
		}
		g := c.groups[r.key]
		if g == nil {
			c.mu.Unlock()
			return wakeAnswer{}, false
		}
		c.tableLocked()
		if st := c.table[id]; st.State == caddy.WakeAwake {
			ans := wakeAnswer{State: caddy.WakeAwake, Dials: st.Dials, Gen: c.gen}
			c.mu.Unlock()
			return ans, true
		}
		if !asked {
			asked = true
			if ref := c.requestWakeLocked(g, state.TriggerRequest, state.MaxHibernationStage, false); ref != nil { //nolint:contextcheck // transitions run on the controller's own long-lived context
				c.mu.Unlock()
				return wakeAnswer{State: "refused", RetryAfter: int(RefusedRetry / time.Second)}, true
			}
		}
		ch, gen := c.changed, c.gen
		c.mu.Unlock()
		if !wait {
			return wakeAnswer{State: "waking", Gen: gen}, true
		}
		select {
		case <-ctx.Done():
			return wakeAnswer{State: "waking", Gen: gen}, true
		case <-ch:
		}
	}
}

// limiter is a token bucket over all routes: 50 calls a second, burst 100.
type limiter struct {
	mu     sync.Mutex
	tokens float64
	last   time.Time
}

const (
	wakeRate  = 50
	wakeBurst = 100
)

func (l *limiter) allow(now time.Time) bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.last.IsZero() {
		l.tokens = wakeBurst
	} else {
		l.tokens = min(wakeBurst, l.tokens+now.Sub(l.last).Seconds()*wakeRate)
	}
	l.last = now
	if l.tokens < 1 {
		return false
	}
	l.tokens--
	return true
}
