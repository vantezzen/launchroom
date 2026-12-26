package screenshot

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Proxy budgets per capture (docs/09 R63).
const (
	maxProxyConns    = 256
	maxProxyBytes    = 64 << 20
	proxyDialTimeout = 5 * time.Second
	proxyHeaderLimit = 16 << 10
)

// Proxy is the browser's only way out: an HTTP proxy on the browser
// network's gateway that accepts connections from one capture container's
// address while a capture runs, tunnels CONNECT to port 443 and forwards
// plain GETs to port 80, and dials only addresses the rules allow, each host
// resolved once per capture and pinned.
type Proxy struct {
	Listen netip.AddrPort
	// AllowPrivate are private destinations the remote-file rules allow
	// (LR_FIREWALL_ALLOW_PRIVATE).
	AllowPrivate []netip.Prefix
	// AllowLocal (dev only) allows loopback and private addresses.
	AllowLocal bool
	// Never are prefixes never dialled even with AllowLocal (the browser
	// network itself).
	Never   []netip.Prefix
	Resolve func(ctx context.Context, host string) ([]netip.Addr, error)
	Dial    func(ctx context.Context, addr netip.AddrPort) (net.Conn, error)
	Log     *slog.Logger
}

// Session is one capture's proxy: open while the capture runs.
type Session struct {
	p     *Proxy
	from  netip.Addr
	ln    net.Listener
	ctx   context.Context
	stop  context.CancelFunc
	wg    sync.WaitGroup
	conns atomic.Int32
	bytes atomic.Int64

	mu       sync.Mutex
	pins     map[string]netip.Addr
	failures map[string]state.ScreenshotReason
}

// Open starts listening for connections from from.
func (p *Proxy) Open(ctx context.Context, from netip.Addr) (*Session, error) {
	if !from.IsValid() {
		return nil, errors.New("screenshot proxy: no source address")
	}
	var lc net.ListenConfig
	ln, err := lc.Listen(ctx, "tcp", p.Listen.String())
	if err != nil {
		return nil, fmt.Errorf("screenshot proxy: listening on %s: %w", p.Listen, err)
	}
	sctx, stop := context.WithCancel(context.WithoutCancel(ctx))
	s := &Session{p: p, from: from, ln: ln, ctx: sctx, stop: stop, pins: map[string]netip.Addr{}, failures: map[string]state.ScreenshotReason{}}
	s.wg.Add(1)
	go s.serve()
	return s, nil
}

// Addr is where the session listens (tests listen on port 0).
func (s *Session) Addr() net.Addr { return s.ln.Addr() }

// Close ends the session and every connection.
func (s *Session) Close() {
	s.stop()
	_ = s.ln.Close()
	s.wg.Wait()
}

// Failure is the first reason a connection to host was refused or failed.
func (s *Session) Failure(host string) state.ScreenshotReason {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.failures[strings.ToLower(host)]
}

func (s *Session) fail(host string, r state.ScreenshotReason) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if _, ok := s.failures[host]; !ok {
		s.failures[host] = r
	}
}

func (s *Session) serve() {
	defer s.wg.Done()
	go func() {
		<-s.ctx.Done()
		_ = s.ln.Close()
	}()
	for {
		c, err := s.ln.Accept()
		if err != nil {
			return
		}
		peer, _ := netip.ParseAddrPort(c.RemoteAddr().String())
		if peer.Addr().Unmap() != s.from || s.conns.Add(1) > maxProxyConns {
			_ = c.Close()
			continue
		}
		s.wg.Add(1)
		go func() {
			defer s.wg.Done()
			s.handle(s.ctx, c)
		}()
	}
}

func (s *Session) handle(ctx context.Context, c net.Conn) {
	defer func() { _ = c.Close() }()
	stop := context.AfterFunc(ctx, func() { _ = c.Close() })
	defer stop()
	_ = c.SetReadDeadline(time.Now().Add(10 * time.Second))
	br := bufio.NewReaderSize(io.LimitReader(c, proxyHeaderLimit), 4096)
	req, err := http.ReadRequest(br)
	if err != nil {
		return
	}
	_ = c.SetReadDeadline(time.Time{})
	if req.Method == http.MethodConnect {
		host, port, err := net.SplitHostPort(req.Host)
		if err != nil || port != "443" {
			reply(c, http.StatusForbidden)
			return
		}
		up, reason := s.dial(ctx, host, 443)
		if up == nil {
			s.fail(strings.ToLower(host), reason)
			reply(c, http.StatusBadGateway)
			return
		}
		defer func() { _ = up.Close() }()
		defer context.AfterFunc(ctx, func() { _ = up.Close() })()
		if _, err := io.WriteString(c, "HTTP/1.1 200 Connection Established\r\n\r\n"); err != nil {
			return
		}
		// Bytes the browser sent right after the CONNECT (a TLS hello).
		if n := br.Buffered(); n > 0 {
			b, _ := br.Peek(n)
			if _, err := up.Write(b); err != nil {
				return
			}
		}
		s.pipe(c, up)
		return
	}
	// Plain http on port 80 only, one request per connection.
	u := req.URL
	if u == nil || u.Scheme != "http" || u.Host == "" || u.User != nil || (u.Port() != "" && u.Port() != "80") || req.Header.Get("Upgrade") != "" {
		reply(c, http.StatusForbidden)
		return
	}
	host := u.Hostname()
	up, reason := s.dial(ctx, host, 80)
	if up == nil {
		s.fail(strings.ToLower(host), reason)
		reply(c, http.StatusBadGateway)
		return
	}
	defer func() { _ = up.Close() }()
	defer context.AfterFunc(ctx, func() { _ = up.Close() })()
	for k := range req.Header {
		if strings.HasPrefix(strings.ToLower(k), "proxy-") {
			req.Header.Del(k)
		}
	}
	req.Header.Set("Connection", "close")
	req.Close = true
	req.RequestURI = ""
	if err := req.Write(&countingWriter{w: up, s: s}); err != nil {
		return
	}
	_, _ = io.Copy(&countingWriter{w: c, s: s}, up)
}

