package lrwake

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

func TestMain(m *testing.M) {
	retryDown = 20 * time.Millisecond
	retryRefused = 20 * time.Millisecond
	retryLimited = 10 * time.Millisecond
	retryWaking = 10 * time.Millisecond
	loopLinger = 200 * time.Millisecond
	os.Exit(m.Run())
}

var routeSeq atomic.Int64

// newRoute is a fresh route id, so tests never share table entries.
func newRoute() string {
	return fmt.Sprintf("rt_%026d", routeSeq.Add(1))
}

const testToken = "dG9rZW4tZm9yLXRlc3Rz"

func useSecrets(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	old := secretsDir
	secretsDir = dir
	t.Cleanup(func() { secretsDir = old })
	f := filepath.Join(dir, "wake-token")
	if err := os.WriteFile(f, []byte(testToken+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	return f
}

// fakeD is launchroomd's wake endpoint.
type fakeD struct {
	srv   *httptest.Server
	calls atomic.Int64
	// answer is called per wake call.
	answer func(n int64, w http.ResponseWriter)
}

func newFakeD(t *testing.T, answer func(n int64, w http.ResponseWriter)) *fakeD {
	t.Helper()
	f := &fakeD{answer: answer}
	f.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost || r.Header.Get("Authorization") != "Bearer "+testToken ||
			!strings.HasPrefix(r.URL.Path, "/wake/v1/routes/rt_") || r.URL.Query().Get("wait") != "1" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		f.answer(f.calls.Add(1), w)
	}))
	t.Cleanup(f.srv.Close)
	return f
}

func answerJSON(w http.ResponseWriter, v any) {
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(v)
}

func awakeAnswer(gen uint64) func(int64, http.ResponseWriter) {
	return func(_ int64, w http.ResponseWriter) {
		answerJSON(w, map[string]any{"state": "awake", "dials": []string{"10.231.4.7:3000"}, "gen": gen})
	}
}

func newHandler(t *testing.T, route, wakeURL string, mod func(*Handler)) *Handler {
	t.Helper()
	h := &Handler{Route: route, WakeURL: wakeURL, TokenFile: useSecrets(t), Hold: caddy.Duration(time.Second), ScreenAfter: caddy.Duration(100 * time.Millisecond)}
	if mod != nil {
		mod(h)
	}
	if err := h.Provision(caddy.Context{}); err != nil {
		t.Fatal(err)
	}
	return h
}

// result is a served request with the vars it set.
type result struct {
	code int
	hdr  http.Header
	body string
	vars map[string]any
}

var appHandler = caddyhttp.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) error {
	w.WriteHeader(http.StatusOK)
	_, _ = io.WriteString(w, "app")
	return nil
})

func serve(t *testing.T, h *Handler, r *http.Request, next caddyhttp.Handler) result {
	t.Helper()
	if next == nil {
		next = appHandler
	}
	vars := map[string]any{}
	r = r.WithContext(context.WithValue(r.Context(), caddyhttp.VarsCtxKey, vars))
	rec := httptest.NewRecorder()
	if err := h.ServeHTTP(rec, r, next); err != nil {
		t.Errorf("ServeHTTP: %v", err)
	}
	return result{rec.Code, rec.Header(), rec.Body.String(), vars}
}

func get(path string, hdr map[string]string) *http.Request {
	r := httptest.NewRequestWithContext(context.Background(), http.MethodGet, "https://app.example.com"+path, nil)
	for k, v := range hdr {
		r.Header.Set(k, v)
	}
	return r
}

var browser = map[string]string{
	"Accept":         "text/html,application/xhtml+xml",
	"User-Agent":     "Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15",
	"Sec-Fetch-Mode": "navigate",
	"Sec-Fetch-Dest": "document",
}

func setTable(t *testing.T, routes map[string]tableRoute) {
	t.Helper()
	if !table.replace(table.activity().Gen+1, routes) {
		t.Fatal("table replace refused")
	}
}

func activityOf(route string) activityRoute { return table.activity().Routes[route] }

