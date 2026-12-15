package caddy

import (
	"bytes"
	"encoding/json"
	"net/netip"
	"regexp"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const sinAPI = state.ServiceInstanceID("sin_01J9Z8X7W6V5T4S3R2Q1P0N9P1")

// TestRenderRouteRules pins the Caddy config of each route rule (D126-D128).
func TestRenderRouteRules(t *testing.T) {
	opts := renderOpts
	opts.ForwardAuthOrigins = []string{"https://dash.example.com:443"}
	cases := map[string]Route{
		"redirect": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9R2", Hosts: []state.Hostname{"old.example.com"}, TLS: state.TLSOnDemand,
			Headers:  map[state.HeaderName]string{"Strict-Transport-Security": "max-age=31536000"},
			Redirect: &state.RouteRedirect{URL: "https://shop.example.com", Status: 308, KeepPath: true},
		}},
		"path": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Hosts: []state.Hostname{"shop.example.com"}, TLS: state.TLSACME,
			Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
			Paths: []state.RoutePath{
				{Prefix: "/api", Upstreams: []state.RouteUpstream{{Workload: wlB, Port: 8080}}, Strip: true, Service: sinAPI},
				{Prefix: "/api/admin", Upstreams: []state.RouteUpstream{{Address: "100.64.0.9:31003", Server: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9CC"}}},
				{Prefix: "/docs"},
			},
		}, Dial: []string{"10.231.4.5:3000"}, PathDial: [][]string{{"10.231.4.6:8080"}, {"100.64.0.9:31003"}, nil}},
		"header": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Hosts: []state.Hostname{"shop.example.com"}, TLS: state.TLSACME,
			Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
			Headers: map[state.HeaderName]string{
				"Access-Control-Allow-Origin": "https://app.example.com", "Content-Security-Policy": "default-src 'self'",
				"Cache-Control": "public, max-age=3600", "X-Robots-Tag": "noindex",
			},
		}, Dial: []string{"10.231.4.5:3000"}},
		// A domain on a second port (U67): the dashboard renders the
		// upstream with the target port; nothing else differs.
		"target-port": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9R1", Hosts: []state.Hostname{"console.example.com"}, TLS: state.TLSOnDemand,
			Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 9001}},
			AllowFrom: []state.AccessPrefix{"203.0.113.0/24", "2001:db8::/48"},
		}, Dial: []string{"10.231.4.5:9001"}},
		"protection-except": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9ND", Hosts: []state.Hostname{"staging.example.com"}, TLS: state.TLSACME,
			Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
			Protection: &state.RouteProtection{
				ForwardAuth: state.ForwardAuth{URL: "https://dash.example.com/auth/preview", StripHeaders: []state.HeaderName{"X-Launchroom-Bypass"}},
				Except:      []state.RoutePathPrefix{"/stripe", "/api/webhooks"},
			},
		}, Dial: []string{"10.231.4.5:3000"}},
	}
	for name, r := range cases {
		t.Run(name, func(t *testing.T) {
			cfg, err := Render([]Route{r}, opts)
			if err != nil {
				t.Fatal(err)
			}
			golden(t, "rules-"+name, cfg)
			negotiated(t, cfg)
		})
	}
}

func TestRedirectRoute(t *testing.T) {
	keep := redirectTo(state.RouteRedirect{URL: "https://new.example.com/blog", Status: 301, KeepPath: true})
	if loc := keep["headers"].(obj)["Location"].([]string)[0]; loc != "https://new.example.com/blog{http.request.uri}" || keep["status_code"] != 301 {
		t.Errorf("keepPath redirect %v", keep)
	}
	plain := redirectTo(state.RouteRedirect{URL: "https://new.example.com/", Status: 308})
	if loc := plain["headers"].(obj)["Location"].([]string)[0]; loc != "https://new.example.com/" {
		t.Errorf("redirect %v", plain)
	}
	cfg, err := Render([]Route{{Spec: state.RouteSpec{
		ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9R2", Hosts: []state.Hostname{"old.example.com"}, TLS: state.TLSOnDemand,
		Redirect: &state.RouteRedirect{URL: "https://new.example.com", Status: 301},
	}}}, renderOpts)
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Contains(cfg, []byte("reverse_proxy")) {
		t.Error("a redirect route proxies")
	}
}

func TestPathRoutesLongestFirst(t *testing.T) {
	r := Route{Spec: state.RouteSpec{Paths: []state.RoutePath{{Prefix: "/a"}, {Prefix: "/a/b/c"}, {Prefix: "/b"}, {Prefix: "/a/b"}}},
		PathDial: [][]string{{"10.0.0.1:1"}, {"10.0.0.2:1"}, {"10.0.0.3:1"}, {"10.0.0.4:1"}}}
	var got []string
	for _, p := range renderOpts.pathRoutes(r) {
		got = append(got, p.(obj)["match"].([]any)[0].(obj)["path"].([]string)[0])
	}
	if strings.Join(got, " ") != "/a/b/c /a/b /a /b" {
		t.Errorf("order %v", got)
	}
}

