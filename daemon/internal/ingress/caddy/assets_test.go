package caddy

import (
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TestRenderAssets pins the config of an app whose hashed files the edge
// serves (D171), behind a path rule, with an earlier version.
func TestRenderAssets(t *testing.T) {
	r := Route{Spec: state.RouteSpec{
		ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S6", Hosts: []state.Hostname{"next.example.com"}, TLS: state.TLSACME,
		Upstreams: []state.RouteUpstream{{Workload: wlB, Port: 3000}},
		Assets: &state.RouteAssets{Path: "/_next/static", Headers: map[state.HeaderName]string{"X-Frame-Options": "DENY"},
			Versions: []state.RouteAssetVersion{{Site: siteA, Version: "dpl_2"}, {Site: siteB, Version: "dpl_1"}}},
	}, Dial: []string{"10.231.4.6:3000"}, StaticRoots: map[state.StaticSiteID]string{siteA: siteRoot(siteA), siteB: siteRoot(siteB)}}
	cfg, err := Render([]Route{r}, renderOpts)
	if err != nil {
		t.Fatal(err)
	}
	golden(t, "assets", cfg)
}

func TestAssetRoutes(t *testing.T) {
	a := &state.RouteAssets{Path: "/shop.v2/_next/static", Versions: []state.RouteAssetVersion{{Site: siteA, Version: "dpl_2"}, {Site: siteB, Version: "dpl_1"}}}
	both := map[state.StaticSiteID]string{siteA: siteRoot(siteA), siteB: siteRoot(siteB)}
	out := flatten(assetRoutes(a, both))
	named, newest := strings.Index(out, `"query":{"dpl":["dpl_1"]}`), strings.Index(out, `"root":"`+siteRoot(siteA))
	if named < 0 || newest < named || strings.Contains(out, `"dpl":["dpl_2"]`) {
		t.Errorf("the named earlier version comes first, then the newest:\n%s", out)
	}
	if !strings.Contains(out, `^/shop\\.v2/_next/static/(.+)$`) {
		t.Errorf("the path isn't matched literally:\n%s", out)
	}
	// Not copied yet, or not in the static mount: the app answers.
	for _, roots := range []map[state.StaticSiteID]string{nil, {siteA: "/data/launchroom/secrets"}} {
		if got := assetRoutes(a, roots); got != nil {
			t.Errorf("roots %v: %s", roots, flatten(got))
		}
	}
	if assetRoutes(nil, both) != nil {
		t.Error("routes without assets")
	}
	m := NewManager(ManagerOptions{Static: fakeSites{siteB: siteRoot(siteB)}})
	routes := []Route{{Spec: state.RouteSpec{Assets: a}}}
	if got := m.staticRoots(routes, true); len(got[0].StaticRoots) != 1 || !hasStatic(routes) {
		t.Errorf("roots %+v", got[0].StaticRoots)
	}
}
