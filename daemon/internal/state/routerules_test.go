package state

import (
	"slices"
	"strconv"
	"strings"
	"testing"
)

func routeRulesState(t *testing.T) *NodeState {
	t.Helper()
	var s NodeState
	if err := decodeFixture(t, "node-state.route-rules.json", &s); err != nil {
		t.Fatal(err)
	}
	return &s
}

func TestRouteRulesFixture(t *testing.T) {
	s := routeRulesState(t)
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	r := s.Routes[2]
	if r.Protection == nil || !slices.Equal(r.Protection.Except, []RoutePathPrefix{"/api/webhooks", "/stripe"}) || len(r.Paths) != 1 || !r.Paths[0].Strip {
		t.Fatalf("decoded %+v", r)
	}
	if s.Routes[1].Redirect == nil || s.Routes[1].Redirect.Status != 308 || !s.Routes[1].Redirect.KeepPath {
		t.Fatalf("redirect %+v", s.Routes[1].Redirect)
	}
}

func TestRoutePathPrefix(t *testing.T) {
	for _, ok := range []RoutePathPrefix{"/api", "/api/v1", "/.well-known/x", "/a~b_c.d-e", RoutePathPrefix("/" + strings.Repeat("a", 127))} {
		if err := ok.Validate(); err != nil {
			t.Errorf("%q refused: %v", ok, err)
		}
	}
	for _, bad := range []RoutePathPrefix{"", "/", "api", "/api/", "/api//v1", "/..", "/api/../x", "/api/./x", "/a b", "/a%2e", "/a?x", "/{env.X}", `/a\b`, "/" + RoutePathPrefix(strings.Repeat("a", 128))} {
		if err := bad.Validate(); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestRedirectURL(t *testing.T) {
	for _, ok := range []RedirectURL{"https://new.example.com", "http://new.example.com:8080/blog", "https://new.example.com/a/b?x=1&y=%20", "https://xn--bcher-kva.example/"} {
		if err := ok.Validate(); err != nil {
			t.Errorf("%q refused: %v", ok, err)
		}
	}
	for _, bad := range []RedirectURL{
		"", "new.example.com", "ftp://new.example.com", "https://New.example.com", "https://{env.X}", "https://a.example.com/{x}",
		"https://a.example.com/#frag", "https://a.example.com/ b", "https://user@a.example.com", "https://a.example.com:0",
		"https://a.example.com:70000", "https://localhost", "javascript:alert(1)", "https://a.example.com\n",
		RedirectURL("https://a.example.com/" + strings.Repeat("a", 2048)),
	} {
		if err := bad.Validate(); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestRouteRulesValidation(t *testing.T) {
	wl := WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7")
	up := []RouteUpstream{{Workload: wl, Port: 3000}}
	fa := ForwardAuth{URL: "https://dash.example.com/auth/preview"}
	manyPaths := make([]RoutePath, MaxRoutePaths+1)
	for i := range manyPaths {
		manyPaths[i] = RoutePath{Prefix: RoutePathPrefix("/p" + string(rune('a'+i)))}
	}
	manyRanges := make([]AccessPrefix, MaxRouteAllowFrom+1)
	for i := range manyRanges {
		manyRanges[i] = AccessPrefix("203.0." + strconv.Itoa(i) + ".0/24")
	}
	cases := map[string]struct {
		mutate func(r *RouteSpec)
		ok     bool
	}{
		"redirect": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://new.example.com", Status: 301}
		}, true},
		"redirect with headers": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://n.example.com", Status: 308}
			r.Headers = map[HeaderName]string{"Strict-Transport-Security": "max-age=60"}
		}, true},
		"redirect with upstreams": {func(r *RouteSpec) { r.Redirect = &RouteRedirect{URL: "https://new.example.com", Status: 301} }, false},
		"redirect status 302": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://new.example.com", Status: 302}
		}, false},
		"redirect and stopped": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Stopped = true
			r.Redirect = &RouteRedirect{URL: "https://n.example.com", Status: 301}
		}, false},
		"redirect and protection": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Protection = &RouteProtection{ForwardAuth: fa}
			r.Redirect = &RouteRedirect{URL: "https://n.example.com", Status: 301}
		}, false},
		"redirect and paths": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Paths = []RoutePath{{Prefix: "/api"}}
			r.Redirect = &RouteRedirect{URL: "https://n.example.com", Status: 301}
		}, false},
		"keepPath with slash": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://n.example.com/", Status: 301, KeepPath: true}
		}, false},
		"keepPath with query": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://n.example.com/a?b", Status: 301, KeepPath: true}
		}, false},
		"path":                   {func(r *RouteSpec) { r.Paths = []RoutePath{{Prefix: "/api", Upstreams: up, Strip: true}} }, true},
		"path without upstreams": {func(r *RouteSpec) { r.Paths = []RoutePath{{Prefix: "/api"}} }, true},
		"path unknown workload": {func(r *RouteSpec) {
			r.Paths = []RoutePath{{Prefix: "/api", Upstreams: []RouteUpstream{{Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ", Port: 1}}}}
		}, false},
		"path bad service":        {func(r *RouteSpec) { r.Paths = []RoutePath{{Prefix: "/api", Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9N2"}} }, false},
		"duplicate prefix":        {func(r *RouteSpec) { r.Paths = []RoutePath{{Prefix: "/api"}, {Prefix: "/api"}} }, false},
		"too many paths":          {func(r *RouteSpec) { r.Paths = manyPaths }, false},
		"paths on stopped":        {func(r *RouteSpec) { r.Upstreams = nil; r.Stopped = true; r.Paths = []RoutePath{{Prefix: "/api"}} }, false},
		"maintenance":             {func(r *RouteSpec) { r.Upstreams = nil; r.Maintenance = true }, true},
		"maintenance upstreams":   {func(r *RouteSpec) { r.Maintenance = true }, false},
		"maintenance and stopped": {func(r *RouteSpec) { r.Upstreams = nil; r.Maintenance = true; r.Stopped = true }, false},
		"maintenance paths":       {func(r *RouteSpec) { r.Upstreams = nil; r.Maintenance = true; r.Paths = []RoutePath{{Prefix: "/api"}} }, false},
		"maintenance redirect": {func(r *RouteSpec) {
			r.Upstreams = nil
			r.Maintenance = true
			r.Redirect = &RouteRedirect{URL: "https://n.example.com", Status: 301}
		}, false},
		"allowFrom":               {func(r *RouteSpec) { r.AllowFrom = []AccessPrefix{"203.0.113.7/32", "2001:db8::/48"} }, true},
		"allowFrom wide":          {func(r *RouteSpec) { r.AllowFrom = []AccessPrefix{"0.0.0.0/0"} }, false},
		"allowFrom link-local":    {func(r *RouteSpec) { r.AllowFrom = []AccessPrefix{"169.254.169.254/32"} }, false},
		"allowFrom not canonical": {func(r *RouteSpec) { r.AllowFrom = []AccessPrefix{"203.0.113.7/24"} }, false},
		"allowFrom duplicate":     {func(r *RouteSpec) { r.AllowFrom = []AccessPrefix{"203.0.113.7/32", "203.0.113.7/32"} }, false},
		"allowFrom too many":      {func(r *RouteSpec) { r.AllowFrom = manyRanges }, false},
		"except": {func(r *RouteSpec) {
			r.Protection = &RouteProtection{ForwardAuth: fa, Except: []RoutePathPrefix{"/api/webhooks"}}
		}, true},
		"except dot segment": {func(r *RouteSpec) {
			r.Protection = &RouteProtection{ForwardAuth: fa, Except: []RoutePathPrefix{"/api/.."}}
		}, false},
		"except duplicate": {func(r *RouteSpec) {
			r.Protection = &RouteProtection{ForwardAuth: fa, Except: []RoutePathPrefix{"/a", "/a"}}
		}, false},
		"header CORS":               {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"Access-Control-Allow-Origin": "*"} }, true},
		"header set-cookie":         {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"set-cookie": "a=b"} }, false},
		"header hop-by-hop":         {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"Transfer-Encoding": "chunked"} }, false},
		"header launchroom":         {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"X-Launchroom-Ray": "x"} }, false},
		"header request id":         {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"X-Request-Id": "x"} }, false},
		"header value placeholder":  {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"Cache-Control": "{env.X}"} }, false},
		"header value control char": {func(r *RouteSpec) { r.Headers = map[HeaderName]string{"Cache-Control": "a\r\nb"} }, false},
	}
	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			s := validNodeState(t)
			r := &s.Routes[0]
			r.Headers, r.RedirectWWWTo, r.Hosts = nil, "", r.Hosts[:1]
			tc.mutate(r)
			err := s.Validate()
			if tc.ok && err != nil {
				t.Fatalf("refused: %v", err)
			}
			if !tc.ok && err == nil {
				t.Fatal("accepted")
			}
		})
	}
}