func TestResolvePathDials(t *testing.T) {
	ip := netip.MustParseAddr
	routes := ResolveRoutes([]state.RouteSpec{{
		ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Hosts: []state.Hostname{"shop.example.com"}, TLS: state.TLSACME,
		Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
		Paths: []state.RoutePath{
			{Prefix: "/api", Upstreams: []state.RouteUpstream{{Workload: wlB, Port: 8080}}},
			{Prefix: "/down", Upstreams: []state.RouteUpstream{{Workload: wlC, Port: 80}}},
		},
	}}, resolver(map[state.WorkloadID]ingress.Endpoint{
		wlA: {Addr: ip("10.231.4.5"), Serving: true, Ready: true},
		wlB: {Addr: ip("10.231.4.6"), Serving: true, Ready: true},
	}))
	if len(routes[0].PathDial) != 2 || strings.Join(routes[0].PathDial[0], ",") != "10.231.4.6:8080" || len(routes[0].PathDial[1]) != 0 {
		t.Fatalf("path dials %v", routes[0].PathDial)
	}
}

// The exception matcher decides on the raw request target: only canonical
// targets under a prefix skip forward auth.
func TestExceptPattern(t *testing.T) {
	pos := regexp.MustCompile(exceptPattern([]state.RoutePathPrefix{"/api/webhooks", "/stripe"}))
	dot := regexp.MustCompile(dotSegment)
	skips := func(target string) bool { return pos.MatchString(target) && !dot.MatchString(target) }
	for _, ok := range []string{"/api/webhooks", "/api/webhooks/", "/api/webhooks/stripe", "/api/webhooks/a/b?x=1&y=%2F", "/stripe", "/stripe?sig=a.b"} {
		if !skips(ok) {
			t.Errorf("%q not exempt", ok)
		}
	}
	for _, bad := range []string{
		"/", "/api", "/api/webhooksx", "/api/webhooks/../admin", "/api/webhooks/./x", "/api/webhooks/..", "/api/webhooks/%2e%2e/admin",
		"/api/webhooks/%2F..%2Fadmin", "/api/webhooks//admin", `/api/webhooks/\..\admin`, "/API/webhooks/x", "http://host/api/webhooks",
		"/api/webhooks/x/..?y", "/stripe/..", "/api/webhooks/a;/../b",
		// Servlet path parameters: Tomcat resolves "..;" to "..".
		"/api/webhooks/..;/admin", "/api/webhooks/.;/admin", "/api/webhooks/..;x=1/admin", "/api/webhooks/x;y", "/stripe/..;",
	} {
		if skips(bad) {
			t.Errorf("%q exempt", bad)
		}
	}
}

func TestAllowFromRoute(t *testing.T) {
	if allowFromRoute(state.RouteSpec{}, renderOpts) != nil {
		t.Error("allow-list without ranges")
	}
	r := allowFromRoute(state.RouteSpec{AllowFrom: []state.AccessPrefix{"203.0.113.7/32"}}, renderOpts)
	b, _ := json.Marshal(r)
	if !strings.Contains(string(b), `"not":[{"client_ip":{"ranges":["203.0.113.7/32"]}}]`) || !strings.Contains(string(b), jsonEscape(pageNotAllowed.title)) {
		t.Errorf("allow route %s", b)
	}
}

func TestPathTraceUpstreams(t *testing.T) {
	r := Route{Spec: state.RouteSpec{
		ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Service: "sin_01J9Z8X7W6V5T4S3R2Q1P0N9NB",
		Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
		Paths:     []state.RoutePath{{Prefix: "/api", Service: sinAPI, Upstreams: []state.RouteUpstream{{Address: "100.64.0.9:31003", Server: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9CC"}}}},
	}, Dial: []string{"10.231.4.5:3000"}, PathDial: [][]string{{"100.64.0.9:31003"}}}
	ups := traceUpstreams(r, srvID, renderOpts)
	if ups["10.231.4.5:3000"] != srvID || ups["100.64.0.9:31003"] != "srv_01J9Z8X7W6V5T4S3R2Q1P0N9CC" {
		t.Errorf("upstreams %v", ups)
	}
	o := renderOpts
	o.Trace = &TraceOptions{Edge: srvID, KeyID: 1, KeyFile: TraceKeyFile}
	b, _ := json.Marshal(o.pathRoutes(r))
	if !strings.Contains(string(b), `"lr_service":"`+string(sinAPI)+`"`) {
		t.Errorf("path service var missing: %s", b)
	}
}
