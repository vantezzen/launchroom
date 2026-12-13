//go:build integration

package integration

import (
	"context"
	"crypto/tls"
	"net"
	"net/http"
	"net/netip"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	cfClosedHost = "closed.localhost"
	cfLimitHost  = "limit.localhost"
	cfLogHost    = "limitlog.localhost"
	cfVisitor    = "198.51.100.7"
)

// otherAddress is a non-loopback IPv4 address of this host: a request
// dialled to it arrives from that address, outside the test's "Cloudflare"
// range (loopback).
func otherAddress(t *testing.T) netip.Addr {
	t.Helper()
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		t.Fatal(err)
	}
	for _, a := range addrs {
		if p, err := netip.ParsePrefix(a.String()); err == nil && p.Addr().Is4() && !p.Addr().IsLoopback() {
			return p.Addr()
		}
	}
	t.Skip("no non-loopback IPv4 address to send untrusted requests from")
	return netip.Addr{}
}

func clientVia(addr string) *http.Client {
	return &http.Client{
		Timeout:       15 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport: &http.Transport{
			Proxy: nil, DisableKeepAlives: true,
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true, MinVersion: tls.VersionTLS12}, //nolint:gosec // internal CA in tests
			DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
				var d net.Dialer
				return d.DialContext(ctx, network, net.JoinHostPort(addr, "443"))
			},
		},
	}
}

