package backup

import (
	"bytes"
	"context"
	"crypto/rand"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"os"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const remoteSecret = "X-Amz-Signature=supersecret0123456789"

// remoteFixture is an https server reached as example.com (its test
// certificate's name) on a public documentation address.
type remoteFixture struct {
	srv   *httptest.Server
	eng   *Engine
	dir   string
	dials []string
	mu    sync.Mutex
	logs  []string
}

func newRemoteFixture(t *testing.T, mux *http.ServeMux) *remoteFixture {
	t.Helper()
	f := &remoteFixture{srv: httptest.NewTLSServer(mux), dir: t.TempDir()}
	t.Cleanup(f.srv.Close)
	pool := f.srv.Client().Transport.(*http.Transport).TLSClientConfig.RootCAs //nolint:forcetypeassert // httptest's client
	f.eng = New(Options{TransferDir: f.dir, Free: func(string) (int64, bool) { return 1 << 40, true }, ProgressEvery: 5 * time.Millisecond,
		Remote: RemoteOptions{
			Resolve: func(_ context.Context, host string) ([]netip.Addr, error) {
				switch host {
				case "example.com", "other.example.com":
					return []netip.Addr{netip.MustParseAddr("203.0.113.10")}, nil
				case "rebind.example.com":
					return []netip.Addr{netip.MustParseAddr("10.0.0.5")}, nil
				}
				return nil, errors.New("no such host")
			},
			Dial: func(ctx context.Context, network, addr string) (net.Conn, error) {
				f.mu.Lock()
				f.dials = append(f.dials, addr)
				f.mu.Unlock()
				var d net.Dialer
				return d.DialContext(ctx, network, f.srv.Listener.Addr().String())
			},
			RootCAs:     pool,
			LocalAddrs:  func() []netip.Addr { return nil },
			IdleTimeout: 300 * time.Millisecond,
		}})
	return f
}

func (f *remoteFixture) url(path string) *remoteURL {
	r, err := parseRemoteURL("https://example.com"+path+"?"+remoteSecret, f.eng.o.Remote)
	if err != nil {
		panic(err)
	}
	return r
}

func (f *remoteFixture) download(t *testing.T, path string, maxBytes int64) (string, int64, error) {
	t.Helper()
	tr := f.eng.track(t.Context(), "import", func(format string, args ...any) {
		f.mu.Lock()
		defer f.mu.Unlock()
		f.logs = append(f.logs, format)
		for _, a := range args {
			if s, ok := a.(string); ok {
				f.logs = append(f.logs, s)
			}
		}
	})
	defer tr.stopTicker()
	p, n, err := f.eng.downloadRemote(t.Context(), "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9R1", f.url(path), maxBytes, tr)
	if err != nil && strings.Contains(err.Error(), "supersecret") {
		t.Fatalf("the error carries the URL's query: %v", err)
	}
	return p, n, err
}

func TestParseRemoteURL(t *testing.T) {
	none := RemoteOptions{}
	dev := RemoteOptions{AllowPrivate: []netip.Prefix{netip.MustParsePrefix("172.30.0.0/16")}}
	cases := map[string]struct {
		raw string
		o   RemoteOptions
		ok  bool
	}{
		"https presigned":       {"https://bucket.s3.eu-central-1.amazonaws.com/backups/db.sql.gz?" + remoteSecret, none, true},
		"https with port":       {"https://minio.example.com:9000/b/db.dump", none, true},
		"http without override": {"http://minio.example.com/b/db.dump", none, false},
		"http with override":    {"http://172.30.0.5:9000/b/db.dump", dev, true},
		"user info":             {"https://user:pw@example.com/db.dump", none, false},
		"ftp":                   {"ftp://example.com/db.dump", none, false},
		"file":                  {"file:///etc/passwd", none, false},
		"no host":               {"https:///db.dump", none, false},
		"bad port":              {"https://example.com:99999/db.dump", none, false},
		"opaque":                {"https:example.com/db.dump", none, false},
		"postgres url":          {"postgres://u:p@example.com/db", none, false},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			r, err := parseRemoteURL(c.raw, c.o)
			if (err == nil) != c.ok {
				t.Fatalf("parseRemoteURL = %v, want ok=%v", err, c.ok)
			}
			if err != nil && strings.Contains(err.Error(), "supersecret") || r != nil && strings.Contains(r.display(), "supersecret") {
				t.Fatal("the URL's query leaked")
			}
		})
	}
	r, _ := parseRemoteURL("https://Bucket.example.com/a/b.sql.gz?"+remoteSecret+"#frag", none)
	if r.display() != "https://Bucket.example.com" || r.port() != "443" {
		t.Fatalf("display %q port %q", r.display(), r.port())
	}
}

