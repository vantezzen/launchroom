package backup

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"os"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Remote files (D134, docs/14 §12.3): a dump at an https URL (a presigned
// object storage link, a backup download link) that launchroomd downloads
// into the transfer directory and then imports exactly like an uploaded
// file. launchroomd downloads it, not a throwaway container: the restore
// pipeline reads files from the data directory (sniffing, gunzip, filters,
// the free-space check), the database images carry no reliable HTTP
// client, and launchroomd enforces the address rules below itself, also
// on hosts whose firewall is off. Nothing from the file is executed before
// the restore, which still runs in the throwaway.
//
// Address rules: every connection is dialled to an address launchroomd
// resolved and checked itself (no second lookup, so a rebinding answer
// can't point elsewhere). Metadata and mesh addresses are never dialled;
// private, loopback, reserved and the host's own addresses only when
// LR_FIREWALL_ALLOW_PRIVATE allows them. Plain http is accepted only for
// addresses that allow-list names (dev object storage). Redirects may only
// stay on the same scheme, host and port. No proxy.

// RemoteOptions configures remote file downloads.
type RemoteOptions struct {
	// AllowPrivate are private destinations a download may reach
	// (LR_FIREWALL_ALLOW_PRIVATE); plain http is allowed only to them.
	AllowPrivate []netip.Prefix
	// Resolve returns a host's addresses (default: the system resolver).
	Resolve func(ctx context.Context, host string) ([]netip.Addr, error)
	// Dial connects to an already-checked address (default: net.Dialer).
	Dial func(ctx context.Context, network, addr string) (net.Conn, error)
	// RootCAs verify the server's certificate (nil: the system roots).
	RootCAs *x509.CertPool
	// LocalAddrs are this host's own addresses (default: its interfaces).
	LocalAddrs func() []netip.Addr
	// IdleTimeout aborts a download that receives nothing for this long
	// (default 2 minutes).
	IdleTimeout time.Duration
}

const (
	remoteConnectTimeout = 30 * time.Second
	remoteHeaderTimeout  = time.Minute
	remoteIdleTimeout    = 2 * time.Minute
	remotePeekTimeout    = 2 * time.Minute
	remoteMaxRedirects   = 3
	// remoteHeadBytes is how much an inspection reads (a range request
	// where the server supports it, else the first bytes of the body).
	remoteHeadBytes = 1 << 20
	// remoteDiskEvery is how often a download of unknown size rechecks
	// the free disk space.
	remoteDiskEvery = 256 << 20
)

// remoteError is a reason a remote file couldn't be read. It never holds
// the URL (its query string is a credential), only the host at most.
type remoteError string

func (e remoteError) Error() string { return string(e) }

const (
	errRemoteURL      = remoteError("the file's URL must be an https:// URL without a user name or password")
	errRemotePrivate  = remoteError("the file's host resolves to a private, local or reserved address, which imports can't reach. Allow the range locally with LR_FIREWALL_ALLOW_PRIVATE to use it")
	errRemoteHTTP     = remoteError("plain http is only allowed to addresses in LR_FIREWALL_ALLOW_PRIVATE; use an https:// URL")
	errRemoteResolve  = remoteError("the file's host could not be resolved")
	errRemoteConnect  = remoteError("the file's server could not be reached")
	errRemoteTLS      = remoteError("the file's server presented a TLS certificate that was not accepted")
	errRemoteTimeout  = remoteError("the file's server did not answer in time")
	errRemoteIdle     = remoteError("the file's server stopped sending data for 2 minutes")
	errRemoteRedirect = remoteError("the file's server redirected to another address, which imports don't follow")
	errRemoteShort    = remoteError("the download ended before the whole file arrived")
)

// remoteURL is a parsed remote file URL. It holds a secret: never log it.
type remoteURL struct {
	u *url.URL
}

// display is the URL's scheme and host ("https://s3.example.com"): never
// its path or query.
func (r *remoteURL) display() string { return r.u.Scheme + "://" + r.u.Host }

// secrets are the forms of the URL that must never appear in a message.
func (r *remoteURL) secrets() []string {
	return []string{r.u.String(), r.u.RawQuery, r.u.Query().Encode()}
}

func parseRemoteURL(raw string, o RemoteOptions) (*remoteURL, error) {
	u, err := url.Parse(strings.TrimSpace(raw))
	if err != nil || u.Opaque != "" || u.User != nil || u.Hostname() == "" || strings.ContainsAny(u.Host, " \\") {
		return nil, errRemoteURL
	}
	u.Scheme = strings.ToLower(u.Scheme)
	switch u.Scheme {
	case "https":
	case "http":
		if len(o.AllowPrivate) == 0 {
			return nil, errRemoteHTTP
		}
	default:
		return nil, errRemoteURL
	}
	if p := u.Port(); p != "" {
		if n, err := strconv.Atoi(p); err != nil || n < 1 || n > 65535 {
			return nil, errRemoteURL
		}
	}
	u.Fragment, u.RawFragment = "", ""
	return &remoteURL{u: u}, nil
}

func (r *remoteURL) port() string {
	if p := r.u.Port(); p != "" {
		return p
	}
	if r.u.Scheme == "http" {
		return "80"
	}
	return "443"
}

// remoteBlocked are never dialled, whatever the allow-list says (the
// firewall's metadata and mesh ranges, docs/05 §1).
var remoteBlocked = []netip.Prefix{
	netip.MustParsePrefix("169.254.0.0/16"),
	netip.MustParsePrefix("fd00:ec2::254/128"),
	netip.MustParsePrefix("fe80::/10"),
	netip.MustParsePrefix("100.64.0.0/10"),
	netip.MustParsePrefix("fd7a:115c:a1e0::/48"),
}

// remoteNonPublic are reserved ranges Go's netip predicates don't cover.
var remoteNonPublic = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"),
	netip.MustParsePrefix("192.0.0.0/24"),
	netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("240.0.0.0/4"),
	netip.MustParsePrefix("64:ff9b:1::/48"),
}