func TestBrowserNavigation(t *testing.T) {
	const ua = "Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0"
	cases := []struct {
		name   string
		method string
		hdr    map[string]string
		want   bool
	}{
		{"fetch metadata navigation", "GET", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "document", "User-Agent": ua}, true},
		{"no fetch metadata, html and Mozilla", "GET", map[string]string{"Accept": "text/html", "User-Agent": ua}, true},
		{"POST", "POST", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "document", "User-Agent": ua}, false},
		{"fetch from a page", "GET", map[string]string{"Sec-Fetch-Mode": "cors", "Sec-Fetch-Dest": "empty", "Accept": "text/html", "User-Agent": ua}, false},
		{"iframe", "GET", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "iframe", "User-Agent": ua}, false},
		{"other fetch header only", "GET", map[string]string{"Sec-Fetch-Site": "none", "Accept": "text/html", "User-Agent": ua}, false},
		{"no html accept", "GET", map[string]string{"Accept": "*/*", "User-Agent": ua}, false},
		{"not Mozilla", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Lynx/2.9"}, false},
		{"prefetch", "GET", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "document", "Sec-Purpose": "prefetch", "User-Agent": ua}, false},
		{"prerender purpose", "GET", map[string]string{"Accept": "text/html", "Purpose": "prerender", "User-Agent": ua}, false},
		{"upgrade", "GET", map[string]string{"Accept": "text/html", "Upgrade": "websocket", "User-Agent": ua}, false},
		{"range", "GET", map[string]string{"Accept": "text/html", "Range": "bytes=0-1", "User-Agent": ua}, false},
		{"googlebot", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Mozilla/5.0 (compatible; Googlebot/2.1)"}, false},
		{"headless chrome", "GET", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "document", "User-Agent": "Mozilla/5.0 HeadlessChrome/140"}, false},
		{"uptime monitor", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Mozilla/5.0 (compatible; UptimeRobot/2.0; http://www.uptimerobot.com/) Monitor"}, false},
		{"link preview", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Mozilla/5.0 facebookexternalhit/1.1"}, false},
		{"curl", "GET", map[string]string{"Accept": "text/html", "User-Agent": "curl/8.9"}, false},
		{"go client", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Go-http-client/1.1"}, false},
		{"java", "GET", map[string]string{"Accept": "text/html", "User-Agent": "Mozilla/5.0 Java/21"}, false},
		{"lighthouse", "GET", map[string]string{"Sec-Fetch-Mode": "navigate", "Sec-Fetch-Dest": "document", "User-Agent": "Mozilla/5.0 Chrome-Lighthouse"}, false},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			r := httptest.NewRequestWithContext(context.Background(), c.method, "https://x.example.com/", nil)
			for k, v := range c.hdr {
				r.Header.Set(k, v)
			}
			if got := browserNavigation(r); got != c.want {
				t.Errorf("browserNavigation = %v, want %v", got, c.want)
			}
		})
	}
}