// dial resolves host once per capture, checks the address and dials it.
func (s *Session) dial(ctx context.Context, host string, port uint16) (net.Conn, state.ScreenshotReason) {
	host = strings.ToLower(strings.TrimSuffix(host, "."))
	addr, reason := s.pin(ctx, host)
	if !addr.IsValid() {
		return nil, reason
	}
	ctx, cancel := context.WithTimeout(ctx, proxyDialTimeout)
	defer cancel()
	dial := s.p.Dial
	if dial == nil {
		dial = func(ctx context.Context, a netip.AddrPort) (net.Conn, error) {
			d := net.Dialer{Timeout: proxyDialTimeout}
			return d.DialContext(ctx, "tcp", a.String())
		}
	}
	c, err := dial(ctx, netip.AddrPortFrom(addr, port))
	if err != nil {
		if errors.Is(err, context.DeadlineExceeded) {
			return nil, state.ScreenshotTimeout
		}
		return nil, state.ScreenshotUnreachable
	}
	return c, ""
}

func (s *Session) pin(ctx context.Context, host string) (netip.Addr, state.ScreenshotReason) {
	s.mu.Lock()
	if a, ok := s.pins[host]; ok {
		s.mu.Unlock()
		return a, ""
	}
	s.mu.Unlock()
	var addrs []netip.Addr
	if a, err := netip.ParseAddr(strings.Trim(host, "[]")); err == nil {
		addrs = []netip.Addr{a}
	} else {
		if state.Hostname(host).Validate() != nil && !s.p.AllowLocal {
			return netip.Addr{}, state.ScreenshotBlocked
		}
		resolve := s.p.Resolve
		if resolve == nil {
			resolve = func(ctx context.Context, h string) ([]netip.Addr, error) {
				return net.DefaultResolver.LookupNetIP(ctx, "ip", h)
			}
		}
		rctx, cancel := context.WithTimeout(ctx, proxyDialTimeout)
		rs, err := resolve(rctx, host)
		cancel()
		if err != nil || len(rs) == 0 {
			return netip.Addr{}, state.ScreenshotUnreachable
		}
		addrs = rs
	}
	for _, a := range addrs {
		a = a.Unmap()
		if s.p.allowed(a) {
			s.mu.Lock()
			s.pins[host] = a
			s.mu.Unlock()
			return a, ""
		}
	}
	return netip.Addr{}, state.ScreenshotBlocked
}

// allowed applies the remote-file rules, except that the server's own
// public addresses are fine: its edge serves the site there (R63).
func (p *Proxy) allowed(a netip.Addr) bool {
	if !a.IsValid() || a.IsUnspecified() || a.IsMulticast() || backup.AlwaysBlocked(a) {
		return false
	}
	for _, n := range p.Never {
		if n.Contains(a) {
			return false
		}
	}
	if p.AllowLocal {
		return true
	}
	for _, n := range p.AllowPrivate {
		if n.Contains(a) {
			return true
		}
	}
	return backup.PublicAddr(a)
}

func (s *Session) pipe(a, b net.Conn) {
	done := make(chan struct{}, 2)
	cp := func(dst, src net.Conn) {
		_, _ = io.Copy(&countingWriter{w: dst, s: s}, src)
		if cw, ok := dst.(interface{ CloseWrite() error }); ok {
			_ = cw.CloseWrite()
		}
		done <- struct{}{}
	}
	go cp(a, b)
	go cp(b, a)
	<-done
	<-done
}

// countingWriter enforces the capture's byte budget.
type countingWriter struct {
	w io.Writer
	s *Session
}

func (c *countingWriter) Write(p []byte) (int, error) {
	if c.s.bytes.Add(int64(len(p))) > maxProxyBytes {
		c.s.stop()
		return 0, errors.New("screenshot proxy: byte budget used up")
	}
	return c.w.Write(p)
}

func reply(c net.Conn, status int) {
	_, _ = fmt.Fprintf(c, "HTTP/1.1 %d %s\r\nContent-Length: 0\r\nConnection: close\r\n\r\n", status, http.StatusText(status))
}