func inPrefixes(a netip.Addr, ps []netip.Prefix) bool {
	for _, p := range ps {
		if p.Contains(a) {
			return true
		}
	}
	return false
}

// publicAddr reports whether a is a global unicast address outside the
// private, loopback, link-local, CGNAT, ULA and reserved ranges.
func publicAddr(a netip.Addr) bool {
	if !a.IsValid() || !a.IsGlobalUnicast() || a.IsPrivate() || a.IsLoopback() || a.IsLinkLocalUnicast() || a.IsUnspecified() || a.IsMulticast() {
		return false
	}
	return !inPrefixes(a, remoteNonPublic)
}

// AlwaysBlocked reports addresses never dialled, whatever an allow-list
// says (metadata and the mesh).
func AlwaysBlocked(a netip.Addr) bool { return inPrefixes(a.Unmap(), remoteBlocked) }

// PublicAddr is publicAddr for other packages that dial by the same rules
// (the site preview proxy, D166).
func PublicAddr(a netip.Addr) bool {
	return publicAddr(a.Unmap()) && !inPrefixes(a.Unmap(), remoteBlocked)
}

// allowed checks one resolved address for a URL of scheme.
func (o RemoteOptions) allowed(a netip.Addr, scheme string) error {
	a = a.Unmap()
	if !a.IsValid() || inPrefixes(a, remoteBlocked) {
		return errRemotePrivate
	}
	listed := inPrefixes(a, o.AllowPrivate)
	switch {
	case scheme == "http" && !listed:
		return errRemoteHTTP
	case listed:
		return nil
	case !publicAddr(a):
		return errRemotePrivate
	}
	for _, l := range o.localAddrs() {
		if l.Unmap() == a {
			return errRemotePrivate
		}
	}
	return nil
}

func (o RemoteOptions) localAddrs() []netip.Addr {
	if o.LocalAddrs != nil {
		return o.LocalAddrs()
	}
	as, err := net.InterfaceAddrs()
	if err != nil {
		return nil
	}
	out := make([]netip.Addr, 0, len(as))
	for _, a := range as {
		if p, err := netip.ParsePrefix(a.String()); err == nil {
			out = append(out, p.Addr())
		}
	}
	return out
}

// dialChecked resolves host and dials the first address the rules allow:
// the address checked is the address connected to.
func (o RemoteOptions) dialChecked(ctx context.Context, scheme, host, port string) (net.Conn, error) {
	var addrs []netip.Addr
	if a, err := netip.ParseAddr(host); err == nil {
		addrs = []netip.Addr{a}
	} else {
		resolve := o.Resolve
		if resolve == nil {
			resolve = func(ctx context.Context, host string) ([]netip.Addr, error) {
				return net.DefaultResolver.LookupNetIP(ctx, "ip", host)
			}
		}
		rs, err := resolve(ctx, host)
		if err != nil || len(rs) == 0 {
			return nil, errRemoteResolve
		}
		addrs = rs
	}
	dial := o.Dial
	if dial == nil {
		d := net.Dialer{Timeout: remoteConnectTimeout}
		dial = d.DialContext
	}
	var last error
	for _, a := range addrs {
		if err := o.allowed(a, scheme); err != nil {
			if last == nil {
				last = err
			}
			continue
		}
		c, err := dial(ctx, "tcp", net.JoinHostPort(a.Unmap().String(), port))
		if err == nil {
			return c, nil
		}
		last = errRemoteConnect
		if errors.Is(err, context.DeadlineExceeded) {
			last = errRemoteTimeout
		}
	}
	return nil, last
}