func TestProvision(t *testing.T) {
	tok := useSecrets(t)
	ok := Handler{Route: newRoute(), WakeURL: "http://127.0.0.1:2024", TokenFile: tok}
	if err := ok.Provision(caddy.Context{}); err != nil {
		t.Fatal(err)
	}
	if ok.token != testToken || time.Duration(ok.Hold) != 30*time.Second || time.Duration(ok.ScreenAfter) != time.Second {
		t.Fatalf("defaults: %+v", ok)
	}
	empty := filepath.Join(filepath.Dir(tok), "empty")
	_ = os.WriteFile(empty, []byte(" \n"), 0o600)
	bad := []func(*Handler){
		func(h *Handler) { h.Route = "rt_short" },
		func(h *Handler) { h.WakeURL = "http://10.0.0.1:2024" },
		func(h *Handler) { h.WakeURL = "https://127.0.0.1:2024" },
		func(h *Handler) { h.WakeURL = "http://127.0.0.1:2024/x" },
		func(h *Handler) { h.WakeURL = "http://localhost:2024" },
		func(h *Handler) { h.WakeURL = "http://127.0.0.1" },
		func(h *Handler) { h.TokenFile = "/etc/passwd" },
		func(h *Handler) { h.TokenFile = filepath.Dir(tok) + "/../wake-token" },
		func(h *Handler) { h.TokenFile = filepath.Join(filepath.Dir(tok), "missing") },
		func(h *Handler) { h.TokenFile = empty },
		func(h *Handler) { h.HealthPath = "up" },
		func(h *Handler) { h.HealthPath = "/up?x=1" },
		func(h *Handler) { h.Hold = caddy.Duration(500 * time.Millisecond) },
		func(h *Handler) { h.Hold = caddy.Duration(3 * time.Minute) },
		func(h *Handler) { h.ScreenAfter = caddy.Duration(11 * time.Second) },
	}
	for i, mod := range bad {
		h := Handler{Route: newRoute(), WakeURL: "http://127.0.0.1:2024", TokenFile: tok}
		mod(&h)
		if err := h.Provision(caddy.Context{}); err == nil {
			t.Errorf("case %d: provisioned", i)
		} else if strings.Contains(err.Error(), testToken) {
			t.Errorf("case %d: error quotes the token", i)
		}
	}
}

func TestAwakeCountsInFlight(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.5:3000"}}})
	d := newFakeD(t, awakeAnswer(1))
	h := newHandler(t, route, d.srv.URL, nil)
	release := make(chan struct{})
	entered := make(chan struct{}, 10)
	block := caddyhttp.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) error {
		entered <- struct{}{}
		<-release
		w.WriteHeader(http.StatusOK)
		return nil
	})
	var wg sync.WaitGroup
	for range 10 {
		wg.Go(func() { serve(t, h, get("/", nil), block) })
	}
	for range 10 {
		<-entered
	}
	a := activityOf(route)
	if a.InFlight != 10 || a.Requests != 10 || a.LastActivity == nil {
		t.Fatalf("activity while in flight: %+v", a)
	}
	// State switches while requests run never lose a count.
	var sw sync.WaitGroup
	for i := range 20 {
		sw.Go(func() {
			st := tableRoute{State: stateAsleep}
			if i%2 == 0 {
				st = tableRoute{State: stateAwake, Dials: []string{"10.0.0.5:3000"}}
			}
			table.replace(table.activity().Gen+1, map[string]tableRoute{route: st})
		})
	}
	sw.Wait()
	close(release)
	wg.Wait()
	if a := activityOf(route); a.InFlight != 0 || a.Requests != 10 {
		t.Fatalf("activity after: %+v", a)
	}
	if d.calls.Load() != 0 {
		t.Fatalf("an awake route called launchroomd")
	}
}

func TestCoalescedWake(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) {
		time.Sleep(150 * time.Millisecond)
		awakeAnswer(table.activity().Gen+1)(0, w)
	})
	h := newHandler(t, route, d.srv.URL, func(h *Handler) { h.Hold = caddy.Duration(5 * time.Second) })
	var wg sync.WaitGroup
	results := make([]result, 30)
	for i := range results {
		wg.Go(func() { results[i] = serve(t, h, get("/api/x", map[string]string{"Accept": "application/json"}), nil) })
	}
	wg.Wait()
	for i, r := range results {
		if r.code != 200 || r.body != "app" || r.vars[varWake] != "1" || r.vars[varOrigin] != nil {
			t.Fatalf("request %d: %d %q vars %v", i, r.code, r.body, r.vars)
		}
	}
	if n := d.calls.Load(); n != 1 {
		t.Fatalf("wake calls = %d, want 1", n)
	}
	if got := table.dials(route); len(got) != 1 || got[0] != "10.231.4.7:3000" {
		t.Fatalf("dials %v", got)
	}
	if a := activityOf(route); a.InFlight != 0 || a.Requests != 30 {
		t.Fatalf("activity %+v", a)
	}
}

