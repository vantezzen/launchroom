package lrratelimit

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

var t0 = time.Date(2026, 12, 13, 10, 0, 0, 0, time.UTC)

func provisioned(t *testing.T, h *Handler) *Handler {
	t.Helper()
	if err := h.Provision(caddy.Context{}); err != nil {
		t.Fatalf("provision: %v", err)
	}
	t.Cleanup(func() { _ = h.Cleanup() })
	return h
}

// request is a request from remote with Caddy's vars; clientIP sets client_ip.
func request(remote, clientIP string) (*http.Request, map[string]any) {
	vars := map[string]any{}
	if clientIP != "" {
		vars[caddyhttp.ClientIPVarKey] = clientIP
	}
	r := httptest.NewRequestWithContext(context.Background(), http.MethodGet, "https://app.example.com/login", nil)
	r.RemoteAddr = remote
	return r.WithContext(context.WithValue(r.Context(), caddyhttp.VarsCtxKey, vars)), vars
}

type result struct {
	v          any
	retryAfter string
	next       bool
}

func serve(t *testing.T, hs []*Handler, remote, clientIP string) result {
	t.Helper()
	r, vars := request(remote, clientIP)
	w := httptest.NewRecorder()
	var reached bool
	var chain caddyhttp.Handler = caddyhttp.HandlerFunc(func(http.ResponseWriter, *http.Request) error {
		reached = true
		return nil
	})
	for i := len(hs) - 1; i >= 0; i-- {
		h, next := hs[i], chain
		chain = caddyhttp.HandlerFunc(func(w http.ResponseWriter, r *http.Request) error { return h.ServeHTTP(w, r, next) })
	}
	if err := chain.ServeHTTP(w, r); err != nil {
		t.Fatalf("serve: %v", err)
	}
	return result{v: vars[Var], retryAfter: w.Header().Get("Retry-After"), next: reached}
}

func at(t *testing.T, d time.Duration) {
	t.Helper()
	prev := now
	now = func() time.Time { return t0.Add(d) }
	t.Cleanup(func() { now = prev })
}

func TestBurstThenRate(t *testing.T) {
	at(t, 0)
	h := provisioned(t, &Handler{Zone: "rt_a/0", Requests: 10, WindowSeconds: 60})
	for i := range 10 {
		if res := serve(t, []*Handler{h}, "203.0.113.7:1000", ""); res.v != nil {
			t.Fatalf("request %d limited: %+v", i+1, res)
		}
	}
	res := serve(t, []*Handler{h}, "203.0.113.7:1000", "")
	if res.v != Limited || res.retryAfter != "6" || !res.next {
		t.Fatalf("11th request: %+v, want limited with Retry-After 6 (and the chain continues to the page route)", res)
	}
	// Another visitor isn't affected.
	if res := serve(t, []*Handler{h}, "203.0.113.8:1000", ""); res.v != nil {
		t.Fatalf("other visitor limited: %+v", res)
	}
	// Limited requests don't count: one interval later one more passes.
	at(t, 6*time.Second)
	if res := serve(t, []*Handler{h}, "203.0.113.7:1000", ""); res.v != nil {
		t.Fatalf("after the interval: %+v", res)
	}
	if res := serve(t, []*Handler{h}, "203.0.113.7:1000", ""); res.v != Limited {
		t.Fatalf("second after the interval: %+v", res)
	}
	// A whole window later the full burst is back.
	at(t, 2*time.Minute)
	for i := range 10 {
		if res := serve(t, []*Handler{h}, "203.0.113.7:1000", ""); res.v != nil {
			t.Fatalf("burst after the window, request %d: %+v", i+1, res)
		}
	}
}

func TestLogOnlyNeverLimits(t *testing.T) {
	at(t, 0)
	h := provisioned(t, &Handler{Zone: "rt_log/0", Requests: 1, WindowSeconds: 10, LogOnly: true})
	serve(t, []*Handler{h}, "203.0.113.7:1", "")
	res := serve(t, []*Handler{h}, "203.0.113.7:1", "")
	if res.v != Detected || res.retryAfter != "" || !res.next {
		t.Fatalf("log only: %+v, want detected without Retry-After", res)
	}
}

func TestClientIPIsTheVisitor(t *testing.T) {
	at(t, 0)
	h := provisioned(t, &Handler{Zone: "rt_cf/0", Requests: 1, WindowSeconds: 60})
	// Two visitors through the same Cloudflare address count apart.
	if res := serve(t, []*Handler{h}, "162.158.1.1:443", "198.51.100.1"); res.v != nil {
		t.Fatal(res)
	}
	if res := serve(t, []*Handler{h}, "162.158.1.1:443", "198.51.100.2"); res.v != nil {
		t.Fatalf("second visitor behind the same proxy limited: %+v", res)
	}
	if res := serve(t, []*Handler{h}, "162.158.9.9:443", "198.51.100.1"); res.v != Limited {
		t.Fatalf("first visitor through another proxy address: %+v, want limited", res)
	}
}

