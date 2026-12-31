// Package caddy renders the NodeState route table into Caddy's JSON config,
// applies it through the local admin API (127.0.0.1:2019, POST /load), runs
// launchroom's system Caddy container and answers Caddy's on-demand TLS
// "ask" from the cached route table (docs/05 §4, §5).
package caddy

import (
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/netip"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/traffic"
)

// Defaults of the rendered config.
const (
	DefaultAdminListen = "127.0.0.1:2019"
	serverHTTPS        = "lr-https"
	serverHTTP         = "lr-http"
)

// Options are server-local render settings (never from the dashboard).
type Options struct {
	// AdminListen is Caddy's admin address (loopback only).
	AdminListen string
	// AskURL is the daemon's on-demand TLS permission endpoint, e.g. http://127.0.0.1:2021/caddy/ask.
	AskURL string
	// HTTPPort and HTTPSPort are where Caddy listens (80/443; the loopback
	// ports of LR_INGRESS_STANDBY_PORTS in standby).
	HTTPPort, HTTPSPort int
	// Standby renders the standby edge of a side-by-side install (D141):
	// both servers listen on 127.0.0.1 only, certificates are automated only
	// for hosts the DNS provider covers (DNS-01, with HTTP-01 and TLS-ALPN-01
	// switched off) and for the internal CA, nothing is issued on demand.
	// Another proxy holds 80/443 meanwhile, so any other challenge would
	// fail and count toward the CA's failed-validation limit.
	Standby bool
	// RedirectHTTPSPort is the public HTTPS port used in redirects (443, or the host-mapped port in dev).
	RedirectHTTPSPort int
	// ForwardAuthOrigins are the "scheme://host:port" origins (port always
	// explicit) that protected routes may use for forward auth: the daemon's
	// control-plane URL and http://<ip:port> for LR_ALLOWED_LOCAL_UPSTREAMS
	// (local policy floor, docs/03 §8). A protected route with any other URL
	// fails closed (403, never proxied).
	ForwardAuthOrigins []string
	// ACMEDirectory overrides the ACME CA of every acme issuer (tests: a
	// Pebble server); empty = Caddy's defaults (Let's Encrypt, ZeroSSL).
	ACMEDirectory string
	// ACMERootFiles are PEM files inside the Caddy container that the ACME
	// client trusts for ACMEDirectory (tests only).
	ACMERootFiles []string
	// AccessLogAddress is the loopback ip:port launchroomd reads the HTTPS
	// server's access log from (request metrics, docs/15 §1.1); empty = no
	// access log.
	AccessLogAddress string
	// LocalUpstreams are the "ip:port" entries of LR_ALLOWED_LOCAL_UPSTREAMS:
	// a route's clientAuth (mTLS, docs/03 §4.3) is honoured only when every
	// upstream is one of them (local policy floor, docs/03 §8).
	LocalUpstreams []string
	// ReachabilityDial is the loopback ip:port of launchroomd's ask server:
	// when set, ReachabilityPath on every host (HTTP and HTTPS, before any
	// route) is proxied there, so the dashboard can confirm a domain reaches
	// this server even behind a proxy (docs/05 §5). Empty = no such route.
	ReachabilityDial string
	// Waf turns the web firewall on for routes with RouteSpec.waf (docs/22
	// §6.3); nil when the running Caddy has no firewall module, or for the
	// fallback load without it (docs/22 §6.6).
	Waf *WafOptions
	// Trace turns on the request trace (docs/23 §3); nil when the running
	// Caddy has no trace module, the edge has no usable key, or for the
	// fallback load without it.
	Trace *TraceOptions
	// Wake renders the lr_wake handler on group routes (docs/24 §6); nil
	// when the running Caddy has no wake module, hibernation is off, or for
	// the last fallback load without it.
	Wake *WakeOptions
	// CloudflareRanges are the peers whose CF-Connecting-IP names the
	// visitor (D147): Caddy's trusted_proxies with that one client IP
	// header, so client_ip is the visitor for them and the connection's
	// address for everyone else. Empty: no proxy is trusted
	// (LR_CLOUDFLARE_IPS=off). Never from the dashboard.
	CloudflareRanges []netip.Prefix
	// RateLimit renders routes' rate limits (lr_rate_limit, D147); false
	// when the running Caddy has no rate limit module.
	RateLimit bool
	// BotCheck renders routes' bot checks (lr_bot_check, D158); nil when
	// the running Caddy has no bot check module or the team's key isn't
	// usable.
	BotCheck *BotCheckOptions
}

// AccessLogger is the name of the access logger of the HTTPS server.
const AccessLogger = "lr-access"

// accessLogAppend is the first route of the HTTPS server: it adds the
// referrer and user agent to the access line, where traffic.Reductions
// reduce them before the line leaves Caddy. It matches every request and
// never terminates.
func (o Options) accessLogAppend() obj {
	h := []any{
		obj{"handler": "log_append", "key": traffic.FieldReferer, "value": "{http.request.header.Referer}"},
		obj{"handler": "log_append", "key": traffic.FieldAgent, "value": "{http.request.header.User-Agent}"},
	}
	if o.RateLimit {
		// "limited" or "detected" on requests over a rate limit (D147),
		// evaluated when the response is done.
		h = append(h, obj{"handler": "log_append", "key": traffic.FieldRateLimit, "value": "{http.vars." + RateLimitVar + "}"})
	}
	if o.BotCheck != nil {
		// What the bot check did (D158), evaluated when the response is done.
		h = append(h, obj{"handler": "log_append", "key": traffic.FieldBotCheck, "value": "{http.vars." + BotCheckVar + "}"})
	}
	return obj{"handle": h}
}

