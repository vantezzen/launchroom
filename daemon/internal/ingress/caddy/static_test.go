package caddy

import (
	"encoding/json"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	siteA = state.StaticSiteID("a9bffb24cf9680f65c2c950a0ef5b636b3d3faf62b58538fdaa56bc5a9ac4e3c")
	siteB = state.StaticSiteID("0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c")
)

func siteRoot(id state.StaticSiteID) string {
	return names.CaddyStaticMount + "/sites/" + string(id) + "/files"
}

// TestRenderStaticSites pins the Caddy config of static sites (D149): an
// SPA behind the firewall and a rate limit, a multi-page site under a base
// path with a static path to another site, a site whose files aren't ready.
func TestRenderStaticSites(t *testing.T) {
	opts := renderOpts
	opts.RateLimit = true
	cases := map[string]Route{
		"static-spa": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S1", Hosts: []state.Hostname{"shop.example.com", "www.shop.example.com"}, TLS: state.TLSACME,
			RedirectWWWTo: "shop.example.com", Service: "sin_01J9Z8X7W6V5T4S3R2Q1P0N9S2",
			Headers:   map[state.HeaderName]string{"Strict-Transport-Security": "max-age=31536000"},
			Static:    &state.RouteStatic{Site: siteA, SPA: true, Fallback: []state.StaticSiteID{siteB}},
			Waf:       &state.RouteWaf{Mode: state.WafModeBlock},
			RateLimit: &state.RouteRateLimit{Mode: state.RateLimitBlock, Rules: []state.RateLimitRule{{Requests: 600, WindowSeconds: 60}}},
		}, StaticRoots: map[state.StaticSiteID]string{siteA: siteRoot(siteA), siteB: siteRoot(siteB)}},
		"static-pages": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S3", Hosts: []state.Hostname{"docs.example.com"}, TLS: state.TLSACME,
			Static: &state.RouteStatic{Site: siteA, Base: "/handbook"},
			Paths: []state.RoutePath{
				{Prefix: "/blog", Strip: true, Static: &state.RouteStatic{Site: siteB}},
				{Prefix: "/api", Upstreams: []state.RouteUpstream{{Workload: wlB, Port: 8080}}},
			},
			AllowFrom: []state.AccessPrefix{"203.0.113.0/24"},
		}, StaticRoots: map[state.StaticSiteID]string{siteA: siteRoot(siteA), siteB: siteRoot(siteB)}, PathDial: [][]string{nil, {"10.231.4.6:8080"}}},
		"static-pending": {Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S4", Hosts: []state.Hostname{"new.example.com"}, TLS: state.TLSACME,
			Static: &state.RouteStatic{Site: siteB, SPA: true},
		}},
	}
	for name, r := range cases {
		t.Run(name, func(t *testing.T) {
			cfg, err := Render([]Route{r}, opts)
			if err != nil {
				t.Fatal(err)
			}
			golden(t, name, cfg)
			negotiated(t, cfg)
		})
	}
}

func TestStaticRoutesShape(t *testing.T) {
	o := renderOpts
	roots := map[state.StaticSiteID]string{siteA: siteRoot(siteA), siteB: siteRoot(siteB)}
	spa := flatten(o.staticRoutes(&state.RouteStatic{Site: siteA, SPA: true, Fallback: []state.StaticSiteID{siteB}}, roots))
	for _, want := range []string{
		`"try_files":["{http.request.uri.path}","{http.request.uri.path}.html","{http.request.uri.path}/index.html"]`,
		`"uri":"/index.html"`, `"Cache-Control":["public, max-age=31536000, immutable"]`, `"Cache-Control":["no-cache"]`,
		`"precompressed_order":["zstd","gzip"]`, `"X-Content-Type-Options":["nosniff"]`,
		`"root":"` + siteRoot(siteB) + `","try_files":["{http.request.uri.path}"]`,
	} {
		if !strings.Contains(spa, want) {
			t.Errorf("spa lacks %s:\n%s", want, spa)
		}
	}
	if strings.Contains(spa, "/404.html") {
		t.Error("an SPA got a 404 page")
	}
	pages := flatten(o.staticRoutes(&state.RouteStatic{Site: siteA}, roots))
	if !strings.Contains(pages, `"try_files":["/404.html"]`) || !strings.Contains(pages, `"status_code":404`) || strings.Contains(pages, `"uri":"/index.html"`) {
		t.Errorf("multi-page site:\n%s", pages)
	}
	// Files not ready: one route answering 503 (a subroute's routes).
	if out := flatten(o.staticRoutes(&state.RouteStatic{Site: siteB}, nil)); !strings.HasPrefix(out, `[{"handle":[`) || strings.Contains(out, "file_server") {
		t.Errorf("pending: %s", out)
	}
	// A root outside the static mount is never served (defence in depth).
	for _, root := range []string{"", "/data/launchroom/secrets", "/srv/launchroom/staticx/a"} {
		if out := flatten(o.staticRoutes(&state.RouteStatic{Site: siteA}, map[state.StaticSiteID]string{siteA: root})); strings.Contains(out, "file_server") {
			t.Errorf("root %q served: %s", root, out)
		}
	}
}

