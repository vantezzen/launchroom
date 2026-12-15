package backup

import (
	"context"
	"crypto/tls"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strings"
	"sync"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// testResolve is the harness resolver: s3.example.com is public,
// rebind.example.com points at loopback, lan.example.com at the LAN.
func testResolve(_ context.Context, host string) ([]netip.Addr, error) {
	switch host {
	case "s3.example.com":
		return []netip.Addr{netip.MustParseAddr("203.0.113.10")}, nil
	case "rebind.example.com":
		return []netip.Addr{netip.MustParseAddr("203.0.113.10"), netip.MustParseAddr("127.0.0.1")}, nil
	case "lan.example.com":
		return []netip.Addr{netip.MustParseAddr("192.168.1.5")}, nil
	case "mesh.example.com":
		return []netip.Addr{netip.MustParseAddr("100.64.0.7")}, nil
	}
	return nil, errors.New("no such host")
}

func TestEndpointAddressRules(t *testing.T) {
	lan := []netip.Prefix{netip.MustParsePrefix("10.20.0.0/16")}
	for addr, want := range map[string][3]error{
		// public destination, private destination, LR_FIREWALL_ALLOW_PRIVATE
		"203.0.113.10":      {nil, nil, nil},
		"2001:db8::1":       {nil, nil, nil},
		"192.168.1.5":       {errEndpointPrivate, nil, errEndpointPrivate},
		"10.20.3.4":         {errEndpointPrivate, nil, nil},
		"100.64.0.7":        {errEndpointPrivate, nil, errEndpointPrivate},
		"fd7a:115c:a1e0::1": {errEndpointPrivate, nil, errEndpointPrivate},
		"127.0.0.1":         {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"::1":               {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"::ffff:127.0.0.1":  {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"169.254.169.254":   {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"fd00:ec2::254":     {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"fe80::1":           {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"0.0.0.0":           {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"224.0.0.1":         {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"64:ff9b::7f00:1":   {errEndpointReserved, errEndpointReserved, errEndpointReserved},
		"2002:7f00:1::":     {errEndpointReserved, errEndpointReserved, errEndpointReserved},
	} {
		a := netip.MustParseAddr(addr)
		for i, c := range []endpointCheck{{}, {private: true}, {remote: RemoteOptions{AllowPrivate: lan}}} {
			if got := c.allowed(a); !errors.Is(got, want[i]) {
				t.Errorf("%s case %d: %v, want %v", addr, i, got, want[i])
			}
		}
	}
}

// A destination that resolved to a public address when it was saved but
// to loopback now (DNS rebinding) never reaches restic.
func TestBackupRefusesReboundEndpoint(t *testing.T) {
	for host, want := range map[string]error{"rebind.example.com": errEndpointReserved, "lan.example.com": errEndpointPrivate, "nx.example.com": errEndpointResolve} {
		h := newHarness(t, nil)
		d := dest
		d.Endpoint = state.S3Endpoint("https://" + host)
		_, err := h.e.Snapshots(context.Background(), &state.BackupSnapshotsSpec{Destination: d}, creds)
		if !errors.Is(err, want) {
			t.Errorf("%s: err = %v, want %v", host, err, want)
		}
		if calls := h.calls(); len(calls) != 0 {
			t.Errorf("%s: restic ran: %v", host, calls)
		}
	}
	// The instance owner's override reaches the LAN, never loopback.
	h := newHarness(t, map[string]fakeStep{"snapshots": {Stdout: "[]"}})
	d := dest
	d.Endpoint, d.PrivateNetwork = "https://lan.example.com", true
	if _, err := h.e.Snapshots(context.Background(), &state.BackupSnapshotsSpec{Destination: d, Tags: []state.BackupTag{}}, creds); err != nil {
		t.Fatalf("private destination: %v", err)
	}
	if calls := h.calls(); len(calls) == 0 || !strings.Contains(strings.Join(calls[0].Env, " "), "HTTPS_PROXY=http://lr:") {
		t.Fatalf("restic not sent through the endpoint proxy: %+v", calls)
	}
}

func TestEndpointProxyPinsCheckedAddresses(t *testing.T) {
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { _, _ = io.WriteString(w, "bucket") }))
	defer srv.Close()
	var (
		mu      sync.Mutex
		dialled []string
	)
	seen := func() []string {
		mu.Lock()
		defer mu.Unlock()
		return append([]string(nil), dialled...)
	}
	check := endpointCheck{host: "example.com", remote: RemoteOptions{
		Resolve: func(ctx context.Context, host string) ([]netip.Addr, error) {
			if host == "example.com" {
				return []netip.Addr{netip.MustParseAddr("203.0.113.10")}, nil
			}
			return testResolve(ctx, host)
		},
		// Every allowed address is the test server.
		Dial: func(ctx context.Context, network, addr string) (net.Conn, error) {
			mu.Lock()
			dialled = append(dialled, addr)
			mu.Unlock()
			var d net.Dialer
			return d.DialContext(ctx, network, srv.Listener.Addr().String())
		},
	}}
	p, err := startEndpointProxy(context.Background(), check)
	if err != nil {
		t.Fatal(err)
	}
	defer p.Close()
	proxyURL, _ := url.Parse(strings.TrimPrefix(p.env(), "HTTPS_PROXY="))
	roots := srv.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs
	get := func(proxy *url.URL, target string) (string, error) {
		c := &http.Client{Transport: &http.Transport{Proxy: http.ProxyURL(proxy), TLSClientConfig: &tls.Config{RootCAs: roots, MinVersion: tls.VersionTLS12}}}
		req, _ := http.NewRequestWithContext(context.Background(), http.MethodGet, target, nil)
		res, err := c.Do(req)
		if err != nil {
			return "", err
		}
		defer func() { _ = res.Body.Close() }()
		b, err := io.ReadAll(res.Body)
		return string(b), err
	}

	body, err := get(proxyURL, "https://example.com/bucket")
	if err != nil {
		t.Fatal(err)
	}
	if d := seen(); body != "bucket" || len(d) != 1 || d[0] != "203.0.113.10:443" {
		t.Fatalf("body %q dialled %v", body, d)
	}

	// Rebound to loopback: refused at connect time, nothing dialled.
	if _, err := get(proxyURL, "https://rebind.example.com/"); err == nil {
		t.Fatal("rebound host reached")
	}
	if !errors.Is(p.refused(), errEndpointReserved) || len(seen()) != 1 {
		t.Fatalf("refused %v dialled %v", p.refused(), seen())
	}

	// Without the run's token the proxy is closed to other local processes.
	anon := *proxyURL
	anon.User = url.UserPassword("lr", "wrong")
	if _, err := get(&anon, "https://example.com/bucket"); err == nil || len(seen()) != 1 {
		t.Fatalf("proxy used without its token: %v %v", err, seen())
	}
}
