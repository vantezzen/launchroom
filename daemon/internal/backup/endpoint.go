package backup

import (
	"bufio"
	"context"
	"crypto/rand"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"sync"
	"time"
)

// S3 endpoint address rules (docs/14 §3). The dashboard checks a
// destination's endpoint when it is saved, but restic resolves the name
// again on this server, so a name that later resolves to loopback, the
// mesh or the LAN would reach them from launchroomd's network namespace.
// launchroomd therefore checks the addresses itself: once before restic
// starts (a clear error) and on every connection restic makes, through a
// loopback CONNECT proxy (HTTPS_PROXY) that dials only checked addresses,
// so the address checked is the address connected to.
//
// Public addresses are allowed; private ones (RFC 1918, ULA, CGNAT/mesh)
// only when the signed destination says privateNetwork (an instance owner
// allowed it) or LR_FIREWALL_ALLOW_PRIVATE lists them; loopback,
// link-local (cloud metadata), unspecified, multicast, reserved and
// IPv4-embedding IPv6 ranges never. Hosts in LR_BACKUP_INSECURE_HOSTS are
// the operator's own choice and skip the check (dev MinIO).

var (
	errEndpointReserved = errors.New("the backup endpoint resolves to a loopback, link-local or reserved address, which backups never use")
	errEndpointPrivate  = errors.New("the backup endpoint resolves to a private address; only an instance owner can allow a destination on a private network")
	errEndpointResolve  = errors.New("the backup endpoint's host could not be resolved")
	errEndpointConnect  = errors.New("the backup endpoint could not be reached")
)

// endpointReserved are never dialled, whatever the destination allows.
var endpointReserved = append([]netip.Prefix{
	netip.MustParsePrefix("fd00:ec2::254/128"), // AWS metadata (inside ULA)
	netip.MustParsePrefix("64:ff9b::/96"),      // NAT64
	netip.MustParsePrefix("2002::/16"),         // 6to4
	netip.MustParsePrefix("::/96"),             // IPv4-compatible
}, remoteNonPublic...)

// endpointCGNAT is the mesh's range: not public, though netip says so.
var endpointCGNAT = netip.MustParsePrefix("100.64.0.0/10")

// endpointCheck is the address policy of one s3 destination.
type endpointCheck struct {
	host    string
	private bool
	remote  RemoteOptions
}

// allowed checks one resolved address.
func (c endpointCheck) allowed(a netip.Addr) error {
	a = a.Unmap()
	switch {
	case !a.IsValid() || a.IsLoopback() || a.IsUnspecified() || a.IsMulticast() || a.IsLinkLocalUnicast() ||
		a.IsLinkLocalMulticast() || inPrefixes(a, endpointReserved):
		return errEndpointReserved
	case publicAddr(a) && !endpointCGNAT.Contains(a):
		return nil
	case c.private || inPrefixes(a, c.remote.AllowPrivate):
		return nil
	}
	return errEndpointPrivate
}

// resolve returns host's addresses, all of which must be allowed (restic
// may pick any of them).
func (c endpointCheck) resolve(ctx context.Context, host string) ([]netip.Addr, error) {
	var addrs []netip.Addr
	if a, err := netip.ParseAddr(host); err == nil {
		addrs = []netip.Addr{a}
	} else {
		resolve := c.remote.Resolve
		if resolve == nil {
			resolve = func(ctx context.Context, host string) ([]netip.Addr, error) {
				return net.DefaultResolver.LookupNetIP(ctx, "ip", host)
			}
		}
		rctx, cancel := context.WithTimeout(ctx, remoteConnectTimeout)
		defer cancel()
		rs, err := resolve(rctx, host)
		if err != nil || len(rs) == 0 {
			return nil, errEndpointResolve
		}
		addrs = rs
	}
	for _, a := range addrs {
		if err := c.allowed(a); err != nil {
			return nil, err
		}
	}
	return addrs, nil
}

// dial connects to host:port on a checked address.
func (c endpointCheck) dial(ctx context.Context, host, port string) (net.Conn, error) {
	addrs, err := c.resolve(ctx, host)
	if err != nil {
		return nil, err
	}
	dial := c.remote.Dial
	if dial == nil {
		d := net.Dialer{Timeout: remoteConnectTimeout}
		dial = d.DialContext
	}
	for _, a := range addrs {
		if conn, err := dial(ctx, "tcp", net.JoinHostPort(a.Unmap().String(), port)); err == nil {
			return conn, nil
		}
	}
	return nil, errEndpointConnect
}