func TestPutReleasesWaiters(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) { answerJSON(w, map[string]any{"state": "waking", "gen": 1}) })
	h := newHandler(t, route, d.srv.URL, func(h *Handler) { h.Hold = caddy.Duration(5 * time.Second) })
	go func() {
		time.Sleep(100 * time.Millisecond)
		setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.9:80"}}})
	}()
	start := time.Now()
	r := serve(t, h, get("/", nil), nil)
	if r.code != 200 || time.Since(start) > 2*time.Second {
		t.Fatalf("%d after %s", r.code, time.Since(start))
	}
}

func TestCaps(t *testing.T) {
	old := maxWaitersPerRoute
	maxWaitersPerRoute = 2
	t.Cleanup(func() { maxWaitersPerRoute = old })
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	release := make(chan struct{})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) {
		<-release
		awakeAnswer(table.activity().Gen+1)(0, w)
	})
	h := newHandler(t, route, d.srv.URL, func(h *Handler) { h.Hold = caddy.Duration(5 * time.Second) })
	var wg sync.WaitGroup
	for range 2 {
		wg.Go(func() {
			if r := serve(t, h, get("/", nil), nil); r.code != 200 {
				t.Errorf("held request: %d", r.code)
			}
		})
	}
	deadline := time.Now().Add(2 * time.Second)
	for {
		table.mu.Lock()
		n := table.get(route).waiters
		table.mu.Unlock()
		if n == 2 || time.Now().After(deadline) {
			break
		}
		time.Sleep(5 * time.Millisecond)
	}
	r := serve(t, h, get("/", nil), nil)
	if r.code != 503 || r.hdr.Get("Retry-After") != "5" || r.body != plainStarting || r.vars[varOrigin] != originHibernating {
		t.Fatalf("over the cap: %d %q %v", r.code, r.body, r.hdr)
	}
	close(release)
	wg.Wait()
}

func TestHoldTimeout(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) { answerJSON(w, map[string]any{"state": "waking", "gen": 1}) })
	h := newHandler(t, route, d.srv.URL, nil)
	var wg sync.WaitGroup
	var plain, page result
	wg.Go(func() { plain = serve(t, h, get("/", map[string]string{"User-Agent": "curl/8"}), nil) })
	wg.Go(func() { page = serve(t, h, get("/", map[string]string{"Accept": "text/html"}), nil) })
	wg.Wait()
	if plain.code != 503 || plain.body != plainStarting || plain.hdr.Get("Retry-After") != "5" || plain.hdr.Get("Cache-Control") != "no-store" {
		t.Fatalf("plain: %d %q", plain.code, plain.body)
	}
	if page.code != 503 || !strings.Contains(page.body, "This app is starting") || !strings.Contains(page.body, "app.example.com") ||
		!strings.Contains(page.body, `http-equiv="refresh" content="5"`) {
		t.Fatalf("page: %d %q", page.code, page.body)
	}
	if plain.vars[varWake] != "4" || plain.vars[varOrigin] != originHibernating {
		t.Fatalf("vars %v", plain.vars)
	}
	if ms, _ := strconv.Atoi(plain.vars[varWakeMs].(string)); ms < 900 {
		t.Fatalf("ms %d", ms)
	}
}

func TestRefused(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) {
		answerJSON(w, map[string]any{"state": "refused", "retryAfter": 30})
	})
	h := newHandler(t, route, d.srv.URL, nil)
	r := serve(t, h, get("/", map[string]string{"User-Agent": "curl/8"}), nil)
	if r.code != 503 || r.body != plainRefused || r.hdr.Get("Retry-After") != "30" || r.vars[varWake] != "3" {
		t.Fatalf("refused: %d %q %v", r.code, r.body, r.vars)
	}
	if d.calls.Load() < 2 {
		t.Fatalf("the refusal was not checked again while held: %d calls", d.calls.Load())
	}
	st := serve(t, h, get(StatusPath, nil), nil)
	if st.body != `{"state":"refused"}` {
		t.Fatalf("status %q", st.body)
	}
	b := serve(t, h, get("/", browser), nil)
	if b.code != 503 || !strings.Contains(b.body, "This app can't start right now") || b.hdr.Get("Content-Security-Policy") != wakeCSP {
		t.Fatalf("browser refused: %d %q", b.code, b.body)
	}
}

