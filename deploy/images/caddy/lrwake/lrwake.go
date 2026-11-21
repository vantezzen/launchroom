// Package lrwake is launchroom's hibernation module for the edge Caddy
// (docs/24 §6): the handler http.handlers.lr_wake holds requests for a
// hibernating service and asks launchroomd on loopback to wake it (or shows
// browsers a waking-up page), the upstream source
// http.reverse_proxy.upstreams.lr_wake gives the proxy the route's current
// dials, and admin.api.lr_wake lets launchroomd push the edge table and read
// the activity counters. No request data ever leaves Caddy.
package lrwake

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

func init() {
	caddy.RegisterModule(new(Handler))
	caddy.RegisterModule(new(Upstreams))
	caddy.RegisterModule(Admin{})
}

// StatusPath answers the wake screen's polling (docs/24 §6.4 step 1).
const StatusPath = "/.well-known/launchroom/wake"

// Caddy vars for the request trace (docs/23, docs/24 §6.4).
const (
	varOrigin = "lr_origin"
	varWake   = "lr_wake"
	varWakeMs = "lr_wake_ms"
	// originHibernating marks an answer this module made itself.
	originHibernating = "hibernating"
)

// Wake outcomes (trace tag 0x12).
const (
	outcomeWoke    = 1
	outcomeScreen  = 2
	outcomeRefused = 3
	outcomeTimeout = 4
	outcomeHealth  = 5
)

// Timings of the wake loop; variables for the tests.
var (
	// loopLinger: a wake loop without waiters keeps going this long, so a
	// wake screen's polling still sees the app come up.
	loopLinger   = 150 * time.Second
	retryDown    = time.Second            // launchroomd unreachable or erroring
	retryRefused = 2 * time.Second        // memory refused, requests still held
	retryLimited = 250 * time.Millisecond // 429
	retryWaking  = 100 * time.Millisecond // a "waking" answer that came back early
	callTimeout  = 30 * time.Second
)

// secretsDir is launchroomd's secrets directory in the Caddy container;
// the token file must be directly inside it. A variable for the tests.
var secretsDir = "/data/launchroom/secrets"

var reRoute = regexp.MustCompile(`^rt_[0-9A-HJKMNP-TV-Z]{26}$`)

func validRoute(s string) bool { return reRoute.MatchString(s) }

// Handler is http.handlers.lr_wake, rendered by launchroomd into the
// subroute of every route of a hibernation group, right before the proxy.
type Handler struct {
	// Route is the route's id (rt_…).
	Route string `json:"route"`
	// WakeScreen shows browser navigations the waking-up page.
	WakeScreen bool `json:"wake_screen,omitempty"`
	// HealthPath answers "ok" while the route isn't awake (never wakes).
	HealthPath string `json:"health_path,omitempty"`
	// WakeURL is launchroomd's wake endpoint, http://<loopback ip>:<port>.
	WakeURL string `json:"wake_url"`
	// TokenFile holds the endpoint's bearer token; read once.
	TokenFile string `json:"token_file"`
	// Hold is the longest a request waits (default 30s).
	Hold caddy.Duration `json:"hold,omitempty"`
	// ScreenAfter is how long a browser navigation waits before it gets
	// the wake screen (default 1s).
	ScreenAfter caddy.Duration `json:"screen_after,omitempty"`

	token  string
	client *http.Client
}

// CaddyModule returns the Caddy module information.
func (*Handler) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "http.handlers.lr_wake", New: func() caddy.Module { return new(Handler) }}
}