// logging is Caddy's logging config with the access log going to
// launchroomd. The default log keeps Caddy's own JSON log on stderr (the
// certificate events are read from it, certs.go) without the access lines,
// so they never land in the container's log file.
func (o Options) logging() obj {
	accessName := "http.log.access." + AccessLogger
	def := obj{
		"writer":  obj{"output": "stderr"},
		"encoder": obj{"format": "json"},
	}
	var exclude []string
	if o.AccessLogAddress != "" {
		exclude = append(exclude, accessName)
	}
	if o.Waf != nil {
		// The firewall module logs every match with the client address,
		// the URI and the matched data: never into Caddy's log.
		exclude = append(exclude, wafLogger)
	}
	if exclude != nil {
		def["exclude"] = exclude
	}
	logs := obj{"default": def}
	if o.AccessLogAddress == "" {
		return obj{"logs": logs}
	}
	fields := obj{}
	for _, f := range traffic.DeletedFields {
		fields[f] = obj{"filter": "delete"}
	}
	for _, r := range traffic.Reductions {
		fields[r.Field] = obj{"filter": "regexp", "regexp": r.Regexp, "value": r.Value}
	}
	logs[AccessLogger] = obj{
		// soft_start: Caddy starts and serves while launchroomd is
		// down; lines are dropped until it listens again.
		"writer":  obj{"output": "net", "address": "tcp/" + o.AccessLogAddress, "dial_timeout": "1s", "soft_start": true},
		"encoder": obj{"format": "filter", "wrap": obj{"format": "json"}, "fields": fields},
		"include": []string{accessName},
	}
	return obj{"logs": logs}
}

// Paths inside the Caddy container (its data volume) for files launchroomd
// copies in: ingress credentials (referenced through {file.*} placeholders,
// so they never appear in the config, the admin API or the config cache)
// and the certificate mirror served while shared storage is unreachable.
const (
	SecretsDir = "/data/launchroom/secrets"
	MirrorDir  = "/data/launchroom/mirror"
	// Secret file names in SecretsDir (DNS credentials: dnsSecretFile).
	SecretStorageUser     = "storage-username"
	SecretStoragePassword = "storage-password"
	SecretStorageKey      = "storage-key"
)

// TLS is the edge-wide certificate setup: NodeState.ingress plus local state.
type TLS struct {
	// Storage is shared Redis-protocol storage; nil = Caddy's file storage.
	Storage *Storage
	// DNS is the DNS-01 provider for wildcard routes; nil = per-host HTTP-01.
	DNS *state.DNSChallengeSpec
	// Mirror are certificates loaded from files while the shared storage is
	// unreachable (degraded mode; Storage is nil then).
	Mirror []MirrorFile
}

// Storage is the non-secret part of the shared storage config.
type Storage struct {
	Address     string
	KeyPrefix   string
	HasUsername bool
}

// MirrorFile is one mirrored certificate inside the Caddy container.
type MirrorFile struct {
	Certificate, Key string
	// Names are the certificate's DNS names: wildcards among them are not
	// automated while degraded (no second issuance into local storage).
	Names []string
}

// forwardAuthAllowed reports whether a protected route's auth URL is allowed.
func (o Options) forwardAuthAllowed(p *state.RouteProtection) bool {
	if p.ForwardAuth.URL.Validate() != nil {
		return false
	}
	return slices.Contains(o.ForwardAuthOrigins, p.ForwardAuth.URL.Origin())
}

// RefusedForwardAuth returns the protected routes whose forward-auth URL the
// local policy refuses; Render makes them answer 403 instead of proxying.
func RefusedForwardAuth(routes []Route, o Options) []state.RouteID {
	var out []state.RouteID
	for _, r := range routes {
		if r.Spec.Protection != nil && !o.forwardAuthAllowed(r.Spec.Protection) {
			out = append(out, r.Spec.ID)
		}
	}
	return out
}

// Route is a route with its upstreams resolved to dial addresses.
type Route struct {
	Spec state.RouteSpec
	// Dial are "ip:port" addresses; empty means no healthy upstream (503).
	Dial []string
	// EdgeSecretFile is the container path of the opened clientAuth edge
	// secret (set by the Manager); empty with a clientAuth means the secret
	// could not be opened and the route fails closed.
	EdgeSecretFile string
	// Wake marks a route of a hibernation group (set by the Manager); it
	// gets lr_wake only while Options.Wake is set.
	Wake *RouteWake
	// PathDial are the dial addresses of Spec.Paths, by index (empty: that
	// path answers 503).
	PathDial [][]string
	// StaticRoots are the folders inside Caddy's container of the static
	// sites the route and its paths serve (D149), set by the Manager for
	// sites whose files are complete; a site without one answers 503 (a
	// fallback without one is skipped).
	StaticRoots map[state.StaticSiteID]string
}

// emptyFingerprint is what {http.request.tls.client.fingerprint} expands to
// when no client certificate was presented (SHA-256 of nothing).
const emptyFingerprint = "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"

// clientAuthVar holds the verified client certificate's fingerprint ("" without one).
const clientAuthVar = "lr_client_cert"

// clientAuthAllowed reports whether a route's clientAuth may be honoured:
// its edge secret is open and every upstream is a local upstream of
// LR_ALLOWED_LOCAL_UPSTREAMS (the dashboard's loopback port).
func (o Options) clientAuthAllowed(r Route) bool {
	return r.Spec.ClientAuth != nil && r.EdgeSecretFile != "" && o.localOnly(r)
}

// localOnly reports whether every upstream of a route is a local upstream
// of LR_ALLOWED_LOCAL_UPSTREAMS: the dashboard's system route (app routes
// never reach them, docs/03 §8).
func (o Options) localOnly(r Route) bool {
	if len(r.Spec.Upstreams) == 0 {
		return false
	}
	for _, u := range r.Spec.Upstreams {
		if u.Address == "" || !slices.Contains(o.LocalUpstreams, string(u.Address)) {
			return false
		}
	}
	return true
}