func TestLaunchroomdDown(t *testing.T) {
	l, err := (&net.ListenConfig{}).Listen(context.Background(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := l.Addr().String()
	_ = l.Close()
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	h := newHandler(t, route, "http://"+addr, nil)
	start := time.Now()
	r := serve(t, h, get("/", nil), nil)
	if r.code != 503 || r.body != plainStarting || time.Since(start) < time.Second {
		t.Fatalf("%d %q after %s", r.code, r.body, time.Since(start))
	}
}

func TestHealthPath(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, awakeAnswer(1))
	h := newHandler(t, route, d.srv.URL, func(h *Handler) { h.HealthPath = "/up" })
	r := serve(t, h, get("/up", nil), nil)
	if r.code != 200 || r.body != "ok\n" || r.hdr.Get("Cache-Control") != "no-store" || r.vars[varWake] != "5" {
		t.Fatalf("health: %d %q %v", r.code, r.body, r.vars)
	}
	head := serve(t, h, httptest.NewRequestWithContext(context.Background(), http.MethodHead, "https://app.example.com/up", nil), nil)
	if head.code != 200 || head.body != "" {
		t.Fatalf("head: %d %q", head.code, head.body)
	}
	time.Sleep(50 * time.Millisecond)
	if d.calls.Load() != 0 || activityOf(route).Requests != 0 {
		t.Fatalf("health path woke or counted: calls %d %+v", d.calls.Load(), activityOf(route))
	}
	setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.1:80"}}})
	if r := serve(t, h, get("/up", nil), nil); r.body != "app" || activityOf(route).Requests != 0 {
		t.Fatalf("awake health: %q, %+v", r.body, activityOf(route))
	}
}

func TestStatusPath(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, awakeAnswer(1))
	h := newHandler(t, route, d.srv.URL, nil)
	r := serve(t, h, get(StatusPath, nil), nil)
	if r.code != 200 || r.body != `{"state":"waking"}` || r.hdr.Get("Cache-Control") != "no-store" || r.hdr.Get("Content-Type") != "application/json" {
		t.Fatalf("%d %q %v", r.code, r.body, r.hdr)
	}
	setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.1:80"}}})
	if r := serve(t, h, get(StatusPath, nil), nil); r.body != `{"state":"awake"}` {
		t.Fatalf("awake: %q", r.body)
	}
	time.Sleep(20 * time.Millisecond)
	if d.calls.Load() != 0 || activityOf(route).Requests != 0 {
		t.Fatal("the status path woke or counted")
	}
}

func TestWakeScreen(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	d := newFakeD(t, func(_ int64, w http.ResponseWriter) {
		time.Sleep(500 * time.Millisecond)
		awakeAnswer(table.activity().Gen+1)(0, w)
	})
	h := newHandler(t, route, d.srv.URL, func(h *Handler) { h.WakeScreen = true })
	req := get("/dashboard?x=1", browser)
	req.Host = `evil"<b>.example.com:443`
	r := serve(t, h, req, nil)
	if r.code != 200 || !strings.Contains(r.body, "This app is waking up") || r.vars[varWake] != "2" || r.vars[varOrigin] != originHibernating {
		t.Fatalf("screen: %d %v", r.code, r.vars)
	}
	if !strings.Contains(r.body, `<div class="h">evil&#34;&lt;b&gt;.example.com</div>`) || strings.Contains(r.body, "{{") {
		t.Fatalf("host not escaped: %s", r.body)
	}
	for k, v := range map[string]string{
		"Cache-Control": "no-store, private", "X-Robots-Tag": "noindex", "Referrer-Policy": "no-referrer",
		"Content-Security-Policy": wakeCSP, "Content-Type": "text/html; charset=utf-8",
	} {
		if r.hdr.Get(k) != v {
			t.Errorf("%s = %q", k, r.hdr.Get(k))
		}
	}
	// A bot on the same route waits and gets the app.
	bot := serve(t, h, get("/", map[string]string{"Accept": "text/html", "User-Agent": "Mozilla/5.0 (compatible; bingbot/2.0)"}), nil)
	if bot.code != 200 || bot.body != "app" {
		t.Fatalf("bot: %d %q", bot.code, bot.body)
	}
	// Awake within screen_after: the app, no screen.
	route2 := newRoute()
	setTable(t, map[string]tableRoute{route2: {State: stateAsleep}})
	fast := newFakeD(t, awakeAnswer(table.activity().Gen+1))
	h2 := newHandler(t, route2, fast.srv.URL, func(h *Handler) { h.WakeScreen = true; h.ScreenAfter = caddy.Duration(2 * time.Second) })
	if r := serve(t, h2, get("/", browser), nil); r.code != 200 || r.body != "app" {
		t.Fatalf("fast: %d %q", r.code, r.body)
	}
}