func TestManagerStaticRoots(t *testing.T) {
	m := NewManager(ManagerOptions{Static: fakeSites{siteA: siteRoot(siteA)}})
	routes := []Route{{Spec: state.RouteSpec{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S1", Static: &state.RouteStatic{Site: siteA},
		Paths: []state.RoutePath{{Prefix: "/b", Static: &state.RouteStatic{Site: siteB}}, {Prefix: "/c"}}}}}
	got := m.staticRoots(routes, true)
	if len(got[0].StaticRoots) != 1 || got[0].StaticRoots[siteA] != siteRoot(siteA) {
		t.Fatalf("roots %+v", got[0])
	}
	if off := m.staticRoots(routes, false); off[0].StaticRoots != nil {
		t.Fatal("served while caddy's mount isn't checked")
	}
	if !hasStatic(routes) || hasStatic([]Route{{Spec: state.RouteSpec{Paths: []state.RoutePath{{Prefix: "/x"}}}}}) {
		t.Fatal("hasStatic")
	}
	spec := ContainerSpec("srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", state.ImageRef("docker.io/library/caddy@sha256:"+strings.Repeat("a", 64)), "")
	WithStaticMount(spec)
	mt := spec.HostConfig.Mounts[len(spec.HostConfig.Mounts)-1]
	if mt.Source != names.StaticVolume || mt.Target != names.CaddyStaticMount || !mt.ReadOnly {
		t.Fatalf("mount %+v", mt)
	}
}

type fakeSites map[state.StaticSiteID]string

func (f fakeSites) Root(id state.StaticSiteID) (string, bool) { r, ok := f[id]; return r, ok }
func (f fakeSites) Token() string                             { return "t" }

func flatten(v any) string {
	raw, err := json.Marshal(v)
	if err != nil {
		panic(err)
	}
	return string(raw)
}

// TestStaticSiteBehindProtection: a static site of a protected environment
// or preview (D149 with docs/06 §5) asks the dashboard before any file is
// served, keeps the protection's exceptions, and a refused forward-auth
// target serves no file at all (fail closed).
func TestStaticSiteBehindProtection(t *testing.T) {
	opts := renderOpts
	opts.ForwardAuthOrigins = []string{"https://dash.example.com:443"}
	route := func(url state.ForwardAuthURL) Route {
		return Route{Spec: state.RouteSpec{
			ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S5", Hosts: []state.Hostname{"pr-4.preview.example.com"}, TLS: state.TLSACME,
			Static: &state.RouteStatic{Site: siteA, SPA: true},
			Protection: &state.RouteProtection{
				ForwardAuth: state.ForwardAuth{URL: url, StripHeaders: []state.HeaderName{"X-Launchroom-Bypass"}},
				Except:      []state.RoutePathPrefix{"/api/webhooks"},
			},
		}, StaticRoots: map[state.StaticSiteID]string{siteA: siteRoot(siteA)}}
	}

	cfg, err := Render([]Route{route("https://dash.example.com/auth/preview")}, opts)
	if err != nil {
		t.Fatal(err)
	}
	out := string(cfg)
	auth, files := strings.Index(out, "dash.example.com:443"), strings.Index(out, `"file_server"`)
	if auth < 0 || files < 0 || auth > files {
		t.Fatalf("forward auth (at %d) must come before the files (at %d):\n%s", auth, files, out)
	}
	if !strings.Contains(out, "/api/webhooks") || !strings.Contains(out, siteRoot(siteA)) {
		t.Errorf("exception or site root missing:\n%s", out)
	}

	refused, err := Render([]Route{route("http://169.254.169.254/auth/preview")}, opts)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(refused), "file_server") || !strings.Contains(string(refused), "403") {
		t.Errorf("a refused forward-auth target still serves files:\n%s", refused)
	}
}