// TestCloudflareTrustAndRateLimit (D147): loopback plays Cloudflare's
// range. A request from it names the visitor in CF-Connecting-IP and the
// app, the allow-list, the web firewall and the rate limit all see that
// visitor; the app gets one X-Forwarded-For value and this edge's
// X-Forwarded-Host whatever the request carried. The same header from any
// other address is ignored. A rate limit in Block answers 429 with
// Retry-After and the 429 page, its exceptions and other visitors pass, Log
// only never blocks, and both are counted in the request metrics.
func TestCloudflareTrustAndRateLimit(t *testing.T) {
	other := otherAddress(t)
	w := setupWafEdgeWith(t, nil, caddy.Options{CloudflareRanges: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")}})
	ns, wl := w.nodeState(t, 1, true, true)
	ns.System.Caddy.Image = w.image
	up := []state.RouteUpstream{{Workload: wl, Port: 8080}}
	ns.Routes[0].Waf = &state.RouteWaf{Mode: state.WafModeBlock}
	ns.Routes = append(ns.Routes,
		state.RouteSpec{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9C1", Hosts: []state.Hostname{cfClosedHost}, TLS: state.TLSInternal, Upstreams: up,
			AllowFrom: []state.AccessPrefix{"198.51.100.0/24"}},
		state.RouteSpec{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9C2", Hosts: []state.Hostname{cfLimitHost}, TLS: state.TLSInternal, Upstreams: up,
			RateLimit: &state.RouteRateLimit{Mode: state.RateLimitBlock,
				Rules:  []state.RateLimitRule{{Prefix: "/login", Requests: 2, WindowSeconds: 60}},
				Except: []state.RoutePathPrefix{"/login/health"}}},
		state.RouteSpec{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9C3", Hosts: []state.Hostname{cfLogHost}, TLS: state.TLSInternal, Upstreams: up,
			RateLimit: &state.RouteRateLimit{Mode: state.RateLimitLog, Rules: []state.RateLimitRule{{Requests: 1, WindowSeconds: 60}}}},
	)
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	w.col.SetRoutes(ns.Routes)
	w.access.SetRoutes(ns.Routes)
	converge(t, w.env, ns, func() bool {
		_, _, ing := w.rec.Snapshot()
		return status(w.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	feats := w.ingress.Features()
	if !slices.Contains(feats, state.FeatureCloudflareTrust) || !slices.Contains(feats, state.FeatureRateLimit) {
		t.Fatalf("features = %v, want cloudflareTrust and rateLimit", feats)
	}
	cf := clientVia("127.0.0.1")
	direct := clientVia(other.String())
	w.waitServing(t, edgeClient(false), testHost, cfLimitHost, cfLogHost)

	spoof := map[string]string{
		caddy.CloudflareClientIPHeader: cfVisitor,
		"X-Forwarded-For":              "6.6.6.6",
		"X-Forwarded-Host":             "evil.example.com",
		"X-Real-IP":                    "6.6.6.7",
	}
	// From "Cloudflare": the app sees the visitor once, and this edge's host.
	code, _, body, err := do(t, cf, http.MethodGet, "https://"+testHost+"/", "", spoof)
	if err != nil || code != 200 {
		t.Fatalf("through cloudflare: %d %v", code, err)
	}
	for name, want := range map[string]string{"X-Forwarded-For": cfVisitor, "X-Real-Ip": cfVisitor, "X-Forwarded-Host": testHost} {
		if got := echoedHeader(body, name); got != want {
			t.Errorf("through cloudflare: the app got %s %q, want %q:\n%s", name, got, want, body)
		}
	}
	for _, leak := range []string{"6.6.6.6", "6.6.6.7", "evil.example.com"} {
		if strings.Contains(body, leak) {
			t.Errorf("through cloudflare: %q reached the app:\n%s", leak, body)
		}
	}
	// From anywhere else the header names nobody: the connection's address
	// counts, and the header doesn't reach the app either.
	code, _, body, err = do(t, direct, http.MethodGet, "https://"+testHost+"/", "", spoof)
	if err != nil || code != 200 || echoedHeader(body, "X-Forwarded-For") != other.String() || strings.Contains(body, cfVisitor) {
		t.Fatalf("direct with a spoofed header: %d %v\n%s", code, err, body)
	}

	// The allow-list matches the visitor, not the proxy, and can't be spoofed.
	for name, c := range map[string]struct {
		client  *http.Client
		visitor string
		want    int
	}{
		"visitor inside":         {cf, cfVisitor, 200},
		"visitor outside":        {cf, "203.0.113.1", 403},
		"spoofed from elsewhere": {direct, cfVisitor, 403},
	} {
		code, _, _, err := do(t, c.client, http.MethodGet, "https://"+cfClosedHost+"/", "", map[string]string{caddy.CloudflareClientIPHeader: c.visitor})
		if err != nil || code != c.want {
			t.Errorf("allow-list, %s: %d %v, want %d", name, code, err, c.want)
		}
	}

	// Rate limit (Block): two sign-in requests per visitor, the third is 429.
	visitor := func(ip string) map[string]string {
		return map[string]string{caddy.CloudflareClientIPHeader: ip, "Accept": "text/html"}
	}
	for i := range 2 {
		if code, _, _, err := do(t, cf, http.MethodPost, "https://"+cfLimitHost+"/login", "", visitor(cfVisitor)); err != nil || code != 200 {
			t.Fatalf("sign-in %d: %d %v", i+1, code, err)
		}
	}
	code, hdr, body, err := do(t, cf, http.MethodPost, "https://"+cfLimitHost+"/login", "", visitor(cfVisitor))
	if err != nil || code != http.StatusTooManyRequests || hdr.Get("Retry-After") != "30" || !strings.Contains(body, "<h1>Too many requests</h1>") || strings.Contains(body, "Hostname:") {
		t.Fatalf("third sign-in: %d Retry-After %q %v\n%s", code, hdr.Get("Retry-After"), err, body)
	}
	// Case and dot segments don't get around it.
	for _, p := range []string{"/LOGIN", "/x/../login"} {
		if code, _, _, _ := do(t, cf, http.MethodPost, "https://"+cfLimitHost+p, "", visitor(cfVisitor)); code != http.StatusTooManyRequests {
			t.Errorf("%s: %d, want 429", p, code)
		}
	}
	// Another visitor behind the same proxy, other paths and exceptions pass.
	if code, _, _, _ := do(t, cf, http.MethodPost, "https://"+cfLimitHost+"/login", "", visitor("198.51.100.8")); code != 200 {
		t.Errorf("other visitor: %d", code)
	}
	if code, _, _, _ := do(t, cf, http.MethodGet, "https://"+cfLimitHost+"/products", "", visitor(cfVisitor)); code != 200 {
		t.Errorf("other path: %d", code)
	}
	for i := range 4 {
		if code, _, _, _ := do(t, cf, http.MethodGet, "https://"+cfLimitHost+"/login/health", "", visitor(cfVisitor)); code != 200 {
			t.Errorf("exception %d: %d", i+1, code)
		}
	}
	// Log only never blocks.
	for i := range 3 {
		if code, hdr, _, err := do(t, cf, http.MethodGet, "https://"+cfLogHost+"/", "", visitor(cfVisitor)); err != nil || code != 200 || hdr.Get("Retry-After") != "" {
			t.Errorf("log only %d: %d %v", i+1, code, err)
		}
	}

	// The web firewall sees the visitor too (coraza-caddy reads client_ip).
	attack := "/api/products/42?id=1%27%20OR%20%271%27=%271"
	if code, _, _, _ := do(t, cf, http.MethodGet, "https://"+testHost+attack, "", map[string]string{caddy.CloudflareClientIPHeader: cfVisitor}); code != http.StatusForbidden {
		t.Fatalf("firewall: %d", code)
	}
	var network state.ClientNetwork
	for deadline := time.Now().Add(30 * time.Second); network == "" && time.Now().Before(deadline); {
		time.Sleep(time.Second)
		w.offset.Add(int64(state.WafWindow + 2*time.Minute))
		w.col.Roll()
		for _, s := range w.col.Pending() {
			for _, ev := range s.Events {
				network = ev.ClientNetwork
			}
		}
		w.col.Ack(w.col.Pending())
	}
	if network != "198.51.100.0/24" {
		t.Errorf("firewall event network %q, want the visitor's 198.51.100.0/24", network)
	}

	// Request metrics count limited and detected requests per route.
	var limited, detected int64
	for deadline := time.Now().Add(20 * time.Second); (limited < 3 || detected < 2) && time.Now().Before(deadline); {
		time.Sleep(500 * time.Millisecond)
		w.offset.Add(int64(time.Minute))
		w.access.Roll()
		pending := w.access.Pending()
		for _, r := range pending {
			switch r.Route {
			case ns.Routes[2].ID:
				limited += r.RateLimited
			case ns.Routes[3].ID:
				detected += r.RateDetected
			}
		}
		w.access.Ack(pending)
	}
	// waitServing's own requests may add detected ones (another visitor).
	if limited != 3 || detected < 2 {
		t.Errorf("request metrics: %d limited, %d detected; want 3 and at least 2", limited, detected)
	}
}

// echoedHeader is a request header's value as the whoami app echoes it
// ("Name: value" lines); "" when absent.
func echoedHeader(body, name string) string {
	for line := range strings.Lines(body) {
		if v, ok := strings.CutPrefix(line, name+": "); ok {
			return strings.TrimRight(v, "\r\n")
		}
	}
	return ""
}
