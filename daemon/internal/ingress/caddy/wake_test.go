package caddy

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"slices"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// proxyOf returns the reverse_proxy handler (to the app) of a route's subroute.
func proxyOf(t *testing.T, cfg []byte, id state.RouteID) (proxy map[string]any, handlers []map[string]any) {
	t.Helper()
	for _, r := range serverRoutes(t, cfg, serverHTTPS) {
		rm := r.(map[string]any)
		if rm["@id"] != "lr-route-"+string(id) {
			continue
		}
		handlers = handlersOf([]any{rm})
		for _, h := range handlers {
			if h["handler"] == "reverse_proxy" && h["rewrite"] == nil {
				proxy = h
			}
		}
		return proxy, handlers
	}
	t.Fatalf("route %s not rendered", id)
	return nil, nil
}

// The proxy hold fix (docs/24 §6.6): one dial has no passive health check
// (a refused dial is retried, never a 502 while the app comes up); two or
// more skip a refused dial for 2 s, never on the app's own 5xx.
func TestRenderProxyHold(t *testing.T) {
	ip := netip.MustParseAddr
	routes := ResolveRoutes(routeSpecs(), resolver(map[state.WorkloadID]ingress.Endpoint{
		wlA: {Addr: ip("10.231.4.5"), Serving: true, Ready: true},
		wlB: {Addr: ip("10.231.4.6"), Serving: true, Ready: true},
	}))
	cfg, err := Render(routes, renderOpts)
	if err != nil {
		t.Fatal(err)
	}
	one, _ := proxyOf(t, cfg, routes[2].Spec.ID)
	if _, ok := one["health_checks"]; ok {
		t.Errorf("one dial has passive health checks: %v", one["health_checks"])
	}
	lb := one["load_balancing"].(map[string]any)
	if lb["try_duration"] != "5s" || lb["try_interval"] != "250ms" {
		t.Errorf("one dial lb: %v", lb)
	}
	several, _ := proxyOf(t, cfg, routes[0].Spec.ID)
	passive := several["health_checks"].(map[string]any)["passive"].(map[string]any)
	if passive["fail_duration"] != "2s" || passive["max_fails"] != float64(1) || passive["unhealthy_status"] != nil {
		t.Errorf("several dials: %v", passive)
	}
}

func wakeRoutes(t *testing.T, dials ...string) []Route {
	t.Helper()
	spec := routeSpecs()[1]
	return []Route{{Spec: spec, Dial: dials, Wake: &RouteWake{Screen: true, HealthPath: "/up"}}}
}

var wakeOpts = func() Options {
	o := renderOpts
	o.Wake = &WakeOptions{URL: "http://127.0.0.1:2024"}
	return o
}()

// A group route gets lr_wake right before the proxy, and the proxy takes
// its dials from the module (no static upstreams, no passive check, try
// 10 s / 100 ms), also while no member runs. A wake never changes the config.
func TestRenderWakeRoute(t *testing.T) {
	cfg, err := Render(wakeRoutes(t), wakeOpts)
	if err != nil {
		t.Fatal(err)
	}
	proxy, handlers := proxyOf(t, cfg, "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NA")
	if proxy == nil {
		t.Fatal("a group route without members running has no proxy")
	}
	if proxy["upstreams"] != nil || proxy["health_checks"] != nil {
		t.Errorf("group proxy: %v", proxy)
	}
	dyn := proxy["dynamic_upstreams"].(map[string]any)
	if dyn["source"] != "lr_wake" || dyn["route"] != "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NA" {
		t.Errorf("dynamic upstreams: %v", dyn)
	}
	lb := proxy["load_balancing"].(map[string]any)
	if lb["try_duration"] != "10s" || lb["try_interval"] != "100ms" {
		t.Errorf("lb: %v", lb)
	}
	var order []string
	var wake map[string]any
	for _, h := range handlers {
		order = append(order, fmt.Sprint(h["handler"]))
		if h["handler"] == "lr_wake" {
			wake = h
		}
	}
	iw, ie := slices.Index(order, "lr_wake"), slices.Index(order, "encode")
	if iw < 0 || ie < 0 || iw > ie {
		t.Fatalf("handler order %v", order)
	}
	want := map[string]any{
		"handler": "lr_wake", "route": "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NA", "wake_url": "http://127.0.0.1:2024",
		"token_file": WakeTokenFile, "hold": "30s", "screen_after": "1s", "wake_screen": true, "health_path": "/up",
	}
	if fmt.Sprint(wake) != fmt.Sprint(want) {
		t.Errorf("wake handler %v", wake)
	}
	// Dials (a wake, a new IP) never change the config.
	again, err := Render(wakeRoutes(t, "10.231.5.2:8080"), wakeOpts)
	if err != nil || !bytes.Equal(cfg, again) {
		t.Fatalf("config changed with the dials: %v", err)
	}
	// Without the module the group route is an ordinary route.
	plain, err := Render(wakeRoutes(t, "10.231.5.2:8080"), renderOpts)
	if err != nil || bytes.Contains(plain, []byte("lr_wake")) {
		t.Fatalf("plain: %v", err)
	}
	// "/" is no health path; a path with a query isn't either.
	for _, hp := range []string{"/", "/up?x=1", ""} {
		rs := wakeRoutes(t)
		rs[0].Wake.HealthPath = hp
		c, err := Render(rs, wakeOpts)
		if err != nil || bytes.Contains(c, []byte("health_path")) {
			t.Errorf("health path %q rendered: %v", hp, err)
		}
	}
}

