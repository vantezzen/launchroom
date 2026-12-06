package cronrequest

import (
	"context"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type seen struct {
	mu      sync.Mutex
	method  string
	uri     string
	host    string
	headers http.Header
	body    string
	length  int64
}

func server(t *testing.T, h http.HandlerFunc) (*httptest.Server, netip.AddrPort, *seen) {
	t.Helper()
	s := &seen{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		s.mu.Lock()
		s.method, s.uri, s.host, s.headers, s.body, s.length = r.Method, r.RequestURI, r.Host, r.Header.Clone(), string(b), r.ContentLength
		s.mu.Unlock()
		h(w, r)
	}))
	t.Cleanup(srv.Close)
	addr := netip.MustParseAddrPort(strings.TrimPrefix(srv.URL, "http://"))
	return srv, addr, s
}

func TestDoGetWithHeadersAndHost(t *testing.T) {
	_, addr, s := server(t, func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/html")
		_, _ = io.WriteString(w, "<html><body><h1>Done</h1><script>x()</script> cleaned 12</body></html>")
	})
	res := Do(t.Context(), Request{
		Addr: addr, Method: state.CronRequestGet, Path: "/api/cron/clean?batch=5&x=%2F", Host: "shop.example.com",
		Headers: map[string]secret.Secret{"Authorization": "Bearer s3cret"}, Timeout: 5 * time.Second,
	})
	if res.Status != 200 || !res.Succeeded() || res.Error != "" || res.TimedOut {
		t.Fatalf("result %+v", res)
	}
	if res.Body != "Done cleaned 12" {
		t.Fatalf("body %q", res.Body)
	}
	if s.method != http.MethodGet || s.uri != "/api/cron/clean?batch=5&x=%2F" || s.host != "shop.example.com" {
		t.Fatalf("seen %+v", s)
	}
	if s.headers.Get("Authorization") != "Bearer s3cret" || s.headers.Get("User-Agent") != UserAgent ||
		s.headers.Get("X-Forwarded-Proto") != "https" || s.headers.Get("X-Forwarded-Host") != "shop.example.com" {
		t.Fatalf("headers %v", s.headers)
	}
}

func TestDoPostHasAnEmptyBody(t *testing.T) {
	_, addr, s := server(t, func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusNoContent) })
	res := Do(t.Context(), Request{Addr: addr, Method: state.CronRequestPost, Path: "/hook", Timeout: 5 * time.Second})
	if res.Status != 204 || !res.Succeeded() {
		t.Fatalf("result %+v", res)
	}
	if s.method != http.MethodPost || s.body != "" || s.length != 0 || s.headers.Get("Content-Length") != "0" {
		t.Fatalf("seen %+v", s)
	}
	if s.host != addr.String() {
		t.Fatalf("host %q, want the address", s.host)
	}
}

func TestDoDoesNotFollowRedirects(t *testing.T) {
	_, addr, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "http://169.254.169.254/latest", http.StatusFound)
	})
	res := Do(t.Context(), Request{Addr: addr, Method: state.CronRequestGet, Path: "/", Timeout: 5 * time.Second})
	if res.Status != http.StatusFound || res.Succeeded() {
		t.Fatalf("result %+v", res)
	}
}

func TestDoReportsFailures(t *testing.T) {
	_, addr, _ := server(t, func(w http.ResponseWriter, _ *http.Request) {
		http.Error(w, strings.Repeat("boom ", 2000), http.StatusInternalServerError)
	})
	res := Do(t.Context(), Request{Addr: addr, Method: state.CronRequestGet, Path: "/", Timeout: 5 * time.Second})
	if res.Status != 500 || res.Succeeded() || len(res.Body) > state.MaxProbeBody || !strings.HasPrefix(res.Body, "boom") {
		t.Fatalf("result %+v", res)
	}

	// Connection refused: a port nothing listens on.
	l, err := (&net.ListenConfig{}).Listen(t.Context(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	closed := netip.MustParseAddrPort(l.Addr().String())
	_ = l.Close()
	res = Do(t.Context(), Request{Addr: closed, Method: state.CronRequestGet, Path: "/", Timeout: 5 * time.Second})
	if res.Status != 0 || res.Error != "connection refused" {
		t.Fatalf("refused: %+v", res)
	}
}

func TestDoTimesOut(t *testing.T) {
	release := make(chan struct{})
	_, addr, _ := server(t, func(http.ResponseWriter, *http.Request) {
		select {
		case <-release:
		case <-time.After(10 * time.Second):
		}
	})
	t.Cleanup(func() { close(release) }) // runs before the server closes
	res := Do(t.Context(), Request{Addr: addr, Method: state.CronRequestGet, Path: "/slow", Timeout: 200 * time.Millisecond})
	if !res.TimedOut || res.Status != 0 || !strings.Contains(res.Error, "no answer within 200ms") || res.DurationMs < 150 {
		t.Fatalf("result %+v", res)
	}
	ctx, cancel := context.WithCancel(t.Context())
	cancel()
	if res := Do(ctx, Request{Addr: addr, Method: state.CronRequestGet, Path: "/", Timeout: time.Second}); res.TimedOut || res.Error == "" {
		t.Fatalf("cancelled: %+v", res)
	}
}

func TestURLNeverChangesTheHost(t *testing.T) {
	addr := netip.MustParseAddrPort("10.231.4.2:3000")
	for _, p := range []state.HTTPPath{"//evil.example.com/x", "/x/../y", "/a@evil.example.com/", "/?u=http://evil/"} {
		u, err := URL(addr, p)
		if err != nil {
			continue
		}
		if u.Host != "10.231.4.2:3000" || !strings.HasPrefix(u.String(), "http://10.231.4.2:3000/") {
			t.Fatalf("%s → %s", p, u)
		}
	}
	if _, err := URL(addr, "//evil.example.com/x"); err == nil {
		t.Fatal("// path accepted")
	}
	if _, err := URL(addr, "no-slash"); err == nil {
		t.Fatal("relative path accepted")
	}
}