func TestDeniedResponseHeaders(t *testing.T) {
	for _, n := range []string{"Set-Cookie", "SET-COOKIE", "connection", "X-Launchroom-Bypass", "x-launchroom-anything", "Location"} {
		if !DeniedResponseHeader(n) {
			t.Errorf("%s allowed", n)
		}
	}
	for _, n := range []string{"Cache-Control", "Content-Security-Policy", "Access-Control-Allow-Origin", "X-Robots-Tag", "Strict-Transport-Security", "X-Launchroom"} {
		if DeniedResponseHeader(n) {
			t.Errorf("%s denied", n)
		}
	}
	v := ProtocolVocabulary()
	if !slices.IsSorted(v.DeniedResponseHeaders) || !slices.Contains(v.DeniedResponseHeaders, "x-launchroom-*") || !slices.Contains(v.DeniedResponseHeaders, "set-cookie") {
		t.Errorf("vocabulary %v", v.DeniedResponseHeaders)
	}
	for _, k := range []string{"routePathPrefix", "redirectUrl", "accessPrefix"} {
		if v.Grammars[k] == "" {
			t.Errorf("grammar %s missing", k)
		}
	}
	for k, want := range map[string]int{"routePaths": 16, "routeAllowFrom": 64, "routeHeaders": 32, "protectionExceptions": 16, "headerValueBytes": 1024} {
		if v.Limits[k] != want {
			t.Errorf("limit %s = %d, want %d", k, v.Limits[k], want)
		}
	}
	for _, f := range []string{"NodeState.routes[].redirect", "NodeState.routes[].paths", "NodeState.routes[].allowFrom", "NodeState.routes[].protection.except"} {
		if v.FieldFeatures[f] != FeatureRouteRules {
			t.Errorf("field feature %s = %q", f, v.FieldFeatures[f])
		}
	}
	if v.FieldFeatures["NodeState.routes[].paths[].service"] != FeatureRequestTrace {
		t.Error("paths[].service needs requestTrace")
	}
}
