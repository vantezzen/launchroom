package caddy

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/netip"
	"net/url"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Hibernation at the edge (docs/24 §6): launchroom-caddy carries the module
// deploy/images/caddy/lrwake. A route of a hibernation group gets the
// lr_wake handler right before the proxy, and the proxy takes its dials
// from the module's edge table (dynamic upstreams), which launchroomd
// fills through the admin API. Wakes and IP changes never change the
// config.

// LabelWake is the image label of launchroom-caddy builds with the wake
// module (deploy/images/caddy).
const LabelWake = "io.vantezzen.launchroom.wake"

// WakeSupported reads the wake module label of a Caddy container (value
// exactly "1"; image labels are merged into container labels, and the
// image is digest-pinned, docs/09 R31).
func WakeSupported(labels map[string]string) bool {
	return labels[LabelWake] == "1"
}

// WakeTokenFile is the container path of the wake endpoint's bearer token
// (docs/24 §6.2): the module reads it once and only accepts files directly
// in SecretsDir.
const WakeTokenFile = SecretsDir + "/wake-token"

// wakeModule is the name of the handler and of the upstream source.
const wakeModule = "lr_wake"

// Defaults of the handler (docs/24 §6.1).
const (
	wakeHold        = "30s"
	wakeScreenAfter = "1s"
)

// WakeOptions turn the lr_wake handler on: set only while the running Caddy
// carries the module and launchroomd's hibernation is on.
type WakeOptions struct {
	// URL is launchroomd's wake endpoint, http://<loopback ip:port>.
	URL string
}

// RouteWake marks a route of a hibernation group.
type RouteWake struct {
	// Screen serves browser navigations the wake screen (mode wake_screen).
	Screen bool
	// HealthPath is the members' HTTP health check path when it isn't "/":
	// the module answers it with "ok" while the group isn't awake.
	HealthPath string
}

// checkWakeURL accepts only http://<loopback ip>:<port> without a path.
func checkWakeURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || u.Scheme != "http" || u.User != nil || (u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.Fragment != "" {
		return errors.New("caddy: the wake URL must be http://<loopback ip:port>")
	}
	ap, err := netip.ParseAddrPort(u.Host)
	if err != nil || !ap.Addr().IsLoopback() || ap.Port() == 0 {
		return errors.New("caddy: the wake URL must be http://<loopback ip:port>")
	}
	return nil
}

// wakeRoute is the route's wake marker when the handler is rendered (nil:
// an ordinary route).
func (o Options) wakeRoute(r Route) *RouteWake {
	if o.Wake == nil || r.Wake == nil || r.Spec.ID.Validate() != nil {
		return nil
	}
	return r.Wake
}

// handler is the lr_wake handler of a group route.
func (w *RouteWake) handler(o *WakeOptions, id state.RouteID) obj {
	h := obj{
		"handler":      wakeModule,
		"route":        string(id),
		"wake_url":     o.URL,
		"token_file":   WakeTokenFile,
		"hold":         wakeHold,
		"screen_after": wakeScreenAfter,
	}
	if w.Screen {
		h["wake_screen"] = true
	}
	if p := w.HealthPath; p != "" && p != "/" && state.HTTPPath(p).Validate() == nil && !strings.ContainsAny(p, "?#") {
		h["health_path"] = p
	}
	return h
}

// WakeRoutes are the routes the Manager renders with lr_wake. Wake
// receives the result of every config load.
type WakeRoutes interface {
	// Routes are the group routes of the current NodeState (nil: none,
	// or hibernation is off on this server).
	Routes() map[state.RouteID]RouteWake
	// Token is the wake endpoint's bearer token (copied into Caddy's
	// secrets dir with the other ingress files).
	Token() []byte
}

// WakeTable is the edge table launchroomd pushes to the module (PUT
// /launchroom/wake/state, docs/24 §6.3).
type WakeTable struct {
	Gen    uint64                           `json:"gen"`
	Routes map[state.RouteID]WakeRouteState `json:"routes"`
}

// WakeRouteState is one route of the edge table.
type WakeRouteState struct {
	// State is "awake" (with dials) or "asleep".
	State string   `json:"state"`
	Dials []string `json:"dials,omitempty"`
}

// Edge table states.
const (
	WakeAwake  = "awake"
	WakeAsleep = "asleep"
)

// WakeActivity is the module's activity per route (GET
// /launchroom/wake/activity, docs/24 §7.2).
type WakeActivity struct {
	// Gen is the generation of the module's table (0 after a Caddy restart).
	Gen    uint64                              `json:"gen"`
	Routes map[state.RouteID]WakeRouteActivity `json:"routes"`
}

// WakeRouteActivity is one route's counters.
type WakeRouteActivity struct {
	InFlight     int        `json:"inFlight"`
	LastActivity *time.Time `json:"lastActivity,omitempty"`
	Requests     uint64     `json:"requests"`
}

// PutWakeState replaces the module's edge table.
func (a *AdminClient) PutWakeState(ctx context.Context, t WakeTable) error {
	body, err := json.Marshal(t)
	if err != nil {
		return fmt.Errorf("caddy admin: encode wake table: %w", err)
	}
	return a.do(ctx, http.MethodPut, "/launchroom/wake/state", body, false)
}

// WakeActivity reads the module's activity counters.
func (a *AdminClient) WakeActivity(ctx context.Context) (WakeActivity, error) {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, a.base+"/launchroom/wake/activity", http.NoBody)
	if err != nil {
		return WakeActivity{}, fmt.Errorf("caddy admin: %w", err)
	}
	resp, err := a.http.Do(req)
	if err != nil {
		return WakeActivity{}, fmt.Errorf("caddy admin: GET wake activity: %w", err)
	}
	defer func() { _ = resp.Body.Close() }()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return WakeActivity{}, fmt.Errorf("caddy admin: GET wake activity: %w", err)
	}
	if resp.StatusCode != http.StatusOK {
		return WakeActivity{}, &AdminStatusError{Method: http.MethodGet, Path: "/launchroom/wake/activity", Status: resp.StatusCode, Body: sanitize(raw[:min(len(raw), 512)])}
	}
	var out WakeActivity
	dec := json.NewDecoder(bytes.NewReader(raw))
	if err := dec.Decode(&out); err != nil {
		return WakeActivity{}, fmt.Errorf("caddy admin: wake activity: %w", err)
	}
	return out, nil
}