func TestWakeScreenMarkup(t *testing.T) {
	start := strings.Index(wakeHTML, "<script>")
	end := strings.Index(wakeHTML, "</script>")
	script := wakeHTML[start+len("<script>") : end]
	sum := sha256.Sum256([]byte(script))
	if !strings.Contains(wakeCSP, "script-src 'sha256-"+base64.StdEncoding.EncodeToString(sum[:])+"'") {
		t.Fatalf("CSP %q doesn't match the script", wakeCSP)
	}
	if strings.Count(wakeHTML, "{{") != 1 || !strings.Contains(wakeHTML, "{{HOST}}") || strings.Contains(wakeHTML, "{{MARK}}") {
		t.Fatal("the screen has a variable other than {{HOST}}")
	}
	for _, s := range []string{"This app can't start right now", "Its server is short on memory.", `aria-hidden="true" hidden>`, `<button id="r" type="button">`} {
		if !strings.Contains(refusedHTML, s) {
			t.Errorf("refused state lacks %q", s)
		}
	}
	if strings.Contains(refusedHTML+wakeHTML+startingHTML, "—") {
		t.Error("em dash in the copy")
	}
}

func TestTableSurvivesReprovision(t *testing.T) {
	route := newRoute()
	setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.2:80"}}})
	d := newFakeD(t, awakeAnswer(1))
	_ = serve(t, newHandler(t, route, d.srv.URL, nil), get("/", nil), nil)
	h2 := newHandler(t, route, d.srv.URL, nil) // a config reload
	if r := serve(t, h2, get("/", nil), nil); r.body != "app" {
		t.Fatalf("after reload: %q", r.body)
	}
	if a := activityOf(route); a.Requests != 2 {
		t.Fatalf("activity %+v", a)
	}
}

func admin(t *testing.T, f func(http.ResponseWriter, *http.Request) error, method, body string) (int, string) {
	t.Helper()
	rec := httptest.NewRecorder()
	err := f(rec, httptest.NewRequestWithContext(context.Background(), method, "http://127.0.0.1:2019/launchroom/wake/state", strings.NewReader(body)))
	var ae caddy.APIError
	if errors.As(err, &ae) {
		return ae.HTTPStatus, ae.Err.Error()
	}
	if err != nil {
		t.Fatal(err)
	}
	return rec.Code, rec.Body.String()
}