func TestRenderWakeRefusesNonLoopbackURL(t *testing.T) {
	for _, u := range []string{"http://10.0.0.1:2024", "https://127.0.0.1:2024", "http://127.0.0.1:2024/x", "http://localhost:2024", "http://127.0.0.1"} {
		o := renderOpts
		o.Wake = &WakeOptions{URL: u}
		if _, err := Render(wakeRoutes(t), o); err == nil {
			t.Errorf("%s accepted", u)
		}
	}
}

func TestWakeSupported(t *testing.T) {
	if !WakeSupported(map[string]string{LabelWake: "1"}) || WakeSupported(map[string]string{LabelWake: "true"}) || WakeSupported(nil) {
		t.Error("label check")
	}
}

type fakeWake struct {
	routes map[state.RouteID]RouteWake
	token  []byte
}

func (f fakeWake) Routes() map[state.RouteID]RouteWake { return f.routes }
func (f fakeWake) Token() []byte                       { return f.token }

// wakeAdmin refuses configs naming the wake module (a Caddy without it).
type wakeAdmin struct {
	fakeAdmin
	refuse bool
}

func (a *wakeAdmin) Load(ctx context.Context, cfg []byte) error {
	if a.refuse && bytes.Contains(cfg, []byte(`"lr_wake"`)) {
		return fmt.Errorf("load: %w", &AdminStatusError{Method: "POST", Path: "/load", Status: 400, Body: "unknown module: http.handlers.lr_wake"})
	}
	return a.fakeAdmin.Load(ctx, cfg)
}

func TestManagerWake(t *testing.T) {
	ctx := t.Context()
	image := state.ImageRef("docker.io/library/caddy@" + policy.DefaultSystemImageDigests[names.SystemCaddy][0])
	routes := ResolveRoutes(routeSpecs()[1:2], resolver(nil))
	wake := fakeWake{routes: map[state.RouteID]RouteWake{routes[0].Spec.ID: {}}, token: []byte("dG9rZW4=")}
	var d *archiveFake
	newManager := func(labels map[string]string) (*Manager, *wakeAdmin) {
		d = &archiveFake{Fake: dockerfake.New(srvID), files: map[string][]byte{}}
		d.ImageLabels = map[string]map[string]string{string(image): labels}
		admin := &wakeAdmin{}
		return NewManager(ManagerOptions{
			ServerID: srvID, Docker: d, Admin: admin, Policy: policy.DefaultConfig(), Render: renderOpts, CacheDir: t.TempDir(), Ask: &Ask{},
			Wake: wake, WakeURL: "http://127.0.0.1:2024",
		}), admin
	}
	sys := state.CaddySpec{SystemContainer: state.SystemContainer{Enabled: true, Image: image}}
	has := func(cfg []byte) bool { return bytes.Contains(cfg, []byte(`"handler": "lr_wake"`)) }

	// Stock Caddy: no handler, nothing applied with it.
	m, admin := newManager(nil)
	if st := m.sync(ctx, sys, routes); st.State != state.IngressApplied || has(admin.loads[0]) || m.WakeSupported() || m.WakeApplied() {
		t.Fatalf("stock caddy: %+v", st)
	}

	// launchroom-caddy with the module: the handler and the token file.
	m, admin = newManager(map[string]string{LabelWake: "1"})
	if st := m.sync(ctx, sys, routes); st.State != state.IngressApplied || !has(admin.loads[0]) || !m.WakeApplied() || !m.WakeSupported() {
		t.Fatalf("wake caddy: %+v", st)
	}
	if got := string(d.files[WakeTokenFile]); got != "dG9rZW4=" || bytes.Contains(admin.loads[0], []byte("dG9rZW4=")) {
		t.Fatalf("token file %q", got)
	}

	// Caddy refuses the handler: the routes without it, not tried again.
	m, admin = newManager(map[string]string{LabelWake: "1"})
	admin.refuse = true
	for range 2 {
		if st := m.sync(ctx, sys, routes); st.State != state.IngressApplied {
			t.Fatalf("refused: %+v", st)
		}
	}
	if len(admin.loads) != 1 || has(admin.loads[0]) || m.WakeApplied() {
		t.Fatalf("loads after refusal: %d", len(admin.loads))
	}
}

// The admin client's wake calls (docs/24 §6.3, §7.2).
func TestAdminWakeCalls(t *testing.T) {
	var put WakeTable
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == http.MethodPut && r.URL.Path == "/launchroom/wake/state":
			_ = json.NewDecoder(r.Body).Decode(&put)
			_, _ = w.Write([]byte(`{"gen":7}`))
		case r.Method == http.MethodGet && r.URL.Path == "/launchroom/wake/activity":
			_, _ = w.Write([]byte(`{"gen":7,"routes":{"rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC":{"inFlight":2,"lastActivity":"2026-11-21T12:11:00Z","requests":1842}}}`))
		default:
			http.Error(w, "no", http.StatusNotFound)
		}
	}))
	defer srv.Close()
	a := NewAdminClient(srv.Listener.Addr().String())
	tbl := WakeTable{Gen: 7, Routes: map[state.RouteID]WakeRouteState{
		"rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC": {State: WakeAwake, Dials: []string{"10.231.5.4:3000"}},
		"rt_01J9Z8X7W6V5T4S3R2Q1P0N9Q5": {State: WakeAsleep},
	}}
	if err := a.PutWakeState(t.Context(), tbl); err != nil || put.Gen != 7 || len(put.Routes) != 2 {
		t.Fatalf("put: %v %+v", err, put)
	}
	act, err := a.WakeActivity(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	r := act.Routes["rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC"]
	if act.Gen != 7 || r.InFlight != 2 || r.Requests != 1842 || r.LastActivity == nil || !r.LastActivity.Equal(time.Date(2026, 11, 21, 12, 11, 0, 0, time.UTC)) {
		t.Fatalf("activity %+v", act)
	}
}