// Provision checks the config and reads the token.
func (h *Handler) Provision(caddy.Context) error {
	if !validRoute(h.Route) {
		return errors.New("lr_wake: route is not a route id")
	}
	if p := h.HealthPath; p != "" && (!strings.HasPrefix(p, "/") || strings.ContainsAny(p, "?#") || len(p) > 256) {
		return errors.New("lr_wake: health_path must be a path")
	}
	if err := checkWakeURL(h.WakeURL); err != nil {
		return err
	}
	if h.Hold == 0 {
		h.Hold = caddy.Duration(30 * time.Second)
	}
	if d := time.Duration(h.Hold); d < time.Second || d > 120*time.Second {
		return errors.New("lr_wake: hold must be between 1s and 120s")
	}
	if h.ScreenAfter == 0 {
		h.ScreenAfter = caddy.Duration(time.Second)
	}
	if d := time.Duration(h.ScreenAfter); d < 0 || d > 10*time.Second {
		return errors.New("lr_wake: screen_after must be between 0s and 10s")
	}
	tok, err := readToken(h.TokenFile)
	if err != nil {
		return err
	}
	h.token = tok
	h.client = &http.Client{
		Timeout:   callTimeout,
		Transport: &http.Transport{Proxy: nil, DisableCompression: true, MaxIdleConnsPerHost: 4},
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
	return nil
}

func checkWakeURL(raw string) error {
	u, err := url.Parse(raw)
	bad := errors.New("lr_wake: wake_url must be http://<loopback ip>:<port>")
	if err != nil || u.Scheme != "http" || u.User != nil || (u.Path != "" && u.Path != "/") || u.RawQuery != "" || u.Fragment != "" {
		return bad
	}
	ap, err := netip.ParseAddrPort(u.Host)
	if err != nil || !ap.Addr().IsLoopback() || ap.Port() == 0 {
		return bad
	}
	return nil
}

// readToken reads the token file, which must be directly in secretsDir.
// Errors never quote the file's content.
func readToken(path string) (string, error) {
	if path == "" || !filepath.IsAbs(path) || filepath.Clean(path) != path || filepath.Dir(path) != secretsDir {
		return "", errors.New("lr_wake: token_file must be a file in " + secretsDir)
	}
	data, err := os.ReadFile(path) //nolint:gosec // checked to be in the secrets directory
	if err != nil {
		return "", errors.New("lr_wake: can't read token_file")
	}
	tok := strings.TrimSpace(string(data))
	clear(data)
	if tok == "" || strings.ContainsAny(tok, " \t\r\n") || len(tok) > 512 {
		return "", errors.New("lr_wake: token_file must hold one token")
	}
	return tok, nil
}

// ServeHTTP is docs/24 §6.4: status path, awake, health path, wake, wake
// screen, hold.
func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request, next caddyhttp.Handler) error {
	now := time.Now()
	if r.Method == http.MethodGet && r.URL.Path == StatusPath {
		_, status, _ := table.snapshot(h.Route, now)
		caddyhttp.SetVar(r.Context(), varOrigin, originHibernating)
		return writeJSON(w, http.StatusOK, map[string]string{"state": status})
	}
	if h.HealthPath != "" && r.URL.Path == h.HealthPath && (r.Method == http.MethodGet || r.Method == http.MethodHead) {
		if awake, _, _ := table.snapshot(h.Route, now); awake {
			return next.ServeHTTP(w, r) // the app answers; never counts
		}
		h.setVars(r, outcomeHealth, 0, true)
		noStore(w)
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		w.WriteHeader(http.StatusOK)
		if r.Method != http.MethodHead {
			_, _ = io.WriteString(w, "ok\n")
		}
		return nil
	}
	if table.admit(h.Route, now) {
		defer func() { table.done(h.Route, time.Now()) }()
		return next.ServeHTTP(w, r)
	}

	if !table.enterWait(h.Route, now) {
		h.setVars(r, outcomeTimeout, 0, true)
		writeStarting(w, r)
		return nil
	}
	defer func() { table.done(h.Route, time.Now()) }()
	waiting := true
	stopWaiting := func() {
		if waiting {
			waiting = false
			table.stopWaiting(h.Route)
		}
	}
	defer stopWaiting()
	// The wake goes on after this request ends (the wake screen's polling
	// watches it), so it keeps none of the request's cancellation.
	h.startWake(context.WithoutCancel(r.Context()))

	screen := h.WakeScreen && browserNavigation(r)
	limit := time.Duration(h.Hold)
	if screen {
		limit = time.Duration(h.ScreenAfter)
	}
	res := h.wait(r.Context(), now, limit)
	stopWaiting()
	ms := time.Since(now).Milliseconds()
	switch {
	case res == waitGone:
		return nil // the client left
	case res == waitAwake:
		h.setVars(r, outcomeWoke, ms, false)
		return next.ServeHTTP(w, r)
	case res == waitRefused:
		h.setVars(r, outcomeRefused, ms, true)
		writeRefused(w, r)
	case screen:
		h.setVars(r, outcomeScreen, ms, true)
		writeWakeScreen(w, r, false)
	default:
		h.setVars(r, outcomeTimeout, ms, true)
		writeStarting(w, r)
	}
	return nil
}