func TestAdminAPI(t *testing.T) {
	r1, r2 := newRoute(), newRoute()
	gen := table.activity().Gen + 10
	body := fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"awake","dials":["10.231.5.4:3000","[fd00::1]:80"]},%q:{"state":"asleep"}}}`, gen, r1, r2)
	if code, out := admin(t, putState, http.MethodPut, body); code != 200 {
		t.Fatalf("put: %d %s", code, out)
	}
	if got := table.dials(r1); len(got) != 2 {
		t.Fatalf("dials %v", got)
	}
	// An older table is refused with the current generation.
	old := fmt.Sprintf(`{"gen":%d,"routes":{}}`, gen-1)
	if code, out := admin(t, putState, http.MethodPut, old); code != http.StatusConflict || out != fmt.Sprintf(`{"gen":%d}`, gen) {
		t.Fatalf("older gen: %d %s", code, out)
	}
	// The same generation is accepted; missing routes become unknown.
	if code, _ := admin(t, putState, http.MethodPut, fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"asleep"}}}`, gen, r2)); code != 200 {
		t.Fatal("same gen refused")
	}
	if table.dials(r1) != nil {
		t.Fatal("a route missing from the table kept its dials")
	}
	// A wake answer newer than the table isn't replaced by an older PUT entry.
	if !table.woke(r1, gen+5, []string{"10.0.0.7:80"}) {
		t.Fatal("woke refused")
	}
	admin(t, putState, http.MethodPut, fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"asleep"}}}`, gen+1, r1))
	if got := table.dials(r1); len(got) != 1 {
		t.Fatalf("a newer wake answer was replaced: %v", got)
	}
	if table.woke(r1, gen, []string{"10.0.0.8:80"}) {
		t.Fatal("an older wake answer was applied")
	}
	for _, bad := range []string{
		`{"routes":{}}`,
		`not json`,
		`{"gen":1,"routes":{"rt_x":{"state":"awake","dials":["10.0.0.1:80"]}}}`,
		fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"waking"}}}`, gen+100, r1),
		fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"awake","dials":["example.com:80"]}}}`, gen+100, r1),
		fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"awake","dials":["10.0.0.1:0"]}}}`, gen+100, r1),
		fmt.Sprintf(`{"gen":%d,"routes":{%q:{"state":"asleep","dials":["10.0.0.1:80"]}}}`, gen+100, r1),
	} {
		if code, _ := admin(t, putState, http.MethodPut, bad); code != http.StatusBadRequest {
			t.Errorf("%s: %d", bad, code)
		}
	}
	if code, _ := admin(t, putState, http.MethodPut, strings.Repeat(" ", maxBody+1)); code != http.StatusRequestEntityTooLarge {
		t.Errorf("large body: %d", code)
	}
	if code, _ := admin(t, putState, http.MethodPost, body); code != http.StatusMethodNotAllowed {
		t.Errorf("POST state: %d", code)
	}
	if code, _ := admin(t, getActivity, http.MethodPut, ""); code != http.StatusMethodNotAllowed {
		t.Errorf("PUT activity: %d", code)
	}
	code, out := admin(t, getActivity, http.MethodGet, "")
	var a activity
	if code != 200 || json.Unmarshal([]byte(out), &a) != nil || a.Gen != gen+1 {
		t.Fatalf("activity: %d %s", code, out)
	}
	if _, ok := a.Routes[r2]; !ok {
		t.Fatal("a table route is missing from the activity")
	}
	if !strings.Contains(out, `"inFlight":0`) || strings.Contains(out, "lastActivity\":null") {
		t.Fatalf("activity shape: %s", out)
	}
}

func TestUpstreams(t *testing.T) {
	route := newRoute()
	u := &Upstreams{Route: route}
	if err := u.Provision(caddy.Context{}); err != nil {
		t.Fatal(err)
	}
	if (&Upstreams{Route: "nope"}).Provision(caddy.Context{}) == nil {
		t.Fatal("bad route provisioned")
	}
	ups, err := u.GetUpstreams(nil)
	if err != nil || len(ups) != 0 {
		t.Fatalf("unknown route: %v %v", ups, err)
	}
	setTable(t, map[string]tableRoute{route: {State: stateAwake, Dials: []string{"10.0.0.3:80", "10.0.0.4:80"}}})
	ups, _ = u.GetUpstreams(nil)
	if len(ups) != 2 || ups[0].Dial != "10.0.0.3:80" {
		t.Fatalf("upstreams %v", ups)
	}
	setTable(t, map[string]tableRoute{route: {State: stateAsleep}})
	if ups, _ := u.GetUpstreams(nil); len(ups) != 0 {
		t.Fatal("asleep route has upstreams")
	}
}
