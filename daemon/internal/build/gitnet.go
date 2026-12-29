package build

import (
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"slices"
	"strings"
	"time"

	"github.com/go-git/go-git/v5/plumbing/transport/client"
	githttp "github.com/go-git/go-git/v5/plumbing/transport/http"
)

// Address rules of git fetches (docs/09 R5, docs/04 §5): the dashboard
// vets a remote when it reads it, but launchroomd runs on the host network
// and clones later, so it checks again and pins what it checked.
//
//   - every connection is dialled to an address launchroomd resolved and
//     checked itself (no second lookup a rebinding answer could redirect);
//   - metadata (169.254.0.0/16, fe80::/10, fd00:ec2::254) and mesh
//     (100.64.0.0/10, fd7a:115c:a1e0::/48) addresses are never dialled;
//   - private, loopback, reserved and the host's own addresses only when
//     LR_FIREWALL_ALLOW_PRIVATE lists them, or the signed spec carries
//     RepoSpec.privateNetwork (a git connection an instance owner allowed
//     on a private network). The host's own public address is also dialled
//     for http(s) on its public web ports, 80 and 443: a git server launchroom
//     runs on this server. The internet and every container reach the same
//     ingress there (firewall.HostIngressPorts);
//   - hosts in LR_BUILD_INSECURE_GIT_HOSTS (daemon-local, dev fixtures) are
//     exempt: the operator named them;
//   - http redirects stay on the same scheme, host and port;
//   - ssh dials the checked address (host keys are pinned, so the name
//     plays no part in trusting the server).

// GitNetwork is the daemon-local part of the address rules.
type GitNetwork struct {
	// InsecureHosts may be fetched over plain http and from any address
	// (LR_BUILD_INSECURE_GIT_HOSTS; dev fixtures).
	InsecureHosts []string
	// AllowPrivate are private destinations a fetch may reach
	// (LR_FIREWALL_ALLOW_PRIVATE).
	AllowPrivate []netip.Prefix
}

// gitAddrRules decide which addresses one fetch may dial.
type gitAddrRules struct {
	allowPrivate   []netip.Prefix
	privateNetwork bool
	// exempt hosts skip the address check (InsecureHosts).
	exempt []string
	// resolve, dial and localAddrs are replaceable in tests.
	resolve    func(ctx context.Context, host string) ([]netip.Addr, error)
	dial       func(ctx context.Context, network, addr string) (net.Conn, error)
	localAddrs func() []netip.Addr
}

// errGitAddress: the remote resolves to an address clones may not reach.
// It is a configuration problem, never retried.
type errGitAddress struct{ host string }

const errGitAddressText = "resolves to a private, local or reserved address, which builds can't reach"

func (e errGitAddress) Error() string {
	return "the repository's host " + e.host + " " + errGitAddressText + ". " +
		"Allow private networks on its git connection (instance owners), or list the range in LR_FIREWALL_ALLOW_PRIVATE on this server"
}

// isGitAddress reports a refused address (go-git doesn't always wrap the
// dial error).
func isGitAddress(err error) bool {
	var e errGitAddress
	return errors.As(err, &e) || (err != nil && strings.Contains(err.Error(), errGitAddressText))
}

// gitBlocked are never dialled (the firewall's metadata and mesh ranges, docs/05 §1).
var gitBlocked = []netip.Prefix{
	netip.MustParsePrefix("169.254.0.0/16"),
	netip.MustParsePrefix("fd00:ec2::254/128"),
	netip.MustParsePrefix("fe80::/10"),
	netip.MustParsePrefix("100.64.0.0/10"),
	netip.MustParsePrefix("fd7a:115c:a1e0::/48"),
}

// gitNonPublic are reserved ranges Go's netip predicates don't cover.
var gitNonPublic = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"),
	netip.MustParsePrefix("192.0.0.0/24"),
	netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("240.0.0.0/4"),
	netip.MustParsePrefix("64:ff9b:1::/48"),
}

func inGitPrefixes(a netip.Addr, ps []netip.Prefix) bool {
	return slices.ContainsFunc(ps, func(p netip.Prefix) bool { return p.Contains(a) })
}

// gitWebPorts are the public ingress ports a clone may reach on the host's
// own public address.
var gitWebPorts = []string{"80", "443"}

// allowed reports whether one resolved address may be dialled on webPort
// (empty: not an http(s) fetch).
func (r gitAddrRules) allowed(a netip.Addr, webPort string) bool {
	a = a.Unmap()
	switch {
	case !a.IsValid() || inGitPrefixes(a, gitBlocked) || a.IsUnspecified() || a.IsMulticast():
		return false
	case r.privateNetwork || inGitPrefixes(a, r.allowPrivate):
		return true
	case !a.IsGlobalUnicast() || a.IsPrivate() || a.IsLoopback() || inGitPrefixes(a, gitNonPublic):
		return false
	}
	return slices.Contains(gitWebPorts, webPort) || !slices.ContainsFunc(r.local(), func(l netip.Addr) bool { return l.Unmap() == a })
}