// RefusedClientAuth returns the routes whose clientAuth the local policy
// refuses (or whose edge secret is unusable); Render makes them answer 403.
func RefusedClientAuth(routes []Route, o Options) []state.RouteID {
	var out []state.RouteID
	for _, r := range routes {
		if r.Spec.ClientAuth != nil && !o.clientAuthAllowed(r) {
			out = append(out, r.Spec.ID)
		}
	}
	return out
}

// clientAuthRoutes are the first subroute entries of a route with an
// allowed clientAuth: the verified fingerprint into a variable ("" when no
// certificate was presented), and with mode require a 401 for the daemon API
// without one (enrollment and certificate issuance exempt).
func (o Options) clientAuthRoutes(a *state.RouteClientAuth) []any {
	sub := []any{
		obj{"handle": []any{obj{"handler": "vars", clientAuthVar: "{http.request.tls.client.fingerprint}"}}},
		// Without a client certificate Caddy's fingerprint placeholder is the
		// SHA-256 of zero bytes: no certificate is "" for the dashboard.
		obj{
			"match":  []any{obj{"vars": obj{clientAuthVar: []string{emptyFingerprint}}}},
			"handle": []any{obj{"handler": "vars", clientAuthVar: ""}},
		},
	}
	if a.Mode == state.ClientAuthRequire {
		sub = append(sub, obj{
			"match": []any{obj{
				"path": []string{state.DaemonAPIPrefix + "*"},
				"vars": obj{clientAuthVar: []string{""}},
				"not":  []any{obj{"path": []string{state.EnrollPath, state.ClientCertificatePath}}},
			}},
			"handle":   o.withTraceVars([]any{o.page(pageClientCertRequired, 401)}, traceOriginVar, traceOriginRefused),
			"terminal": true,
		})
	}
	return sub
}

// clientAuthPolicies are the TLS connection policies: one per allowed
// clientAuth route (its hosts by SNI) that verifies a presented certificate
// against the route's CAs, then a catch-all without client auth. nil when no
// route asks for client certificates (Caddy's defaults).
func clientAuthPolicies(routes []Route, o Options) []any {
	var out []any
	for _, r := range routes {
		if !o.clientAuthAllowed(r) {
			continue
		}
		hosts := make([]string, 0, len(r.Spec.Hosts))
		for _, h := range r.Spec.Hosts {
			hosts = append(hosts, string(h))
		}
		cas := make([]string, 0, len(r.Spec.ClientAuth.CACertificates))
		for _, c := range r.Spec.ClientAuth.CACertificates {
			cas = append(cas, string(c))
		}
		out = append(out, obj{
			"match": obj{"sni": hosts},
			"client_authentication": obj{
				"ca":   obj{"provider": "inline", "trusted_ca_certs": cas},
				"mode": "verify_if_given",
			},
		})
	}
	if out == nil {
		return nil
	}
	return append(out, obj{})
}

// ResolveRoutes turns workload references into dial addresses. Only ready
// workloads receive traffic; serving ones are preferred and draining ones are
// used only when no serving workload of the route is ready (better than a
// 503 during a botched rollout). Address (mesh) upstreams are always used.
// When nothing of a route is ready, it fails open (HEAL-10): running serving
// replicas whose probe fails get the traffic (then running draining ones),
// since a slow app answering some requests beats a 503 for every visitor.
// Their health is still reported as it is.
func ResolveRoutes(routes []state.RouteSpec, resolve ingress.Resolver) []Route {
	out := make([]Route, 0, len(routes))
	for _, r := range routes {
		route := Route{Spec: r, Dial: resolveDials(r.Upstreams, r.LoadBalancing, resolve)}
		if len(r.Paths) > 0 {
			route.PathDial = make([][]string, len(r.Paths))
			for i, p := range r.Paths {
				route.PathDial[i] = resolveDials(p.Upstreams, r.LoadBalancing, resolve)
			}
		}
		out = append(out, route)
	}
	return out
}

// resolveDials resolves one upstream list (a route's or a path's).
func resolveDials(upstreams []state.RouteUpstream, lbPolicy state.LoadBalancing, resolve ingress.Resolver) []string {
	var serving, draining, remote, unreadyServing, unreadyDraining []string
	for _, u := range upstreams {
		if u.Address != "" {
			remote = append(remote, string(u.Address))
			continue
		}
		ep, ok := resolve(u.Workload)
		if !ok || !ep.Addr.IsValid() || !ep.Ready && !ep.Running {
			continue
		}
		dial := netip.AddrPortFrom(ep.Addr, uint16(u.Port)).String() //nolint:gosec // validated 1-65535
		switch {
		case ep.Ready && ep.Serving:
			serving = append(serving, dial)
		case ep.Ready:
			draining = append(draining, dial)
		case ep.Serving:
			unreadyServing = append(unreadyServing, dial)
		default:
			unreadyDraining = append(unreadyDraining, dial)
		}
	}
	local := serving
	if len(local) == 0 {
		local = draining
	}
	if len(local) == 0 && len(remote) == 0 {
		local = unreadyServing
		if len(local) == 0 {
			local = unreadyDraining
		}
	}
	dial := append(local, remote...)
	if lbPolicy == state.LBPreferLocal && len(local) > 0 {
		// Mesh upstreams only while no replica on this edge is ready.
		dial = local
	}
	return dial
}

type obj = map[string]any

func redirect(location string) obj {
	return obj{"handler": "static_response", "status_code": 308, "headers": obj{"Location": []string{location}}}
}

