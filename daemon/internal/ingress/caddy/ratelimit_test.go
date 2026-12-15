package caddy

import (
	"encoding/json"
	"net/netip"
	"slices"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

var cfRanges = []netip.Prefix{netip.MustParsePrefix("173.245.48.0/20"), netip.MustParsePrefix("2400:cb00::/32")}

func rateLimitedRoute(mode state.RateLimitMode) Route {
	return Route{Spec: state.RouteSpec{
		ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Hosts: []state.Hostname{"shop.example.com"}, TLS: state.TLSACME,
		Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}},
		AllowFrom: []state.AccessPrefix{"203.0.113.0/24"},
		RateLimit: &state.RouteRateLimit{
			Mode: mode,
			Rules: []state.RateLimitRule{
				{Requests: 600, WindowSeconds: 60},
				{Prefix: "/login", Requests: 10, WindowSeconds: 60},
			},
			Except: []state.RoutePathPrefix{"/health"},
		},
	}, Dial: []string{"10.231.4.5:3000"}}
}

// TestRenderCloudflareAndRateLimit pins the trust settings, the allow-list
// on client_ip and both rate limit modes (D147).
func TestRenderCloudflareAndRateLimit(t *testing.T) {
	for name, mode := range map[string]state.RateLimitMode{"ratelimit-block": state.RateLimitBlock, "ratelimit-log": state.RateLimitLog} {
		t.Run(name, func(t *testing.T) {
			opts := renderOpts
			opts.CloudflareRanges = cfRanges
			opts.RateLimit = true
			opts.AccessLogAddress = "127.0.0.1:2022"
			cfg, err := Render([]Route{rateLimitedRoute(mode)}, opts)
			if err != nil {
				t.Fatal(err)
			}
			golden(t, name, cfg)
			negotiated(t, cfg)
		})
	}
}

func decodeConfig(t *testing.T, cfg []byte) map[string]any {
	t.Helper()
	var m map[string]any
	if err := json.Unmarshal(cfg, &m); err != nil {
		t.Fatal(err)
	}
	return m
}

func servers(t *testing.T, cfg []byte) map[string]any {
	t.Helper()
	return decodeConfig(t, cfg)["apps"].(map[string]any)["http"].(map[string]any)["servers"].(map[string]any)
}

func TestCloudflareTrustIsServerWide(t *testing.T) {
	opts := renderOpts
	opts.CloudflareRanges = cfRanges
	cfg, err := Render([]Route{rateLimitedRoute(state.RateLimitBlock)}, opts)
	if err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{serverHTTPS, serverHTTP} {
		s := servers(t, cfg)[name].(map[string]any)
		tp, _ := s["trusted_proxies"].(map[string]any)
		if tp["source"] != "static" || len(tp["ranges"].([]any)) != 2 {
			t.Errorf("%s trusted_proxies = %v", name, s["trusted_proxies"])
		}
		hdrs, _ := s["client_ip_headers"].([]any)
		// Only CF-Connecting-IP: never X-Forwarded-For, which Cloudflare
		// appends to whatever the client sent.
		if len(hdrs) != 1 || hdrs[0] != CloudflareClientIPHeader {
			t.Errorf("%s client_ip_headers = %v", name, hdrs)
		}
		if _, strict := s["trusted_proxies_strict"]; strict {
			t.Errorf("%s: strict parsing is for multi-value headers", name)
		}
	}
	// Without ranges (LR_CLOUDFLARE_IPS=off) no proxy is trusted.
	opts.CloudflareRanges = nil
	cfg, err = Render([]Route{rateLimitedRoute(state.RateLimitBlock)}, opts)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(cfg), "trusted_proxies") || strings.Contains(string(cfg), "client_ip_headers") {
		t.Error("trust rendered without ranges")
	}
}