func TestRemoteAddressRules(t *testing.T) {
	local := netip.MustParseAddr("198.51.100.7")
	o := RemoteOptions{LocalAddrs: func() []netip.Addr { return []netip.Addr{local} }}
	dev := RemoteOptions{LocalAddrs: o.LocalAddrs, AllowPrivate: []netip.Prefix{
		netip.MustParsePrefix("10.0.0.0/8"), netip.MustParsePrefix("169.254.0.0/16"), netip.MustParsePrefix("100.64.0.0/10"), netip.MustParsePrefix("127.0.0.0/8"),
	}}
	cases := map[string]struct {
		o      RemoteOptions
		addr   string
		scheme string
		want   error
	}{
		"public":                       {o, "203.0.113.10", "https", nil},
		"public v6":                    {o, "2606:4700::1111", "https", nil},
		"rfc1918":                      {o, "10.0.0.5", "https", errRemotePrivate},
		"loopback":                     {o, "127.0.0.1", "https", errRemotePrivate},
		"v4-mapped private":            {o, "::ffff:192.168.1.1", "https", errRemotePrivate},
		"ula":                          {o, "fd12:3456::1", "https", errRemotePrivate},
		"reserved":                     {o, "198.18.0.1", "https", errRemotePrivate},
		"metadata":                     {o, "169.254.169.254", "https", errRemotePrivate},
		"mesh":                         {o, "100.100.1.1", "https", errRemotePrivate},
		"the host's own address":       {o, "198.51.100.7", "https", errRemotePrivate},
		"http to the internet":         {o, "203.0.113.10", "http", errRemoteHTTP},
		"allowed private":              {dev, "10.1.2.3", "https", nil},
		"allowed private over http":    {dev, "10.1.2.3", "http", nil},
		"allowed loopback":             {dev, "127.0.0.1", "http", nil},
		"metadata despite allow-list":  {dev, "169.254.169.254", "https", errRemotePrivate},
		"mesh despite allow-list":      {dev, "100.100.1.1", "https", errRemotePrivate},
		"http to the internet, dev":    {dev, "203.0.113.10", "http", errRemoteHTTP},
		"private outside allow-list":   {dev, "192.168.1.1", "https", errRemotePrivate},
		"link-local v6":                {dev, "fe80::1", "https", errRemotePrivate},
		"cloud metadata v6 allow-list": {dev, "fd00:ec2::254", "https", errRemotePrivate},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			if got := c.o.allowed(netip.MustParseAddr(c.addr), c.scheme); !errors.Is(got, c.want) {
				t.Fatalf("allowed(%s) = %v, want %v", c.addr, got, c.want)
			}
		})
	}
}

func TestRemoteDialChecksTheResolvedAddress(t *testing.T) {
	f := newRemoteFixture(t, http.NewServeMux())
	r, err := parseRemoteURL("https://rebind.example.com/db.dump?"+remoteSecret, f.eng.o.Remote)
	if err != nil {
		t.Fatal(err)
	}
	if _, _, err := f.eng.peekRemote(t.Context(), r); !errors.Is(err, errRemotePrivate) {
		t.Fatalf("a name resolving to a private address: %v", err)
	}
	if len(f.dials) != 0 {
		t.Fatalf("dialled %v", f.dials)
	}
	r, _ = parseRemoteURL("https://10.0.0.7/db.dump", f.eng.o.Remote)
	if _, _, err := f.eng.peekRemote(t.Context(), r); !errors.Is(err, errRemotePrivate) || len(f.dials) != 0 {
		t.Fatalf("a private literal address: %v %v", err, f.dials)
	}
}

func TestDownloadRemote(t *testing.T) {
	// Dokploy writes pg_dump -Fc output gzipped and names it .sql.gz: the content decides.
	dump := gz(t, append(pgCustomHeader(15, "16.4 (Debian 16.4-1.pgdg120+1)", "16.4"), bytes.Repeat([]byte("row data "), 50000)...))
	mux := http.NewServeMux()
	mux.HandleFunc("/backups/db.sql.gz", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.RawQuery != remoteSecret || r.Header.Get("Accept-Encoding") != "" {
			http.Error(w, "bad request", http.StatusBadRequest)
			return
		}
		http.ServeContent(w, r, "db.sql.gz", time.Time{}, bytes.NewReader(dump))
	})
	mux.HandleFunc("/moved", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/backups/db.sql.gz?"+r.URL.RawQuery, http.StatusFound) //nolint:gosec // test server
	})
	f := newRemoteFixture(t, mux)

	path, n, err := f.download(t, "/backups/db.sql.gz", 1<<30)
	if err != nil {
		t.Fatal(err)
	}
	got, _ := os.ReadFile(path) //nolint:gosec // test temp dir
	if n != int64(len(dump)) || !bytes.Equal(got, dump) {
		t.Fatalf("downloaded %d bytes, want %d", n, len(dump))
	}
	s, err := SniffFile(path)
	if err != nil || s.Format != state.FormatPostgresCustom || !s.Compressed || s.SourceVersion() != "PostgreSQL 16.4" {
		t.Fatalf("sniffed %+v %v", s, err)
	}
	var progress bool
	for _, l := range f.logs {
		if strings.Contains(l, `"phase":"downloading"`) && strings.Contains(l, `"totalBytes":`+strconv.Itoa(len(dump))) {
			progress = true
		}
		if strings.Contains(l, "supersecret") {
			t.Fatalf("a log line carries the URL: %s", l)
		}
	}
	if !progress {
		t.Fatalf("no downloading progress line with totalBytes in %v", f.logs)
	}

	// A redirect on the same host is followed.
	if _, n, err := f.download(t, "/moved", 1<<30); err != nil || n != int64(len(dump)) {
		t.Fatalf("same-host redirect: %d %v", n, err)
	}
}

