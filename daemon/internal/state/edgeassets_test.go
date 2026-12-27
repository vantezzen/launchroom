package state

import (
	"strings"
	"testing"
)

func TestRouteAssetsValidate(t *testing.T) {
	a, b := StaticSiteID(strings.Repeat("a", 64)), StaticSiteID(strings.Repeat("b", 64))
	sites := map[StaticSiteID]bool{a: true, b: true}
	cases := map[string]struct {
		edit func(*RouteSpec)
		ok   bool
	}{
		"two versions":     {func(*RouteSpec) {}, true},
		"no versions":      {func(r *RouteSpec) { r.Assets.Versions = nil }, false},
		"unknown site":     {func(r *RouteSpec) { r.Assets.Versions[0].Site = StaticSiteID(strings.Repeat("c", 64)) }, false},
		"twice":            {func(r *RouteSpec) { r.Assets.Versions[1].Site = a }, false},
		"placeholder":      {func(r *RouteSpec) { r.Assets.Headers = map[HeaderName]string{"X-A": "{env.X}"} }, false},
		"cookie":           {func(r *RouteSpec) { r.Assets.Headers = map[HeaderName]string{"Set-Cookie": "a=b"} }, false},
		"cors":             {func(r *RouteSpec) { r.Assets.Headers = map[HeaderName]string{"Access-Control-Allow-Origin": "*"} }, true},
		"version grammar":  {func(r *RouteSpec) { r.Assets.Versions[0].Version = "{x}" }, false},
		"root path":        {func(r *RouteSpec) { r.Assets.Path = "/" }, false},
		"stopped":          {func(r *RouteSpec) { r.Stopped = true }, false},
		"beside a site":    {func(r *RouteSpec) { r.Static = &RouteStatic{Site: a} }, false},
		"too many":         {func(r *RouteSpec) { r.Assets.Versions = make([]RouteAssetVersion, MaxAssetVersions+1) }, false},
		"no assets at all": {func(r *RouteSpec) { r.Assets = nil }, true},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			r := RouteSpec{Assets: &RouteAssets{Path: "/shop/_next/static", Versions: []RouteAssetVersion{{Site: a, Version: "dpl_2"}, {Site: b}}}}
			c.edit(&r)
			e := &errs{}
			r.validateAssets(e, "r", sites)
			if (e.err() == nil) != c.ok {
				t.Fatalf("err = %v, want ok %v", e.err(), c.ok)
			}
		})
	}
}