// TestForwardedHeadersAreSetNotAppended: every proxy, the app's, a path's
// and forward auth's, overwrites X-Forwarded-For/-Proto/-Host with what the
// edge resolved, so a value a client sent through Cloudflare never reaches
// an app or the dashboard's preview check.
func TestForwardedHeadersAreSetNotAppended(t *testing.T) {
	opts := renderOpts
	opts.CloudflareRanges = cfRanges
	opts.ForwardAuthOrigins = []string{"https://dash.example.com:443"}
	r := rateLimitedRoute(state.RateLimitBlock)
	r.Spec.Protection = &state.RouteProtection{ForwardAuth: state.ForwardAuth{URL: "https://dash.example.com/auth/preview"}}
	r.Spec.Paths = []state.RoutePath{{Prefix: "/api", Upstreams: []state.RouteUpstream{{Workload: wlB, Port: 8080}}}}
	r.PathDial = [][]string{{"10.231.4.6:8080"}}
	cfg, err := Render([]Route{r}, opts)
	if err != nil {
		t.Fatal(err)
	}
	var proxies []map[string]any
	var walk func(v any)
	walk = func(v any) {
		switch x := v.(type) {
		case map[string]any:
			if x["handler"] == "reverse_proxy" {
				proxies = append(proxies, x)
			}
			for _, c := range x {
				walk(c)
			}
		case []any:
			for _, c := range x {
				walk(c)
			}
		}
	}
	walk(servers(t, cfg)[serverHTTPS])
	if len(proxies) != 3 {
		t.Fatalf("found %d proxies, want app, path and forward auth", len(proxies))
	}
	for i, p := range proxies {
		req := p["headers"].(map[string]any)["request"].(map[string]any)
		// Forwarded, X-Forwarded-Port and -Prefix aren't resolved by the
		// edge: a client's value is deleted, never passed on (INGRESS-3).
		del, _ := req["delete"].([]any)
		for _, name := range []string{"Forwarded", "X-Forwarded-Port", "X-Forwarded-Prefix"} {
			if !slices.Contains(del, any(name)) {
				t.Errorf("proxy %d keeps a client's %s: delete %v", i, name, del)
			}
		}
		set := req["set"].(map[string]any)
		for _, name := range spoofableForwardedHeaders {
			if _, ok := set[name]; ok {
				t.Errorf("proxy %d sets and deletes %s", i, name)
			}
		}
		for name, want := range map[string]string{
			"X-Forwarded-For": "{http.vars.client_ip}", "X-Forwarded-Proto": "{http.request.scheme}", "X-Forwarded-Host": "{http.request.hostport}",
		} {
			if got, _ := set[name].([]any); len(got) != 1 || got[0] != want {
				t.Errorf("proxy %d: %s = %v, want %s", i, name, set[name], want)
			}
		}
	}
}

func TestAllowListMatchesTheResolvedClient(t *testing.T) {
	cfg, err := Render([]Route{rateLimitedRoute(state.RateLimitBlock)}, renderOpts)
	if err != nil {
		t.Fatal(err)
	}
	s := string(cfg)
	if !strings.Contains(s, `"client_ip": {`) || strings.Contains(s, `"remote_ip": {
                            "ranges": [
                              "203.0.113.0/24"`) {
		t.Fatal("the allow-list must match client_ip, never remote_ip")
	}
}

func TestRateLimitNeedsTheModule(t *testing.T) {
	opts := renderOpts
	opts.AccessLogAddress = "127.0.0.1:2022"
	cfg, err := Render([]Route{rateLimitedRoute(state.RateLimitBlock)}, opts)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(cfg), rateLimitHandler) || strings.Contains(string(cfg), "lr_rl") {
		t.Fatal("rate limit rendered for a Caddy without the module")
	}
	if !RateLimitSupported(map[string]string{LabelRateLimit: "1"}) || RateLimitSupported(map[string]string{LabelRateLimit: "2"}) || RateLimitSupported(nil) {
		t.Fatal("label check")
	}
}

func TestRateLimitRoutes(t *testing.T) {
	opts := renderOpts
	opts.RateLimit = true
	block := opts.rateLimitRoutes(rateLimitedRoute(state.RateLimitBlock).Spec)
	if len(block) != 3 {
		t.Fatalf("block: %d entries, want two rules and the 429 page", len(block))
	}
	login := block[1].(obj)
	h := login["handle"].([]any)[0].(obj)
	if h["zone"] != "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9/1/10/60" || h["requests"] != 10 || h["window_seconds"] != 60 || h["log_only"] != nil {
		t.Errorf("login rule handler %v", h)
	}
	m := login["match"].([]any)[0].(obj)
	if p := m["path"].([]string); len(p) != 2 || p[0] != "/login" || p[1] != "/login/*" {
		t.Errorf("login rule path %v", m["path"])
	}
	if _, ok := m["not"]; !ok {
		t.Error("exceptions not applied to the rule")
	}
	page := block[2].(obj)
	if page["terminal"] != true || !strings.Contains(string(mustJSON(t, page)), `"status_code":429`) {
		t.Errorf("page %v", page)
	}
	logOnly := opts.rateLimitRoutes(rateLimitedRoute(state.RateLimitLog).Spec)
	if len(logOnly) != 2 || logOnly[0].(obj)["handle"].([]any)[0].(obj)["log_only"] != true {
		t.Fatalf("log only: %v", logOnly)
	}
	if strings.Contains(string(mustJSON(t, logOnly)), "429") {
		t.Fatal("log only must never answer 429")
	}
}

// TestCloudflareHeaderDroppedFromOthers: only a request from Cloudflare's
// ranges keeps CF-Connecting-IP; without ranges nobody does.
func TestCloudflareHeaderDroppedFromOthers(t *testing.T) {
	opts := renderOpts
	opts.CloudflareRanges = cfRanges
	drop := opts.dropCloudflareHeader()
	if got := string(mustJSON(t, drop)); !strings.Contains(got, `"not":[{"remote_ip":{"ranges":["173.245.48.0/20","2400:cb00::/32"]}}]`) || !strings.Contains(got, `"delete":["CF-Connecting-IP"]`) {
		t.Errorf("with ranges: %s", got)
	}
	opts.CloudflareRanges = nil
	if drop := opts.dropCloudflareHeader(); drop["match"] != nil {
		t.Errorf("without ranges the header is dropped from every request: %v", drop)
	}
}