func (r gitAddrRules) local() []netip.Addr {
	if r.localAddrs != nil {
		return r.localAddrs()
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

func (r gitAddrRules) exemptHost(host string) bool {
	return slices.Contains(r.exempt, strings.ToLower(host))
}

// checkedAddrs resolves host once and returns the addresses the rules
// allow: the address checked is the address connected to. webPort is the
// port of an http(s) fetch, empty for ssh.
func (r gitAddrRules) checkedAddrs(ctx context.Context, host, webPort string) ([]netip.Addr, error) {
	var addrs []netip.Addr
	if a, err := netip.ParseAddr(strings.Trim(host, "[]")); err == nil {
		addrs = []netip.Addr{a}
	} else {
		resolve := r.resolve
		if resolve == nil {
			resolve = func(ctx context.Context, host string) ([]netip.Addr, error) {
				return net.DefaultResolver.LookupNetIP(ctx, "ip", host)
			}
		}
		rs, err := resolve(ctx, host)
		if err != nil {
			return nil, fmt.Errorf("resolve %s: %w", host, err)
		}
		addrs = rs
	}
	if r.exemptHost(host) {
		return addrs, nil
	}
	ok := slices.DeleteFunc(slices.Clone(addrs), func(a netip.Addr) bool { return !r.allowed(a, webPort) })
	if len(ok) == 0 {
		return nil, errGitAddress{host: host}
	}
	return ok, nil
}

// dialChecked connects to host:port at an address the rules allow.
func (r gitAddrRules) dialChecked(ctx context.Context, host, port string) (net.Conn, error) {
	addrs, err := r.checkedAddrs(ctx, host, port)
	if err != nil {
		return nil, err
	}
	dial := r.dial
	if dial == nil {
		d := net.Dialer{Timeout: sshConnectTimeout}
		dial = d.DialContext
	}
	var last error
	for _, a := range addrs {
		c, err := dial(ctx, "tcp", net.JoinHostPort(a.Unmap().String(), port))
		if err == nil {
			return c, nil
		}
		last = err
	}
	return nil, last
}

type gitRulesKey struct{}

func withGitRules(ctx context.Context, r gitAddrRules) context.Context {
	return context.WithValue(ctx, gitRulesKey{}, r)
}

// rulesFrom returns the fetch's rules; a request without any gets the
// strictest (public addresses only).
func rulesFrom(ctx context.Context) gitAddrRules {
	r, _ := ctx.Value(gitRulesKey{}).(gitAddrRules)
	return r
}

// gitHTTPClient is the http(s) transport of every go-git fetch in
// launchroomd: no proxy, the address rules of the request's context, no
// connection reuse, and redirects only to the same scheme, host and port.
func gitHTTPClient() *http.Client {
	return &http.Client{
		Transport: &http.Transport{
			Proxy: nil,
			DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
				host, port, err := net.SplitHostPort(addr)
				if err != nil {
					return nil, err
				}
				return rulesFrom(ctx).dialChecked(ctx, host, port)
			},
			TLSClientConfig:       &tls.Config{MinVersion: tls.VersionTLS12},
			TLSHandshakeTimeout:   30 * time.Second,
			ResponseHeaderTimeout: 2 * time.Minute,
			ForceAttemptHTTP2:     true,
			// A pooled connection was checked under another fetch's rules
			// (another task may allow private addresses): never reused.
			DisableKeepAlives: true,
		},
		CheckRedirect: sameOriginRedirect,
	}
}

// sameOriginRedirect allows a redirect only to the first request's scheme,
// host and port (a repository moved on the same server).
func sameOriginRedirect(req *http.Request, via []*http.Request) error {
	if len(via) == 0 {
		return nil
	}
	if len(via) > 5 {
		return errors.New("http redirect: too many redirects")
	}
	if !sameOrigin(via[0].URL, req.URL) {
		return fmt.Errorf("http redirect: the server sent the clone to another address (%s), which builds don't follow", req.URL.Host)
	}
	return nil
}

func sameOrigin(a, b *url.URL) bool {
	return a.Scheme == b.Scheme && strings.EqualFold(a.Hostname(), b.Hostname()) && originPort(a) == originPort(b)
}

func originPort(u *url.URL) string {
	if p := u.Port(); p != "" {
		return p
	}
	if u.Scheme == "http" {
		return "80"
	}
	return "443"
}

func init() {
	// Every go-git http(s) fetch of this process goes through the checked
	// transport; the rules travel with the request's context.
	t := githttp.NewClient(gitHTTPClient())
	client.InstallProtocol("https", t)
	client.InstallProtocol("http", t)
}

// sshTarget is the ssh remote with its host replaced by the address the
// rules allow (pinned host keys identify the server, not its name).
func (r gitAddrRules) sshTarget(ctx context.Context, u *url.URL) (*url.URL, error) {
	addrs, err := r.checkedAddrs(ctx, u.Hostname(), "")
	if err != nil {
		return nil, err
	}
	pinned := *u
	host := addrs[0].Unmap().String()
	if addrs[0].Unmap().Is6() {
		host = "[" + host + "]"
	}
	if p := u.Port(); p != "" {
		host += ":" + p
	}
	pinned.Host = host
	if u.User != nil {
		pinned.User = u.User
	}
	return &pinned, nil
}