func (o Options) httpsOrigin(host string) string {
	if o.RedirectHTTPSPort == 0 || o.RedirectHTTPSPort == 443 {
		return "https://" + host
	}
	return "https://" + host + ":" + strconv.Itoa(o.RedirectHTTPSPort)
}

// Hosts returns all hosts of the routes (for the ask endpoint).
func Hosts(routes []Route) []string {
	var out []string
	for _, r := range routes {
		for _, h := range r.Spec.Hosts {
			out = append(out, string(h))
		}
	}
	slices.Sort(out)
	return out
}

// Render produces the Caddy JSON config with Caddy's default certificate
// handling (file storage, per-host certificates).
func Render(routes []Route, o Options) ([]byte, error) {
	return RenderTLS(routes, TLS{}, o)
}

// RenderTLS produces the complete Caddy JSON config. It is pure and deterministic.
func RenderTLS(routes []Route, t TLS, o Options) ([]byte, error) {
	if o.AdminListen == "" {
		o.AdminListen = DefaultAdminListen
	}
	if ap, err := netip.ParseAddrPort(o.AdminListen); err != nil || !ap.Addr().IsLoopback() {
		return nil, errors.New("caddy: admin must listen on a loopback address")
	}
	if o.HTTPPort == 0 {
		o.HTTPPort = 80
	}
	if o.HTTPSPort == 0 {
		o.HTTPSPort = 443
	}
	if o.AskURL == "" {
		return nil, errors.New("caddy: ask URL is required")
	}
	if o.AccessLogAddress != "" {
		if ap, err := netip.ParseAddrPort(o.AccessLogAddress); err != nil || !ap.Addr().IsLoopback() {
			return nil, errors.New("caddy: the access log address must be a loopback ip:port")
		}
	}

	if o.Wake != nil {
		if err := checkWakeURL(o.Wake.URL); err != nil {
			return nil, err
		}
	}

	httpsRoutes := []any{}
	httpRoutes := []any{}
	if o.Trace != nil {
		// First on both servers and never terminal: it wraps every later
		// route, the edge's own pages included (docs/23 §3).
		h, err := traceHandler(o.Trace, routes, o)
		if err != nil {
			return nil, err
		}
		httpsRoutes = append(httpsRoutes, obj{"handle": []any{h}})
		httpRoutes = append(httpRoutes, obj{"handle": []any{h}})
	}
	if o.AccessLogAddress != "" {
		httpsRoutes = append(httpsRoutes, o.accessLogAppend())
	}
	if o.ReachabilityDial != "" {
		if ap, err := netip.ParseAddrPort(o.ReachabilityDial); err != nil || !ap.Addr().IsLoopback() || ap.Port() == 0 {
			return nil, errors.New("caddy: the reachability dial must be a loopback ip:port")
		}
		check := obj{
			"match":    []any{obj{"path": []string{ReachabilityPath + "*"}}},
			"handle":   o.withTraceVars([]any{obj{"handler": "reverse_proxy", "upstreams": []any{obj{"dial": o.ReachabilityDial}}}}, traceOriginVar, traceOriginEdge),
			"terminal": true,
		}
		httpsRoutes = append(httpsRoutes, check)
		httpRoutes = append(httpRoutes, check)
	}
	httpsRoutes = append(httpsRoutes, o.dropCloudflareHeader())
	var wafDirs string
	if o.Waf != nil {
		var err error
		if wafDirs, err = wafDirectivesTraced(WafRoutes(routes, o), o.Waf.LogAddress, o.Trace != nil); err != nil {
			return nil, err
		}
	}
	var acmeHosts, internalHosts, onDemandHosts []string
	wildcards := map[string]bool{}
	seen := map[string]bool{}

	for _, r := range routes {
		hosts := make([]string, 0, len(r.Spec.Hosts))
		for _, h := range r.Spec.Hosts {
			if seen[string(h)] {
				return nil, fmt.Errorf("caddy: host %s is in more than one route", h)
			}
			seen[string(h)] = true
			hosts = append(hosts, string(h))
		}
		switch r.Spec.TLS {
		case state.TLSACME:
			acmeHosts = append(acmeHosts, hosts...)
		case state.TLSInternal:
			internalHosts = append(internalHosts, hosts...)
		case state.TLSOnDemand:
			onDemandHosts = append(onDemandHosts, hosts...)
		case state.TLSWildcard:
			// Covered by "*.<parent>" (Caddy prefers a managed wildcard over
			// per-host certificates); per-host HTTP-01 without a provider.
			for _, h := range r.Spec.Hosts {
				if w := t.DNS.WildcardFor(h); w != "" {
					wildcards[w] = true
				} else {
					acmeHosts = append(acmeHosts, string(h))
				}
			}
		default:
			return nil, fmt.Errorf("caddy: route %s: unknown tls mode %q", r.Spec.ID, r.Spec.TLS)
		}

		canonical := string(r.Spec.RedirectWWWTo)
		var others []string
		if canonical != "" {
			for _, h := range hosts {
				if h != canonical {
					others = append(others, h)
				}
			}
		}

		// HTTPS: www ↔ apex redirect, web firewall, forward auth, headers,
		// compression, proxy.
		sub := append([]any{}, o.traceRoute(traceRouteVar, string(r.Spec.ID))...)
		if allow := allowFromRoute(r.Spec, o); allow != nil {
			sub = append(sub, allow)
		}
		if len(others) > 0 {
			sub = append(sub, obj{
				"match":    []any{obj{"host": others}},
				"handle":   o.withTraceVars([]any{redirect(o.httpsOrigin(canonical) + "{http.request.uri}")}, traceOriginVar, traceOriginRedirect),
				"terminal": true,
			})
		}
		if r.Spec.Redirect != nil {
			// A "Redirect to URL" domain (D126): nothing to proxy.
			if hdr := headersHandler(r.Spec.Headers); hdr != nil {
				sub = append(sub, obj{"handle": []any{hdr}})
			}
			sub = append(sub, obj{"handle": o.withTraceVars([]any{redirectTo(*r.Spec.Redirect)}, traceOriginVar, traceOriginRedirect)})
		} else if r.Spec.Stopped {
			// The service was stopped in launchroom (D68): nothing to proxy.
			sub = append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageStopped, 503)}, traceOriginVar, traceOriginStopped)})
		} else if r.Spec.Maintenance {
			// The service is held while Copy latest data replaces its
			// database (D145): a maintenance page until the copy ended.
			sub = append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageMaintenance, 503)}, traceOriginVar, traceOriginEdge)})
		} else if r.Spec.Protection != nil && !o.forwardAuthAllowed(r.Spec.Protection) {
			// Fail closed: a protected route is never served without its check.
			sub = append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageRefusedAuth, 403)}, traceOriginVar, traceOriginRefused)})
		} else if r.Spec.ClientAuth != nil && !o.clientAuthAllowed(r) {
			// Fail closed: client certificates are only checked for the
			// dashboard's loopback upstream, never another route.
			sub = append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageRefusedClientAuth, 403)}, traceOriginVar, traceOriginRefused)})
		} else {
			if r.Spec.ClientAuth != nil {
				sub = append(sub, o.clientAuthRoutes(r.Spec.ClientAuth)...)
			}
			// Rate limits before the firewall: a limited request costs no
			// rule evaluation (D147).
			sub = append(sub, o.rateLimitRoutes(r.Spec)...)
			// The bot check after the rate limits and before the firewall:
			// a challenged request costs no rule evaluation and no app time
			// (D158).
			sub = append(sub, o.botCheckRoutes(r.Spec)...)
			if o.wafOn(r) {
				sub = append(sub, hashedFilesFirst(r)...)
				sub = append(sub, wafHandlers(r.Spec.ID, wafDirs, o.Trace != nil)...)
			}
			sub = append(sub, o.appRoutes(r)...)
		}
		httpsRoutes = append(httpsRoutes, obj{
			"@id":      "lr-route-" + string(r.Spec.ID),
			"match":    []any{obj{"host": hosts}},
			"handle":   []any{obj{"handler": "subroute", "routes": sub}},
			"terminal": true,
		})

		// HTTP: redirect to HTTPS (straight to the canonical host when set).
		target := "{http.request.host}"
		if canonical != "" {
			target = canonical
		}
		httpRoutes = append(httpRoutes, obj{
			"match":    []any{obj{"host": hosts}},
			"handle":   o.withTraceVars([]any{redirect(o.httpsOrigin(target) + "{http.request.uri}")}, traceRouteVar, string(r.Spec.ID), traceOriginVar, traceOriginRedirect),
			"terminal": true,
		})
	}
	var automate []string
	if o.Standby {
		automate, acmeHosts, onDemandHosts = standbyHosts(internalHosts, acmeHosts, onDemandHosts, t.DNS)
	}
	notFound := obj{"handle": o.withTraceVars([]any{o.page(pageNotFound, 404)}, traceOriginVar, traceOriginNoRoute), "terminal": true}
	httpsRoutes = append(httpsRoutes, notFound)
	httpRoutes = append(httpRoutes, notFound)

	policies := []any{}
	if len(internalHosts) > 0 {
		policies = append(policies, obj{"subjects": internalHosts, "issuers": []any{obj{"module": "internal"}}})
	}
	for _, m := range t.Mirror {
		for _, n := range m.Names {
			delete(wildcards, n)
		}
	}
	var wild []string
	if len(wildcards) > 0 {
		for w := range wildcards {
			wild = append(wild, w)
		}
		slices.Sort(wild)
		policies = append(policies, obj{"subjects": wild, "issuers": []any{o.acmeIssuer(o.dnsChallenges(t.DNS))}})
	}
	if o.Standby && len(automate) > len(internalHosts) {
		// The hosts the DNS provider covers, one certificate each.
		policies = append(policies, obj{"subjects": automate[len(internalHosts):], "issuers": []any{o.acmeIssuer(o.dnsChallenges(t.DNS))}})
	}
	automate = append(automate, wild...)
	if len(onDemandHosts) > 0 {
		p := obj{"subjects": onDemandHosts, "on_demand": true}
		if o.ACMEDirectory != "" {
			p["issuers"] = []any{o.acmeIssuer(nil)}
		}
		policies = append(policies, p)
	}
	if len(acmeHosts) > 0 {
		p := obj{"subjects": acmeHosts}
		if o.ACMEDirectory != "" {
			p["issuers"] = []any{o.acmeIssuer(nil)}
		}
		policies = append(policies, p)
	}
	tlsApp := obj{
		"automation": obj{
			"policies": policies,
			"on_demand": obj{
				"permission": obj{"module": "http", "endpoint": o.AskURL},
			},
		},
	}
	certs := obj{}
	if len(automate) > 0 {
		certs["automate"] = automate
	}
	if len(t.Mirror) > 0 {
		files := make([]any, 0, len(t.Mirror))
		for _, m := range t.Mirror {
			files = append(files, obj{"certificate": m.Certificate, "key": m.Key, "tags": []string{"launchroom-mirror"}})
		}
		certs["load_files"] = files
	}
	if len(certs) > 0 {
		tlsApp["certificates"] = certs
	}

	autoHTTPS := obj{"disable_redirects": true}
	if o.Standby {
		// Only the names in tls.certificates.automate get certificates.
		autoHTTPS["disable_certificates"] = true
	}
	https := obj{
		"listen":          []string{o.listen(o.HTTPSPort)},
		"routes":          httpsRoutes,
		"errors":          obj{"routes": o.errorRoutes(routes)},
		"automatic_https": autoHTTPS,
	}
	httpServer := obj{
		"listen": []string{o.listen(o.HTTPPort)},
		"routes": httpRoutes,
	}
	o.trustCloudflare(https)
	o.trustCloudflare(httpServer)
	if pol := clientAuthPolicies(routes, o); pol != nil {
		https["tls_connection_policies"] = pol
	}
	cfg := obj{
		"admin": obj{"listen": o.AdminListen},
		"apps": obj{
			"http": obj{
				"http_port":  o.HTTPPort,
				"https_port": o.HTTPSPort,
				"servers": obj{
					serverHTTPS: https,
					serverHTTP:  httpServer,
				},
			},
			"tls": tlsApp,
		},
	}
	if t.Storage != nil {
		cfg["storage"] = redisStorage(t.Storage)
	}
	if o.AccessLogAddress != "" {
		https["logs"] = obj{"default_logger_name": AccessLogger}
	}
	if o.AccessLogAddress != "" || o.Waf != nil {
		cfg["logging"] = o.logging()
	}
	data, err := json.MarshalIndent(cfg, "", "  ")
	if err != nil {
		return nil, fmt.Errorf("caddy: encode config: %w", err)
	}
	return append(data, '\n'), nil
}

