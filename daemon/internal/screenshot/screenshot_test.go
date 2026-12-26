package screenshot

import (
	"bufio"
	"context"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func openProxy(t *testing.T, p *Proxy) (*Session, string) {
	t.Helper()
	p.Listen = netip.MustParseAddrPort("127.0.0.1:0")
	s, err := p.Open(t.Context(), netip.MustParseAddr("127.0.0.1"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(s.Close)
	return s, s.Addr().String()
}

func dial(t *testing.T, addr string) net.Conn {
	t.Helper()
	var d net.Dialer
	c, err := d.DialContext(t.Context(), "tcp", addr)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = c.Close() })
	return c
}

func proxyGet(t *testing.T, proxy, target string) (int, string) {
	t.Helper()
	c := dial(t, proxy)
	_, _ = fmt.Fprintf(c, "GET %s HTTP/1.1\r\nHost: x\r\nProxy-Authorization: secret\r\n\r\n", target)
	res, err := http.ReadResponse(bufio.NewReader(c), nil)
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = res.Body.Close() }()
	b, _ := io.ReadAll(res.Body)
	return res.StatusCode, string(b)
}

// TestProxyRules (docs/09 R63): only public addresses unless the dev
// switch is on; only CONNECT to 443 and plain GETs to 80; proxy headers
// never reach the site.
func TestProxyRules(t *testing.T) {
	var gotAuth string
	site := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth = r.Header.Get("Proxy-Authorization")
		_, _ = io.WriteString(w, "hello")
	}))
	defer site.Close()
	sitePort := site.Listener.Addr().(*net.TCPAddr).Port

	// The default rules refuse loopback, whatever the port.
	s, addr := openProxy(t, &Proxy{Resolve: func(context.Context, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr("127.0.0.1")}, nil
	}})
	if code, _ := proxyGet(t, addr, "http://example.com/"); code != http.StatusBadGateway {
		t.Fatalf("loopback through the proxy: %d", code)
	}
	if r := s.Failure("example.com"); r != state.ScreenshotBlocked {
		t.Fatalf("failure = %q, want blocked", r)
	}
	for _, target := range []string{"http://example.com:8080/", "https://example.com/", "http://user:pw@example.com/"} {
		if code, _ := proxyGet(t, addr, target); code != http.StatusForbidden {
			t.Errorf("%s: %d, want 403", target, code)
		}
	}

	// Public addresses go through (dialled on the checked address).
	var dialled netip.AddrPort
	_, addr = openProxy(t, &Proxy{
		Resolve: func(context.Context, string) ([]netip.Addr, error) {
			return []netip.Addr{netip.MustParseAddr("10.0.0.5"), netip.MustParseAddr("93.184.216.34")}, nil
		},
		Dial: func(ctx context.Context, a netip.AddrPort) (net.Conn, error) {
			dialled = a
			var d net.Dialer
			return d.DialContext(ctx, "tcp", fmt.Sprintf("127.0.0.1:%d", sitePort))
		},
	})
	code, body := proxyGet(t, addr, "http://example.com/")
	if code != http.StatusOK || body != "hello" || dialled != netip.MustParseAddrPort("93.184.216.34:80") {
		t.Fatalf("public site: %d %q via %v", code, body, dialled)
	}
	if gotAuth != "" {
		t.Fatal("proxy headers reached the site")
	}
}