// client is an HTTP client for r: checked dials, no proxy, no transparent
// decompression (the bytes are the file), redirects only on r's origin.
func (o RemoteOptions) client(r *remoteURL) *http.Client {
	tr := &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			host, port, err := net.SplitHostPort(addr)
			if err != nil {
				return nil, errRemoteConnect
			}
			ctx, cancel := context.WithTimeout(ctx, remoteConnectTimeout)
			defer cancel()
			return o.dialChecked(ctx, r.u.Scheme, host, port)
		},
		TLSClientConfig:       &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: o.RootCAs},
		TLSHandshakeTimeout:   remoteConnectTimeout,
		ResponseHeaderTimeout: remoteHeaderTimeout,
		DisableCompression:    true,
		DisableKeepAlives:     true,
		ForceAttemptHTTP2:     true,
	}
	return &http.Client{
		Transport: tr,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) > remoteMaxRedirects {
				return errRemoteRedirect
			}
			if !strings.EqualFold(req.URL.Scheme, r.u.Scheme) || !strings.EqualFold(req.URL.Hostname(), r.u.Hostname()) || effectivePort(req.URL) != r.port() {
				return errRemoteRedirect
			}
			return nil
		},
	}
}

func effectivePort(u *url.URL) string {
	if p := u.Port(); p != "" {
		return p
	}
	if strings.EqualFold(u.Scheme, "http") {
		return "80"
	}
	return "443"
}

// classifyRemote maps a client error to a secret-free reason (url.Error
// carries the whole URL).
func classifyRemote(err error) error {
	var re remoteError
	switch {
	case errors.As(err, &re):
		return re
	case errors.Is(err, context.DeadlineExceeded):
		return errRemoteTimeout
	case errors.Is(err, context.Canceled):
		return context.Canceled
	}
	var cv *tls.CertificateVerificationError
	var ua x509.UnknownAuthorityError
	var hn x509.HostnameError
	if errors.As(err, &cv) || errors.As(err, &ua) || errors.As(err, &hn) {
		return errRemoteTLS
	}
	var ne net.Error
	if errors.As(err, &ne) && ne.Timeout() {
		return errRemoteTimeout
	}
	return errRemoteConnect
}

// open sends the GET (with a Range for the first bytes when head) and
// checks the answer. The caller closes the body.
func (o RemoteOptions) open(ctx context.Context, r *remoteURL, head bool) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, r.u.String(), nil)
	if err != nil {
		return nil, errRemoteURL
	}
	req.Header.Set("User-Agent", "launchroomd")
	if head {
		req.Header.Set("Range", "bytes=0-"+strconv.Itoa(remoteHeadBytes-1))
	}
	res, err := o.client(r).Do(req)
	if err != nil {
		return nil, classifyRemote(err)
	}
	if res.StatusCode == http.StatusOK || head && res.StatusCode == http.StatusPartialContent {
		return res, nil
	}
	_ = res.Body.Close()
	switch {
	case res.StatusCode/100 == 3:
		return nil, errRemoteRedirect
	case res.StatusCode == http.StatusForbidden, res.StatusCode == http.StatusNotFound, res.StatusCode == http.StatusGone:
		return nil, remoteError(fmt.Sprintf("the file's server answered HTTP %d: the link may have expired or the file is gone", res.StatusCode))
	}
	return nil, remoteError(fmt.Sprintf("the file's server answered HTTP %d", res.StatusCode))
}

// remoteSize is the file's whole size as the answer announces it (0: unknown).
func remoteSize(res *http.Response) int64 {
	if res.StatusCode == http.StatusPartialContent {
		// Content-Range: bytes 0-1048575/734003200 ("*" when unknown).
		cr := res.Header.Get("Content-Range")
		if _, total, ok := strings.Cut(cr, "/"); ok {
			if n, err := strconv.ParseInt(strings.TrimSpace(total), 10, 64); err == nil && n > 0 {
				return n
			}
		}
		return 0
	}
	return max(res.ContentLength, 0)
}

