//go:build integration

package integration

import (
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TestRouteRules runs the typed route rules (D126-D128) through a real
// Caddy: a "Redirect to URL" domain, an /api path routed (with the prefix
// stripped) next to the main upstream, and a client allow-list that refuses
// this client.
func TestRouteRules(t *testing.T) {
	e := setupWith(t, caddy.Options{})
	ns, wl := e.nodeState(t, 1, true, true)
	app := ns.Routes[0].Upstreams
	ns.Routes[0].Paths = []state.RoutePath{{Prefix: "/api", Upstreams: app, Strip: true}}
	const redirectHost, closedHost = "old.localhost", "closed.localhost"
	ns.Routes = append(ns.Routes,
		state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9R2", Hosts: []state.Hostname{redirectHost}, TLS: state.TLSInternal,
			Upstreams: []state.RouteUpstream{},
			Redirect:  &state.RouteRedirect{URL: "https://new.example.com/blog", Status: 308, KeepPath: true},
		},
		state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9R3", Hosts: []state.Hostname{closedHost}, TLS: state.TLSInternal,
			Upstreams: app, AllowFrom: []state.AccessPrefix{"203.0.113.0/24"},
		},
	)
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	converge(t, e, ns, func() bool {
		_, _, ing := e.rec.Snapshot()
		return status(e.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})

	c := tlsClientFor(testHost)
	deadline := time.Now().Add(90 * time.Second)
	for {
		if _, _, _, err := do(t, c, http.MethodGet, "https://"+testHost+"/", "", nil); err == nil {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("route never answered over HTTPS")
		}
		time.Sleep(time.Second)
	}

	// The main upstream sees the full path.
	code, _, body, err := do(t, c, http.MethodGet, "https://"+testHost+"/apix/1", "", nil)
	if err != nil || code != http.StatusOK || !strings.Contains(body, "GET /apix/1") {
		t.Fatalf("main route: %d %q %v", code, body, err)
	}
	// The /api path strips its prefix: /api/users/7 reaches the app as /users/7, /api as /.
	for target, want := range map[string]string{"/api/users/7?x=1": "GET /users/7?x=1", "/api": "GET / "} {
		code, _, body, err := do(t, c, http.MethodGet, "https://"+testHost+target, "", nil)
		if err != nil || code != http.StatusOK || !strings.Contains(body, want) {
			t.Errorf("path %s: %d %q %v", target, code, body, err)
		}
	}

	// Redirect domain: 308 to the target with the path and query kept, nothing proxied.
	code, hdr, body, err := do(t, tlsClientFor(redirectHost), http.MethodGet, "https://"+redirectHost+"/post/1?ref=a", "", nil)
	if err != nil || code != http.StatusPermanentRedirect || hdr.Get("Location") != "https://new.example.com/blog/post/1?ref=a" {
		t.Fatalf("redirect: %d %v %q %v", code, hdr, body, err)
	}
	if strings.Contains(body, "Hostname:") {
		t.Error("redirect route reached the app")
	}

	// Allow-list: this client (loopback) is outside 203.0.113.0/24.
	code, _, body, err = do(t, tlsClientFor(closedHost), http.MethodGet, "https://"+closedHost+"/", "", map[string]string{"Accept": "text/html", "X-Forwarded-For": "203.0.113.9"})
	if err != nil || code != http.StatusForbidden || !strings.Contains(body, "open to your network") || strings.Contains(body, "Hostname:") {
		t.Fatalf("allow-list: %d %q %v", code, body, err)
	}
}