// appRoutes are the subroute entries after the www redirect: forward auth
// (protected routes), response headers, compression and the proxy (or 503).
func (o Options) appRoutes(r Route) []any {
	var sub []any
	if r.Spec.Protection != nil {
		sub = append(sub, protectionRoutes(r.Spec.Protection, o)...)
	}
	if hdr := headersHandler(r.Spec.Headers); hdr != nil {
		sub = append(sub, obj{"handle": []any{hdr}})
	}
	if len(r.Spec.Paths) > 0 {
		// Compression first, so it wraps the paths' proxies too.
		sub = append(sub, encodeRoute())
		sub = append(sub, o.pathRoutes(r)...)
	}
	if r.Spec.Static != nil {
		// A static site (D149): the edge serves the build's files.
		return append(sub, o.staticRoutes(r.Spec.Static, r.StaticRoots)...)
	}
	// Before the wake handler: a page left open doesn't wake a sleeping app
	// for a file the edge has.
	sub = append(sub, assetRoutes(r.Spec.Assets, r.StaticRoots)...)
	wake := o.wakeRoute(r)
	if wake != nil {
		// Hibernation (docs/24 §6): the wake handler holds the request
		// while the group isn't awake; the proxy takes its dials from the
		// module's edge table, so a wake never changes the config.
		sub = append(sub, obj{"handle": []any{wake.handler(o.Wake, r.Spec.ID)}})
	} else if len(r.Dial) == 0 {
		return append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageUnavailable, 503)}, traceOriginVar, traceOriginUnavailable)})
	}
	proxy := o.proxyHandler(r.Dial, wake == nil)
	if wake != nil {
		proxy["dynamic_upstreams"] = obj{"source": wakeModule, "route": string(r.Spec.ID)}
		lb := proxy["load_balancing"].(obj) //nolint:forcetypeassert // set by proxyHandler
		lb["try_duration"], lb["try_interval"] = "10s", "100ms"
	}
	if r.Spec.ClientAuth != nil {
		// The verified identity and the edge secret for the dashboard
		// (docs/03 §4.3); set, so whatever a client sent is overwritten.
		set := proxy["headers"].(obj)["request"].(obj)["set"].(obj) //nolint:forcetypeassert // set by proxyHandler
		set[state.ClientCertHeader] = []string{"{http.vars." + clientAuthVar + "}"}
		set[state.EdgeSecretHeader] = []string{"{file." + r.EdgeSecretFile + "}"}
	}
	if len(r.Spec.Paths) > 0 {
		return append(sub, obj{"handle": o.withTraceVars([]any{proxy}, traceStageVar, traceStageApp)})
	}
	return append(sub, encodeRoute(), obj{"handle": o.withTraceVars([]any{proxy}, traceStageVar, traceStageApp)})
}