// TestProxyConnect: CONNECT tunnels to 443 only, from the capture's
// address only.
func TestProxyConnect(t *testing.T) {
	var lc net.ListenConfig
	echo, err := lc.Listen(t.Context(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = echo.Close() }()
	go func() {
		for {
			c, err := echo.Accept()
			if err != nil {
				return
			}
			go func() { defer func() { _ = c.Close() }(); _, _ = io.Copy(c, c) }()
		}
	}()
	_, addr := openProxy(t, &Proxy{
		AllowLocal: true,
		Never:      []netip.Prefix{netip.MustParsePrefix("10.232.3.0/24")},
		Dial: func(ctx context.Context, a netip.AddrPort) (net.Conn, error) {
			if a.Port() != 443 {
				return nil, fmt.Errorf("port %d", a.Port())
			}
			var d net.Dialer
			return d.DialContext(ctx, "tcp", echo.Addr().String())
		},
	})
	c := dial(t, addr)
	_, _ = fmt.Fprint(c, "CONNECT 127.0.0.1:443 HTTP/1.1\r\nHost: 127.0.0.1:443\r\n\r\nping")
	br := bufio.NewReader(c)
	line, _ := br.ReadString('\n')
	if !strings.Contains(line, "200") {
		t.Fatalf("CONNECT answered %q", line)
	}
	_, _ = br.ReadString('\n')
	buf := make([]byte, 4)
	_ = c.SetReadDeadline(time.Now().Add(5 * time.Second))
	if _, err := io.ReadFull(br, buf); err != nil || string(buf) != "ping" {
		t.Fatalf("tunnel: %q %v", buf, err)
	}

	for _, req := range []string{"CONNECT 127.0.0.1:22 HTTP/1.1\r\nHost: 127.0.0.1:22\r\n\r\n", "CONNECT 10.232.3.1:443 HTTP/1.1\r\nHost: 10.232.3.1:443\r\n\r\n"} {
		c2 := dial(t, addr)
		_, _ = fmt.Fprint(c2, req)
		res, err := http.ReadResponse(bufio.NewReader(c2), nil)
		if err != nil {
			t.Fatalf("%q: %v", req, err)
		}
		_ = res.Body.Close()
		if res.StatusCode == http.StatusOK {
			t.Errorf("%q passed", req)
		}
	}
}

// TestProxyOtherSource: a connection from any other address is closed
// before a byte is read.
func TestProxyOtherSource(t *testing.T) {
	p := &Proxy{Listen: netip.MustParseAddrPort("127.0.0.1:0"), AllowLocal: true}
	s, err := p.Open(t.Context(), netip.MustParseAddr("10.232.3.2"))
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	c := dial(t, s.Addr().String())
	_, _ = fmt.Fprint(c, "GET http://example.com/ HTTP/1.1\r\nHost: example.com\r\n\r\n")
	_ = c.SetReadDeadline(time.Now().Add(5 * time.Second))
	if n, err := c.Read(make([]byte, 1)); n != 0 || err == nil {
		t.Fatal("a foreign source got an answer")
	}
}

func TestNavReasonAndCleaning(t *testing.T) {
	for text, want := range map[string]state.ScreenshotReason{
		"net::ERR_CERT_AUTHORITY_INVALID":   state.ScreenshotTLS,
		"net::ERR_TIMED_OUT":                state.ScreenshotTimeout,
		"net::ERR_NAME_NOT_RESOLVED":        state.ScreenshotUnreachable,
		"net::ERR_TUNNEL_CONNECTION_FAILED": state.ScreenshotUnreachable,
	} {
		if got := navReason(text, ""); got != want {
			t.Errorf("%s: %s, want %s", text, got, want)
		}
	}
	if navReason("net::ERR_TUNNEL_CONNECTION_FAILED", state.ScreenshotBlocked) != state.ScreenshotBlocked {
		t.Error("the proxy's reason should win")
	}
	if got := cleanTitle("  Shop\n\t| Home\x00 "); got != "Shop | Home" {
		t.Errorf("title %q", got)
	}
	if got := cleanTitle(strings.Repeat("é", 300)); len([]rune(got)) != 200 {
		t.Errorf("title not cut: %d", len([]rune(got)))
	}
	for in, want := range map[string]string{
		"https://shop.example.com/de":   "https://shop.example.com/de",
		"https://u:p@example.com/":      "",
		"chrome-error://chromewebdata/": "",
		"about:blank":                   "",
	} {
		if got := cleanURL(in); got != want {
			t.Errorf("cleanURL(%q) = %q", in, got)
		}
	}
}

func TestLoadCheck(t *testing.T) {
	dir := t.TempDir()
	write := func(mem, load string) {
		_ = os.WriteFile(filepath.Join(dir, "meminfo"), []byte(mem), 0o600)
		_ = os.WriteFile(filepath.Join(dir, "loadavg"), []byte(load), 0o600)
	}
	o := Options{ProcRoot: dir}
	write("MemTotal: 1024000 kB\nMemAvailable: 900000 kB\n", "0.10 0.10 0.10 1/100 1\n")
	if r := o.loadCheck(t.Context()); r != state.ScreenshotSmall {
		t.Fatalf("1 GB server: %q", r)
	}
	write("MemTotal: 4096000 kB\nMemAvailable: 400000 kB\n", "0.10 0.10 0.10 1/100 1\n")
	if r := o.loadCheck(t.Context()); r != state.ScreenshotBusy {
		t.Fatalf("little available: %q", r)
	}
	write("MemTotal: 4096000 kB\nMemAvailable: 3000000 kB\n", "999.0 1 1 1/100 1\n")
	if r := o.loadCheck(t.Context()); r != state.ScreenshotBusy {
		t.Fatalf("high load: %q", r)
	}
	write("MemTotal: 4096000 kB\nMemAvailable: 3000000 kB\n", "0.10 0.10 0.10 1/100 1\n")
	o.FreeDisk = func(context.Context) (state.FilesystemUsage, bool) {
		return state.FilesystemUsage{TotalMB: 20000, FreeMB: 1000}, true
	}
	if r := o.loadCheck(t.Context()); r != state.ScreenshotDisk {
		t.Fatalf("full disk: %q", r)
	}
	o.FreeDisk = nil
	if r := o.loadCheck(t.Context()); r != "" {
		t.Fatalf("roomy server: %q", r)
	}
}

type fakeDocker struct {
	Docker
	networks []docker.Network
	created  []docker.NetworkCreate
}

func (f *fakeDocker) ListNetworks(context.Context) ([]docker.Network, error) { return f.networks, nil }
func (f *fakeDocker) CreateNetwork(_ context.Context, n docker.NetworkCreate) (string, error) {
	f.created = append(f.created, n)
	return "n1", nil
}

func TestEnsureNetwork(t *testing.T) {
	subnet := netip.MustParsePrefix("10.232.3.0/24")
	f := &fakeDocker{}
	if err := ensureNetwork(t.Context(), f, "srv_1", subnet); err != nil || len(f.created) != 1 || f.created[0].Name != names.BrowserNetwork || f.created[0].Labels[names.LabelManaged] != "true" || f.created[0].Labels[names.LabelSystem] != names.SystemBrowser {
		t.Fatalf("create: %v %+v", err, f.created)
	}
	f = &fakeDocker{networks: []docker.Network{{Name: names.BrowserNetwork, Subnets: []netip.Prefix{netip.MustParsePrefix("10.9.0.0/24")}}}}
	if err := ensureNetwork(t.Context(), f, "srv_1", subnet); err == nil {
		t.Fatal("a network with another subnet was accepted")
	}
}

// TestCaptureSkipped: a small server answers without touching Docker.
func TestCaptureSkipped(t *testing.T) {
	dir := t.TempDir()
	_ = os.WriteFile(filepath.Join(dir, "meminfo"), []byte("MemTotal: 1024000 kB\nMemAvailable: 900000 kB\n"), 0o600)
	spec := &state.ScreenshotSpec{URL: "https://shop.example.com/", Image: "docker.io/chromedp/headless-shell@sha256:4e0b5aa7371da0f37d5aec4287254ee074753ad220a25206332a11459ae2e0b0", Viewport: state.ScreenshotViewport{Width: 1440, Height: 900, Scale: 2}, WaitMs: 10000}
	res, err := Capture(t.Context(), Options{ProcRoot: dir, Docker: &fakeDocker{}}, spec)
	if err != nil || res.Outcome != state.ScreenshotSkipped || res.Reason != state.ScreenshotSmall {
		t.Fatalf("%+v %v", res, err)
	}
	c := state.TaskCompletion{TypeMeta: state.NewTypeMeta(state.KindTaskCompletion), Attempt: 1, Outcome: state.OutcomeSucceeded, TaskResults: state.TaskResults{Screenshot: res}}
	if err := c.Validate(); err != nil {
		t.Fatalf("completion: %v", err)
	}
}