func TestDownloadRemoteRefusals(t *testing.T) {
	mux := http.NewServeMux()
	mux.HandleFunc("/away", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "https://other.example.com/db.dump?"+r.URL.RawQuery, http.StatusFound) //nolint:gosec // test server
	})
	mux.HandleFunc("/downgrade", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "http://example.com/db.dump", http.StatusFound)
	})
	mux.HandleFunc("/big", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Length", strconv.Itoa(10<<20))
		w.WriteHeader(http.StatusOK)
	})
	mux.HandleFunc("/unannounced", func(w http.ResponseWriter, _ *http.Request) {
		for range 4 {
			_, _ = w.Write(bytes.Repeat([]byte{'x'}, 1<<20))
			w.(http.Flusher).Flush() //nolint:forcetypeassert // net/http writer
		}
	})
	mux.HandleFunc("/short", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Length", "100000")
		_, _ = w.Write([]byte("PGDMP"))
		w.(http.Flusher).Flush() //nolint:forcetypeassert // net/http writer
		panic(http.ErrAbortHandler)
	})
	mux.HandleFunc("/stall", func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte("PGDMP"))
		w.(http.Flusher).Flush() //nolint:forcetypeassert // net/http writer
		select {
		case <-r.Context().Done():
		case <-time.After(5 * time.Second):
		}
	})
	mux.HandleFunc("/expired", func(w http.ResponseWriter, _ *http.Request) {
		http.Error(w, "<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>", http.StatusForbidden)
	})
	mux.HandleFunc("/empty", func(http.ResponseWriter, *http.Request) {})
	f := newRemoteFixture(t, mux)

	cases := map[string]struct {
		path string
		max  int64
		want string
	}{
		"redirect to another host":     {"/away", 1 << 30, "another address"},
		"redirect to http":             {"/downgrade", 1 << 30, "another address"},
		"announced size over the cap":  {"/big", 1 << 20, "more than the 1.0 MB"},
		"body over the cap":            {"/unannounced", 2 << 20, "larger than the 2.1 MB"},
		"body ends early":              {"/short", 1 << 30, "ended before"},
		"server stops sending":         {"/stall", 1 << 30, "stopped sending data"},
		"expired link":                 {"/expired", 1 << 30, "HTTP 403: the link may have expired"},
		"empty file":                   {"/empty", 1 << 30, "empty"},
		"not found keeps the URL safe": {"/nothing-here", 1 << 30, "HTTP 404"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			_, _, err := f.download(t, c.path, c.max)
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Fatalf("download %s = %v, want %q", c.path, err, c.want)
			}
		})
	}
	for _, d := range f.dials {
		if !strings.HasPrefix(d, "203.0.113.10:") {
			t.Fatalf("dialled %s", d)
		}
	}
}

func TestPeekRemote(t *testing.T) {
	body := append(pgCustomHeader(15, "17.2", "17.2"), make([]byte, 3<<20)...)
	_, _ = rand.Read(body[200:])
	mux := http.NewServeMux()
	mux.HandleFunc("/ranged.dump", func(w http.ResponseWriter, r *http.Request) {
		http.ServeContent(w, r, "ranged.dump", time.Time{}, bytes.NewReader(body))
	})
	mux.HandleFunc("/plain.dump", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Length", strconv.Itoa(len(body)))
		_, _ = w.Write(body)
	})
	f := newRemoteFixture(t, mux)
	for _, path := range []string{"/ranged.dump", "/plain.dump"} {
		head, total, err := f.eng.peekRemote(t.Context(), f.url(path))
		if err != nil {
			t.Fatalf("%s: %v", path, err)
		}
		if len(head) != remoteHeadBytes || total != int64(len(body)) {
			t.Fatalf("%s: read %d of %d bytes", path, len(head), total)
		}
		if s, err := Sniff(bytes.NewReader(head)); err != nil || s.Format != state.FormatPostgresCustom || s.Server.String() != "17.2" {
			t.Fatalf("%s: sniffed %+v %v", path, s, err)
		}
	}
}

func TestClassifyRemoteDropsTheURL(t *testing.T) {
	raw := "https://example.com/db.dump?" + remoteSecret
	for _, inner := range []error{errors.New("dial tcp: connection refused"), context.DeadlineExceeded, errRemoteRedirect} {
		err := classifyRemote(&url.Error{Op: "Get", URL: raw, Err: inner})
		if strings.Contains(err.Error(), "supersecret") || strings.Contains(err.Error(), "example.com") {
			t.Fatalf("classified %v as %v", inner, err)
		}
	}
}