func (h *Handler) setVars(r *http.Request, outcome int, ms int64, edge bool) {
	if edge {
		caddyhttp.SetVar(r.Context(), varOrigin, originHibernating)
	}
	caddyhttp.SetVar(r.Context(), varWake, strconv.Itoa(outcome))
	caddyhttp.SetVar(r.Context(), varWakeMs, strconv.FormatInt(max(ms, 0), 10))
}

type waitResult int

const (
	waitAwake waitResult = iota
	waitRefused
	waitTimeout
	waitGone
)

// wait waits up to limit for the route to be awake. At the end a refusal
// still in force is waitRefused.
func (h *Handler) wait(ctx context.Context, start time.Time, limit time.Duration) waitResult {
	timer := time.NewTimer(time.Until(start.Add(limit)))
	defer timer.Stop()
	for {
		awake, _, changed := table.snapshot(h.Route, time.Now())
		if awake {
			return waitAwake
		}
		select {
		case <-changed:
		case <-ctx.Done():
			return waitGone
		case <-timer.C:
			awake, status, _ := table.snapshot(h.Route, time.Now())
			switch {
			case awake:
				return waitAwake
			case status == "refused":
				return waitRefused
			}
			return waitTimeout
		}
	}
}

// startWake runs the route's wake loop unless one runs already (one wake
// per route, not tied to any request).
func (h *Handler) startWake(ctx context.Context) {
	if !table.startLoop(h.Route) {
		return
	}
	go h.wakeLoop(ctx)
}

// wakeAnswer is launchroomd's answer (docs/24 §6.2).
type wakeAnswer struct {
	State      string   `json:"state"`
	Dials      []string `json:"dials"`
	Gen        uint64   `json:"gen"`
	RetryAfter int      `json:"retryAfter"`
}

func (h *Handler) wakeLoop(ctx context.Context) {
	defer table.endLoop(h.Route)
	begin := time.Now()
	for {
		awake, waiters := table.loopState(h.Route)
		if awake || (waiters == 0 && time.Since(begin) >= loopLinger) {
			return
		}
		called := time.Now()
		ans, status, err := h.call(ctx)
		var pause time.Duration
		switch {
		case err != nil || status >= 500 || status == http.StatusUnauthorized || status == http.StatusNotFound:
			pause = retryDown
		case status == http.StatusTooManyRequests:
			pause = retryLimited
		case status != http.StatusOK:
			pause = retryDown
		case ans.State == "awake" && validDials(ans.Dials):
			if table.woke(h.Route, ans.Gen, ans.Dials) {
				return
			}
			pause = retryLimited // a newer table is in place; its update follows
		case ans.State == "refused":
			ra := time.Duration(min(max(ans.RetryAfter, 1), 3600)) * time.Second
			table.refused(h.Route, time.Now().Add(ra))
			pause = retryRefused
		default: // waking
			pause = max(retryWaking-time.Since(called), 0)
		}
		if pause > 0 {
			time.Sleep(pause)
		}
	}
}

func validDials(ds []string) bool {
	if len(ds) == 0 || len(ds) > maxDialsPerRoute {
		return false
	}
	for _, d := range ds {
		if !validDial(d) {
			return false
		}
	}
	return true
}

// call asks launchroomd to wake the route and waits for it (wait=1).
func (h *Handler) call(ctx context.Context) (wakeAnswer, int, error) {
	u := strings.TrimSuffix(h.WakeURL, "/") + "/wake/v1/routes/" + h.Route + "?wait=1"
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, u, nil)
	if err != nil {
		return wakeAnswer{}, 0, err
	}
	req.Header.Set("Authorization", "Bearer "+h.token)
	resp, err := h.client.Do(req)
	if err != nil {
		return wakeAnswer{}, 0, err
	}
	defer func() { _ = resp.Body.Close() }()
	var a wakeAnswer
	if resp.StatusCode == http.StatusOK {
		if err := json.NewDecoder(io.LimitReader(resp.Body, 64<<10)).Decode(&a); err != nil {
			return wakeAnswer{}, 0, fmt.Errorf("lr_wake: wake answer: %w", err)
		}
	} else {
		_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, 64<<10))
	}
	return a, resp.StatusCode, nil
}

// Interface guards.
var (
	_ caddy.Provisioner           = (*Handler)(nil)
	_ caddyhttp.MiddlewareHandler = (*Handler)(nil)
	_ caddy.AdminRouter           = Admin{}
)