// encodeRoute compresses responses (zstd, gzip).
func encodeRoute() obj {
	return obj{"handle": []any{obj{"handler": "encode", "encodings": obj{"zstd": obj{}, "gzip": obj{}}, "prefer": []string{"zstd", "gzip"}}}}
}

// listenAddress matches a redirect to the address an app listens on
// (0.0.0.0, [::]): frameworks that build absolute URLs from it send visitors
// to an address that never works, so the edge puts the route's own there.
const listenAddress = `^https?://(0\.0\.0\.0|\[::\])(?::[0-9]+)?(/.*)?$`

// streamCloseDelay is how long a WebSocket opened under an earlier config
// stays open. Its config stays in memory as long (about 1 MB with 13 routes
// and the web firewall), so a busy server must not collect them for days.
const streamCloseDelay = "1h"

// proxyHandler is the reverse proxy to dials (static: with upstreams; the
// wake handler's routes take theirs from the module instead).
func (o Options) proxyHandler(dials []string, static bool) obj {
	proxy := obj{
		"handler":        "reverse_proxy",
		"flush_interval": -1, // streaming / SSE / WebSocket pass-through
		// Every config change (each deployment of any app) would otherwise
		// close all open WebSockets on this server, at once (D193).
		"stream_close_delay": streamCloseDelay,
	}
	// Proxy hold (docs/24 §6.6): launchroomd's active probe decides which
	// replicas are dials. Caddy's passive check only helps to skip a dead
	// one among several, and only for refused dials: with one dial (or an
	// app answering 502/503/504 itself) it would mark the only upstream down
	// and answer 502 while the app is coming up.
	lb := obj{"selection_policy": obj{"policy": o.selectionPolicy()}, "try_duration": "5s", "try_interval": "250ms"}
	if static {
		ups := make([]any, 0, len(dials))
		for _, d := range dials {
			ups = append(ups, obj{"dial": d})
		}
		proxy["upstreams"] = ups
		if len(dials) >= 2 {
			proxy["health_checks"] = obj{"passive": obj{"fail_duration": "2s", "max_fails": 1}}
		}
	}
	proxy["load_balancing"] = lb
	// X-Real-IP is the visitor's address, for apps and middlewares that read
	// it instead of X-Forwarded-For. Set, so whatever a client sent is
	// overwritten, like the forwarded headers.
	set := forwardedHeaders()
	set[RealIPHeader] = []string{"{http.vars.client_ip}"}
	proxy["headers"] = obj{"request": forwardedRequestOps(set), "response": obj{"replace": obj{"Location": []any{obj{
		"search_regexp": listenAddress, "replace": "{http.request.scheme}://{http.request.hostport}$2",
	}}}}}
	return proxy
}

