package state

import (
	"fmt"
	"net/netip"
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// Route rules (D126-D128, daemon feature routeRules): redirect domains,
// path routing, client allow-lists and forward-auth exceptions. Every value
// is typed and validated here and again by the dashboard (docs/09 rule 5);
// none of it is ever rendered as raw Caddy config.

// FeatureRouteRules announces RouteSpec.redirect, RouteSpec.paths,
// RouteSpec.allowFrom and RouteProtection.except. Older daemons refuse the
// fields (strict decoding), so the dashboard renders them only for edges
// that announce it.
const FeatureRouteRules DaemonFeature = "routeRules"

// Limits of the route rules.
const (
	MaxRoutePaths           = 16
	MaxRouteAllowFrom       = 64
	MaxRouteHeaders         = 32
	MaxProtectionExceptions = 16
	maxRoutePathPrefix      = 128
	maxRedirectURL          = 2048
)

// Redirect statuses: permanent, method changed to GET by old clients (301)
// or kept (308).
const (
	RedirectMovedPermanently  = 301
	RedirectPermanentRedirect = 308
)

var (
	reRoutePathPrefix = regexp.MustCompile(`^/[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*$`)
	reRedirectURL     = regexp.MustCompile(`^https?://` + strings.TrimSuffix(strings.TrimPrefix(reHostname.String(), "^"), "$") +
		`(?::[1-9][0-9]{0,4})?(?:/[A-Za-z0-9._~!$&'()*+,;=:@%/-]*)?(?:\?[A-Za-z0-9._~!$&'()*+,;=:@%/?-]*)?$`)
)

// RoutePathPrefix is a request path prefix: "/api" matches "/api" and
// "/api/…", never "/apix". No "." or ".." segment, no trailing slash.
type RoutePathPrefix string

// ProtocolSchema implements SchemaDescriber.
func (RoutePathPrefix) ProtocolSchema() ScalarSchema {
	return strSchema(reRoutePathPrefix, maxRoutePathPrefix)
}

// Validate checks the grammar and refuses dot segments.
func (v RoutePathPrefix) Validate() error {
	if err := checkPattern("path prefix", string(v), reRoutePathPrefix, maxRoutePathPrefix); err != nil {
		return err
	}
	if hasDotSegment(string(v)) {
		return fmt.Errorf("path prefix %q must not contain . or .. segments", string(v))
	}
	return nil
}

// RedirectURL is the target of a redirect route: http(s), a lowercase
// hostname, an optional port, path and query. Never { or } (Caddy would
// expand placeholders), never a fragment, spaces or user info.
type RedirectURL string

// ProtocolSchema implements SchemaDescriber.
func (RedirectURL) ProtocolSchema() ScalarSchema { return strSchema(reRedirectURL, maxRedirectURL) }

// Validate checks the grammar and the port range.
func (v RedirectURL) Validate() error {
	s := string(v)
	if err := checkPattern("redirect url", s, reRedirectURL, maxRedirectURL); err != nil {
		return err
	}
	_, rest, _ := strings.Cut(s, "://")
	hostport, _, _ := strings.Cut(rest, "/")
	hostport, _, _ = strings.Cut(hostport, "?")
	if _, port, ok := strings.Cut(hostport, ":"); ok {
		if n, err := strconv.Atoi(port); err != nil || n > 65535 {
			return fmt.Errorf("redirect url %q has a port outside 1-65535", truncate(s))
		}
	}
	return nil
}

// HasQuery reports whether the URL carries a query string.
func (v RedirectURL) HasQuery() bool { return strings.Contains(string(v), "?") }

// RouteRedirect answers every request of a route with a redirect.
type RouteRedirect struct {
	URL RedirectURL `json:"url"`
	// Status is 301 or 308.
	Status int `json:"status" jsonschema:"enum=301,enum=308"`
	// KeepPath appends the request's path and query to URL. URL then has
	// no query and doesn't end with "/".
	KeepPath bool `json:"keepPath,omitzero"`
}

func (r *RouteRedirect) validate(e *errs, p string) {
	e.check(p+".url", r.URL)
	if r.Status != RedirectMovedPermanently && r.Status != RedirectPermanentRedirect {
		e.addf(p+".status", "must be 301 or 308")
	}
	if r.KeepPath {
		if r.URL.HasQuery() {
			e.addf(p+".url", "must not have a query when keepPath is set")
		}
		if _, rest, _ := strings.Cut(string(r.URL), "://"); strings.HasSuffix(rest, "/") {
			e.addf(p+".url", "must not end with / when keepPath is set")
		}
	}
}

// RoutePath sends requests under Prefix to its own upstreams.
type RoutePath struct {
	Prefix RoutePathPrefix `json:"prefix"`
	// Upstreams follow RouteUpstream's rules; empty means the path's
	// service has no ready replica (the edge answers 503).
	Upstreams []RouteUpstream `json:"upstreams" jsonschema:"maxItems=64"`
	// Strip removes the prefix before proxying ("/api/users" → "/users").
	Strip bool `json:"strip,omitzero"`
	// Service is the path's service instance for the request trace.
	Service ServiceInstanceID `json:"service,omitzero" lr:"feature=requestTrace"`
	// Static serves the path from a static site's files (the path's
	// service is a static site, D149); upstreams are empty then.
	Static *RouteStatic `json:"static,omitzero" jsonschema:"nullable" lr:"feature=edgeStatic"`
}

// validateRules checks redirect, paths and allowFrom and how they combine
// with the rest of the route.
func (r RouteSpec) validateRules(e *errs, p string, workloads map[WorkloadID]bool) {
	if r.Redirect != nil {
		r.Redirect.validate(e, p+".redirect")
		switch {
		case r.Stopped:
			e.addf(p+".redirect", "a stopped route can't redirect")
		case len(r.Paths) > 0:
			e.addf(p+".paths", "a redirect route has no paths")
		case r.Protection != nil:
			e.addf(p+".protection", "a redirect route has no protection")
		case r.ClientAuth != nil:
			e.addf(p+".clientAuth", "a redirect route has no client certificates")
		case r.Waf != nil:
			e.addf(p+".waf", "a redirect route has no web firewall")
		}
	}
	if r.Stopped && len(r.Paths) > 0 {
		e.addf(p+".paths", "a stopped route has no paths")
	}
	if r.Maintenance {
		switch {
		case r.Stopped:
			e.addf(p+".maintenance", "a stopped route isn't in maintenance")
		case r.Redirect != nil:
			e.addf(p+".maintenance", "a redirect route isn't in maintenance")
		case len(r.Paths) > 0:
			e.addf(p+".paths", "a route in maintenance has no paths")
		}
	}
	if r.ClientAuth != nil && len(r.Paths) > 0 {
		e.addf(p+".paths", "a route with client certificates has no paths")
	}
	checkCount(e, p+".paths", len(r.Paths), 0, MaxRoutePaths)
	prefixes := make([]RoutePathPrefix, 0, len(r.Paths))
	for i, rp := range r.Paths {
		pp := idx(p+".paths", i)
		e.check(pp+".prefix", rp.Prefix)
		checkCount(e, pp+".upstreams", len(rp.Upstreams), 0, 64)
		for j, u := range rp.Upstreams {
			u.validate(e, idx(pp+".upstreams", j), workloads)
		}
		unique(e, pp+".upstreams", rp.Upstreams)
		if rp.Service != "" {
			e.check(pp+".service", rp.Service)
		}
		prefixes = append(prefixes, rp.Prefix)
	}
	unique(e, p+".paths.prefix", prefixes)
	checkCount(e, p+".allowFrom", len(r.AllowFrom), 0, MaxRouteAllowFrom)
	for i, a := range r.AllowFrom {
		e.check(idx(p+".allowFrom", i), a)
	}
	unique(e, p+".allowFrom", r.AllowFrom)
}

// AllowedPrefixes returns AllowFrom as parsed prefixes (invalid ones left
// out; Validate refuses them).
func (r RouteSpec) AllowedPrefixes() []netip.Prefix {
	out := make([]netip.Prefix, 0, len(r.AllowFrom))
	for _, a := range r.AllowFrom {
		if p, err := netip.ParsePrefix(string(a)); err == nil {
			out = append(out, p)
		}
	}
	return out
}

// DeniedResponseHeaders are the response headers a route may not set
// (lowercase): cookies, hop-by-hop and framing headers, headers the edge or
// the app owns, and the request id. Every "X-Launchroom-*" header is denied
// too (DeniedResponseHeaderPrefix).
var DeniedResponseHeaders = []string{
	"connection", "content-encoding", "content-length", "content-type", "date", "host", "keep-alive",
	"location", "proxy-authenticate", "proxy-authorization", "proxy-connection", "set-cookie", "te",
	"trailer", "transfer-encoding", "upgrade", "x-request-id",
}

// DeniedResponseHeaderPrefix denies launchroom's own headers (the ray, the
// bypass header, client certificate headers).
const DeniedResponseHeaderPrefix = "x-launchroom-"

// DeniedResponseHeader reports whether a route may not set this header.
func DeniedResponseHeader(name string) bool {
	n := strings.ToLower(name)
	return strings.HasPrefix(n, DeniedResponseHeaderPrefix) || slices.Contains(DeniedResponseHeaders, n)
}

// deniedResponseHeadersVocabulary is the list vocabulary.json carries:
// the names, sorted, plus the prefix as "x-launchroom-*".
func deniedResponseHeadersVocabulary() []string {
	out := append(slices.Clone(DeniedResponseHeaders), DeniedResponseHeaderPrefix+"*")
	slices.Sort(out)
	return out
}