// endpointProxy is the loopback CONNECT proxy restic's S3 client goes
// through for one restic run. It needs a per-run token (other local
// processes can't use it) and dials only addresses endpointCheck allows,
// for whichever host restic connects to (AWS buckets use virtual-hosted
// and regional names).
type endpointProxy struct {
	ln     net.Listener
	check  endpointCheck
	token  string
	ctx    context.Context
	cancel context.CancelFunc
	wg     sync.WaitGroup

	mu    sync.Mutex
	conns map[net.Conn]struct{}
	err   error
}

func startEndpointProxy(ctx context.Context, check endpointCheck) (*endpointProxy, error) {
	var lc net.ListenConfig
	ln, err := lc.Listen(ctx, "tcp", "127.0.0.1:0")
	if err != nil {
		return nil, err
	}
	b := make([]byte, 16)
	_, _ = rand.Read(b)
	ctx, cancel := context.WithCancel(context.WithoutCancel(ctx))
	p := &endpointProxy{ln: ln, check: check, token: hex.EncodeToString(b), ctx: ctx, cancel: cancel, conns: map[net.Conn]struct{}{}}
	p.wg.Add(1)
	go p.serve()
	return p, nil
}

// env is restic's proxy setting (Go's net/http honours HTTPS_PROXY,
// sending the credentials as Proxy-Authorization on CONNECT).
func (p *endpointProxy) env() string {
	return "HTTPS_PROXY=http://lr:" + p.token + "@" + p.ln.Addr().String()
}

// refused is the first dial the address rules refused (nil = none).
func (p *endpointProxy) refused() error {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.err
}

// Close stops the proxy and ends its tunnels.
func (p *endpointProxy) Close() {
	p.cancel()
	_ = p.ln.Close()
	p.mu.Lock()
	for c := range p.conns {
		_ = c.Close()
	}
	p.mu.Unlock()
	p.wg.Wait()
}

func (p *endpointProxy) track(c net.Conn) bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.ctx.Err() != nil {
		return false
	}
	p.conns[c] = struct{}{}
	return true
}

func (p *endpointProxy) untrack(c net.Conn) {
	p.mu.Lock()
	delete(p.conns, c)
	p.mu.Unlock()
	_ = c.Close()
}

func (p *endpointProxy) serve() {
	defer p.wg.Done()
	for {
		c, err := p.ln.Accept()
		if err != nil {
			return
		}
		if !p.track(c) {
			_ = c.Close()
			return
		}
		p.wg.Add(1)
		go func() {
			defer p.wg.Done()
			defer p.untrack(c)
			p.handle(c)
		}()
	}
}

const proxyRefused = "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"

func (p *endpointProxy) handle(c net.Conn) {
	_ = c.SetDeadline(time.Now().Add(remoteConnectTimeout))
	br := bufio.NewReader(c)
	req, err := http.ReadRequest(br)
	if err != nil {
		return
	}
	want := "Basic " + base64.StdEncoding.EncodeToString([]byte("lr:"+p.token))
	host, port, err := net.SplitHostPort(req.Host)
	if req.Method != http.MethodConnect || err != nil ||
		subtle.ConstantTimeCompare([]byte(req.Header.Get("Proxy-Authorization")), []byte(want)) != 1 {
		_, _ = io.WriteString(c, proxyRefused)
		return
	}
	up, err := p.check.dial(p.ctx, host, port)
	if err != nil {
		p.mu.Lock()
		if p.err == nil {
			p.err = err
		}
		p.mu.Unlock()
		_, _ = io.WriteString(c, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
		return
	}
	if !p.track(up) {
		_ = up.Close()
		return
	}
	defer p.untrack(up)
	if _, err := io.WriteString(c, "HTTP/1.1 200 Connection established\r\n\r\n"); err != nil {
		return
	}
	_ = c.SetDeadline(time.Time{})
	done := make(chan struct{})
	go func() {
		_, _ = io.Copy(up, br)
		if tc, ok := up.(interface{ CloseWrite() error }); ok {
			_ = tc.CloseWrite()
		}
		close(done)
	}()
	_, _ = io.Copy(c, up)
	_ = c.Close()
	<-done
}