// forwardedHeaders are what every proxied request carries, set and never
// appended (D147, D85, D88): X-Forwarded-For is one value, the resolved
// visitor (client_ip: the connection's address, or CF-Connecting-IP on a
// connection from Cloudflare's ranges), and Proto and Host are this edge's.
// Caddy's own defaults would keep a trusted peer's X-Forwarded-* values,
// which a client can put into a request through Cloudflare; the framework
// shims (PHP visitor-ip, SvelteKit XFF_DEPTH=1, Django) read exactly one.
func forwardedHeaders() obj {
	return obj{
		"X-Forwarded-For":   []string{"{http.vars.client_ip}"},
		"X-Forwarded-Proto": []string{"{http.request.scheme}"},
		"X-Forwarded-Host":  []string{"{http.request.hostport}"},
	}
}

// spoofableForwardedHeaders are the other proxy headers frameworks read
// (Laravel/Symfony X-Forwarded-Port and -Prefix, Spring and Rack RFC 7239
// Forwarded): the edge resolves none of them, so a client's value is
// deleted instead of reaching the app or the dashboard as the edge's word.
var spoofableForwardedHeaders = []string{"Forwarded", "X-Forwarded-Port", "X-Forwarded-Prefix", "X-Forwarded-Server", "X-Forwarded-Ssl", "X-Original-Url", "X-Rewrite-Url"}

// forwardedRequestOps are a proxy's request header operations: set the
// resolved headers, delete the spoofable ones (Caddy applies set, then
// delete; the two lists never share a name).
func forwardedRequestOps(set obj) obj {
	return obj{"set": set, "delete": slices.Clone(spoofableForwardedHeaders)}
}

// trustCloudflare makes a server take client_ip from CF-Connecting-IP on
// connections from Cloudflare's ranges (D147). One header, one value
// (Cloudflare overwrites it); X-Forwarded-For is never read, because
// Cloudflare appends to whatever the client sent.
func (o Options) trustCloudflare(server obj) {
	if len(o.CloudflareRanges) == 0 {
		return
	}
	ranges := make([]string, 0, len(o.CloudflareRanges))
	for _, p := range o.CloudflareRanges {
		ranges = append(ranges, p.String())
	}
	server["trusted_proxies"] = obj{"source": "static", "ranges": ranges}
	server["client_ip_headers"] = []string{CloudflareClientIPHeader}
}

// dropCloudflareHeader removes CF-Connecting-IP from every request that
// didn't come from Cloudflare's ranges (all of them without ranges), so an
// app that reads the header itself can't be handed a made-up visitor by a
// client connecting directly (D147). Non-terminal, before the routes of the
// HTTPS server.
func (o Options) dropCloudflareHeader() obj {
	r := obj{"handle": []any{obj{"handler": "headers", "request": obj{"delete": []string{CloudflareClientIPHeader}}}}}
	if len(o.CloudflareRanges) > 0 {
		ranges := make([]string, 0, len(o.CloudflareRanges))
		for _, p := range o.CloudflareRanges {
			ranges = append(ranges, p.String())
		}
		r["match"] = []any{obj{"not": []any{obj{"remote_ip": obj{"ranges": ranges}}}}}
	}
	return r
}

// CloudflareClientIPHeader carries the visitor's address on requests from
// Cloudflare.
const CloudflareClientIPHeader = "CF-Connecting-IP"

// selectionPolicy is round robin, counted by the trace module when on.
func (o Options) selectionPolicy() string {
	if o.Trace != nil {
		return traceSelectionPolicy
	}
	return "round_robin"
}

// RealIPHeader carries the visitor's address to the app (docs/05 §4).
const RealIPHeader = "X-Real-IP"

// EdgeSecretFile is the container path of a route's clientAuth edge secret.
func EdgeSecretFile(id state.RouteID) string {
	return SecretsDir + "/client-auth-" + strings.ToLower(string(id))
}

func headersHandler(h map[state.HeaderName]string) obj {
	if len(h) == 0 {
		return nil
	}
	set := obj{}
	var del []string
	for name, v := range h {
		if v == "" {
			del = append(del, string(name))
			continue
		}
		set[string(name)] = []string{v}
	}
	resp := obj{}
	if len(set) > 0 {
		resp["set"] = set
	}
	if len(del) > 0 {
		slices.Sort(del)
		resp["delete"] = del
	}
	return obj{"handler": "headers", "response": resp}
}

// PreviewAuthCookie is the host-only cookie the dashboard's preview auth
// endpoint sets (dashboard config launchroom.previews.cookie, docs/05 §4).
const PreviewAuthCookie = "__Host-lr-preview"