// peekRemote reads the file's first bytes (for inspections) and its
// announced size, without downloading the rest.
func (e *Engine) peekRemote(ctx context.Context, r *remoteURL) ([]byte, int64, error) {
	ctx, cancel := context.WithTimeout(ctx, remotePeekTimeout)
	defer cancel()
	res, err := e.o.Remote.open(ctx, r, true)
	if err != nil {
		return nil, 0, err
	}
	defer func() { _ = res.Body.Close() }()
	head, err := io.ReadAll(io.LimitReader(res.Body, remoteHeadBytes))
	if err != nil && len(head) == 0 {
		return nil, 0, classifyRemote(err)
	}
	if len(head) == 0 {
		return nil, 0, remoteError("the file is empty")
	}
	return head, remoteSize(res), nil
}

// idleReader cancels its download when no bytes arrive for a while.
type idleReader struct {
	r     io.Reader
	timer *time.Timer
	idle  time.Duration
}

func (i *idleReader) Read(p []byte) (int, error) {
	n, err := i.r.Read(p)
	if n > 0 {
		i.timer.Reset(i.idle)
	}
	return n, err
}

// downloadRemote downloads r into the task's transfer file and returns its
// path and size. The caller removes the file (transfer.Remove).
func (e *Engine) downloadRemote(ctx context.Context, task state.TaskID, r *remoteURL, maxBytes int64, tr *tracker) (string, int64, error) {
	idle := e.o.Remote.IdleTimeout
	if idle <= 0 {
		idle = remoteIdleTimeout
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()

	// open bounds connecting and the response headers itself; the idle
	// timer covers the body only, so a slow answer never ends as a bare
	// "context canceled".
	res, err := e.o.Remote.open(ctx, r, false)
	if err != nil {
		return "", 0, err
	}
	defer func() { _ = res.Body.Close() }()
	var stalled atomic.Bool
	timer := time.AfterFunc(idle, func() { stalled.Store(true); cancel() })
	defer timer.Stop()
	total := remoteSize(res)
	if total > maxBytes {
		return "", 0, fmt.Errorf("the file is %s, more than the %s this import allows", transfer.HumanBytes(total), transfer.HumanBytes(maxBytes))
	}
	free := e.o.Free
	if free == nil {
		free = func(p string) (int64, bool) {
			fs, ok := hostinfo.Filesystem(p)
			return fs.FreeMB << 20, ok
		}
	}
	if f, ok := free(e.o.TransferDir); ok && f < total+transfer.DiskMargin {
		return "", 0, fmt.Errorf("not enough disk space on this server: the file needs %s and %s must stay free, %s are free",
			transfer.HumanBytes(total), transfer.HumanBytes(transfer.DiskMargin), transfer.HumanBytes(f))
	}
	if err := os.MkdirAll(e.o.TransferDir, 0o700); err != nil {
		return "", 0, fmt.Errorf("backup: %w", err)
	}
	path := transfer.PartPath(e.o.TransferDir, task)
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return "", 0, fmt.Errorf("backup: %w", err)
	}
	defer func() { _ = f.Close() }()

	in := &progressReader{r: &idleReader{r: io.LimitReader(res.Body, maxBytes+1), timer: timer, idle: idle}}
	tr.phase(PhaseDownloading, in.n.Load, total)
	tr.ticking()
	buf := make([]byte, 1<<20)
	var written, checked int64
	for {
		n, rerr := in.Read(buf)
		if n > 0 {
			if written+int64(n) > maxBytes {
				return "", 0, fmt.Errorf("the file is larger than the %s this import allows", transfer.HumanBytes(maxBytes))
			}
			if _, err := f.Write(buf[:n]); err != nil {
				return "", 0, fmt.Errorf("backup: writing the download: %w", err)
			}
			written += int64(n)
			if total == 0 && written-checked >= remoteDiskEvery {
				checked = written
				if fr, ok := free(e.o.TransferDir); ok && fr < transfer.DiskMargin {
					return "", 0, fmt.Errorf("not enough disk space on this server: %s downloaded and less than %s free", transfer.HumanBytes(written), transfer.HumanBytes(transfer.DiskMargin))
				}
			}
		}
		if rerr == nil {
			continue
		}
		// A body that ends after the idle timer cancelled the request is not
		// the whole file: cancelling closes the request, and a server that
		// notices it ends its chunked response cleanly, so the read can see
		// io.EOF. Without Content-Length nothing else would catch the cut.
		if stalled.Load() {
			return "", 0, errRemoteIdle
		}
		if ctx.Err() != nil {
			return "", 0, ctx.Err()
		}
		if errors.Is(rerr, io.EOF) {
			break
		}
		return "", 0, errRemoteShort
	}
	if written == 0 {
		return "", 0, remoteError("the file is empty")
	}
	if total > 0 && written != total {
		return "", 0, errRemoteShort
	}
	if err := f.Sync(); err != nil {
		return "", 0, fmt.Errorf("backup: %w", err)
	}
	return path, written, nil
}