func TestIPv6CountsPerSlash64(t *testing.T) {
	at(t, 0)
	h := provisioned(t, &Handler{Zone: "rt_v6/0", Requests: 1, WindowSeconds: 60})
	serve(t, []*Handler{h}, "[2001:db8:1:2::1]:1", "")
	if res := serve(t, []*Handler{h}, "[2001:db8:1:2:ffff::9]:1", ""); res.v != Limited {
		t.Fatalf("same /64: %+v, want limited", res)
	}
	if res := serve(t, []*Handler{h}, "[2001:db8:1:3::1]:1", ""); res.v != nil {
		t.Fatalf("other /64: %+v", res)
	}
	if k, _ := VisitorKey(mustReq("[::ffff:203.0.113.9]:1")); k != "203.0.113.9" {
		t.Fatalf("IPv4-mapped key %q", k)
	}
}

func mustReq(remote string) *http.Request {
	r, _ := request(remote, "")
	return r
}

func TestRulesCombine(t *testing.T) {
	at(t, 0)
	site := provisioned(t, &Handler{Zone: "rt_c/0", Requests: 100, WindowSeconds: 60})
	login := provisioned(t, &Handler{Zone: "rt_c/1", Requests: 2, WindowSeconds: 60})
	strict := provisioned(t, &Handler{Zone: "rt_c/2", Requests: 1, WindowSeconds: 600, LogOnly: true})
	hs := []*Handler{site, login, strict}
	serve(t, hs, "203.0.113.7:1", "")
	serve(t, hs, "203.0.113.7:1", "")
	res := serve(t, hs, "203.0.113.7:1", "")
	// login limits (30 s), strict would only detect: limited wins and
	// Retry-After is login's.
	if res.v != Limited || res.retryAfter != "30" {
		t.Fatalf("combined: %+v, want limited with Retry-After 30", res)
	}
}

func TestZonesSurviveReloads(t *testing.T) {
	at(t, 0)
	old := provisioned(t, &Handler{Zone: "rt_r/0", Requests: 1, WindowSeconds: 60})
	serve(t, []*Handler{old}, "203.0.113.7:1", "")
	// The new config provisions before the old one is cleaned up.
	reloaded := provisioned(t, &Handler{Zone: "rt_r/0", Requests: 1, WindowSeconds: 60})
	if err := old.Cleanup(); err != nil {
		t.Fatal(err)
	}
	if res := serve(t, []*Handler{reloaded}, "203.0.113.7:1", ""); res.v != Limited {
		t.Fatalf("after a reload: %+v, want the counter kept", res)
	}
	// A changed rule starts afresh.
	changed := provisioned(t, &Handler{Zone: "rt_r/0", Requests: 2, WindowSeconds: 60})
	if res := serve(t, []*Handler{changed}, "203.0.113.7:1", ""); res.v != nil {
		t.Fatalf("changed rule: %+v", res)
	}
}

func TestBoundedVisitors(t *testing.T) {
	at(t, 0)
	prev := MaxKeys
	MaxKeys = tracked.Load() + 2
	t.Cleanup(func() { MaxKeys = prev })
	h := provisioned(t, &Handler{Zone: "rt_b/0", Requests: 1, WindowSeconds: 60})
	serve(t, []*Handler{h}, "203.0.113.1:1", "")
	serve(t, []*Handler{h}, "203.0.113.2:1", "")
	// Past the bound new visitors pass untracked (fail open)...
	serve(t, []*Handler{h}, "203.0.113.3:1", "")
	if res := serve(t, []*Handler{h}, "203.0.113.3:1", ""); res.v != nil {
		t.Fatalf("untracked visitor limited: %+v", res)
	}
	// ...known ones are still limited...
	if res := serve(t, []*Handler{h}, "203.0.113.1:1", ""); res.v != Limited {
		t.Fatalf("tracked visitor: %+v", res)
	}
	// ...and once their window passed they are swept and room is back.
	at(t, 2*time.Minute)
	serve(t, []*Handler{h}, "203.0.113.4:1", "")
	if res := serve(t, []*Handler{h}, "203.0.113.4:1", ""); res.v != Limited {
		t.Fatalf("after the sweep: %+v, want tracked again", res)
	}
}

func TestProvisionRefusesBadConfig(t *testing.T) {
	for name, h := range map[string]*Handler{
		"no zone":      {Requests: 1, WindowSeconds: 1},
		"zero":         {Zone: "z", Requests: 0, WindowSeconds: 1},
		"too many":     {Zone: "z", Requests: MaxRequests + 1, WindowSeconds: 1},
		"no window":    {Zone: "z", Requests: 1},
		"long window":  {Zone: "z", Requests: 1, WindowSeconds: MaxWindowSeconds + 1},
		"long zone id": {Zone: string(make([]byte, 201)), Requests: 1, WindowSeconds: 1},
	} {
		if err := h.Provision(caddy.Context{}); err == nil {
			t.Errorf("%s: provisioned", name)
		}
	}
}