// forwardAuthHandler is the expansion of Caddy's forward_auth directive
// (modules/caddyhttp/reverseproxy/forwardauth): a reverse_proxy to the auth
// endpoint with method GET (no request body is sent), the original method and
// URI in X-Forwarded-Method/X-Forwarded-Uri, and a handle_response route for
// 2xx answers that falls through to the next routes (the app). Any other
// answer (e.g. 302 with Location and Set-Cookie) is copied to the client as
// is. X-Forwarded-For/-Proto/-Host are set explicitly (forwardAuthHeaders).
func forwardAuthHandler(fa state.ForwardAuth) obj {
	scheme, host, port, _ := fa.URL.Parts() // validated by forwardAuthAllowed
	dial := net.JoinHostPort(host, strconv.Itoa(int(port)))

	// At least one route is needed, or reverse_proxy skips the handler; a
	// no-op vars handler, like Caddy's own forward_auth.
	good := []any{obj{"handle": []any{obj{"handler": "vars"}}}}
	// The preview cookie authenticates a member or share link to launchroom,
	// not to the app: it never reaches the (possibly fork) app's code
	// (2026-10 review L8). Removed from the Cookie header; other cookies stay.
	strip := obj{"replace": obj{"Cookie": []any{
		obj{"search_regexp": `(^|;)\s*` + regexp.QuoteMeta(PreviewAuthCookie) + `=[^;]*`, "replace": ""},
		obj{"search_regexp": `^;\s*`, "replace": ""},
	}}}
	if len(fa.StripHeaders) > 0 {
		del := make([]string, 0, len(fa.StripHeaders))
		for _, h := range fa.StripHeaders {
			del = append(del, string(h))
		}
		strip["delete"] = del
	}
	good = append(good, obj{"handle": []any{obj{"handler": "headers", "request": strip}}})
	h := obj{
		"handler":   "reverse_proxy",
		"upstreams": []any{obj{"dial": dial}},
		"rewrite":   obj{"method": "GET", "uri": state.ForwardAuthPath},
		"headers":   obj{"request": forwardedRequestOps(forwardAuthHeaders())},
		"handle_response": []any{obj{
			"match":  obj{"status_code": []int{2}},
			"routes": good,
		}},
	}
	if scheme == "https" {
		tls := obj{}
		if _, err := netip.ParseAddr(host); err != nil {
			tls["server_name"] = host
		}
		h["transport"] = obj{"protocol": "http", "tls": tls}
	}
	return h
}

// forwardAuthHeaders are the auth request's headers: the dashboard resolves
// the preview from X-Forwarded-Host, so it is this edge's host, never a
// value a client sent through a trusted proxy (D147).
func forwardAuthHeaders() obj {
	set := forwardedHeaders()
	set["Host"] = []string{"{http.reverse_proxy.upstream.hostport}"}
	set["X-Forwarded-Method"] = []string{"{http.request.method}"}
	set["X-Forwarded-Uri"] = []string{"{http.request.uri}"}
	return set
}

// acmeIssuer is an ACME issuer (Let's Encrypt unless overridden for tests),
// optionally with a DNS-01 challenge.
// listen is a server's listen address: every address, or loopback only in standby.
func (o Options) listen(port int) string {
	if o.Standby {
		return "127.0.0.1:" + strconv.Itoa(port)
	}
	return ":" + strconv.Itoa(port)
}

// standbyHosts splits the routed hosts for the standby edge (D141): the
// names to automate (the internal CA's first, then the hosts the DNS
// provider covers, sorted) and nothing left for HTTP-01 or on-demand
// issuance. The other hosts get their certificates after the switch.
func standbyHosts(internal, acme, onDemand []string, dns *state.DNSChallengeSpec) (automate, acmeLeft, onDemandLeft []string) {
	automate = append(automate, internal...)
	var covered []string
	for _, h := range slices.Concat(acme, onDemand) {
		if dns.Covers(state.Hostname(h)) {
			covered = append(covered, h)
		}
	}
	slices.Sort(covered)
	return append(automate, covered...), nil, nil
}

// dnsChallenges are the provider's DNS-01 challenge; in standby the other
// challenges are switched off explicitly.
func (o Options) dnsChallenges(d *state.DNSChallengeSpec) obj {
	c := dnsChallenge(d)
	if o.Standby {
		return obj{"dns": c, "http": obj{"disabled": true}, "tls-alpn": obj{"disabled": true}}
	}
	return obj{"dns": c}
}

func (o Options) acmeIssuer(challenges obj) obj {
	iss := obj{"module": "acme"}
	if o.ACMEDirectory != "" {
		iss["ca"] = o.ACMEDirectory
		if len(o.ACMERootFiles) > 0 {
			iss["trusted_roots_pem_files"] = o.ACMERootFiles
		}
	}
	if challenges != nil {
		iss["challenges"] = challenges
	}
	return iss
}

func secretFile(name string) string { return "{file." + SecretsDir + "/" + name + "}" }

// redisStorage is the caddy.storage.redis module (github.com/pberkel/caddy-storage-redis).
// skip_connection_check lets Caddy start (and resume) while the storage is
// unreachable; values are AES-256-GCM encrypted with the shared key.
func redisStorage(s *Storage) obj {
	st := obj{
		"module":                "redis",
		"address":               []string{s.Address},
		"key_prefix":            s.KeyPrefix,
		"password":              secretFile(SecretStoragePassword),
		"encryption_key":        secretFile(SecretStorageKey),
		"timeout":               "5",
		"skip_connection_check": true,
	}
	if s.HasUsername {
		st["username"] = secretFile(SecretStorageUser)
	}
	return st
}
