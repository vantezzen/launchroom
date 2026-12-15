package caddy

import (
	"regexp"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Route rules (D126-D128, docs/05 §4): redirect domains, path routing,
// client allow-lists and forward-auth exceptions, rendered from typed,
// validated fields only.

// traceServiceVar overrides the route's service in the request trace for
// a path that proxies to another service (lrtrace reads it).
const traceServiceVar = "lr_service"

// allowFromRoute refuses clients outside the route's allow-list with the
// "not open to your network" page. nil without an allow-list.
func allowFromRoute(r state.RouteSpec, o Options) obj {
	prefixes := r.AllowedPrefixes()
	if len(prefixes) == 0 {
		return nil
	}
	ranges := make([]string, 0, len(prefixes))
	for _, p := range prefixes {
		ranges = append(ranges, p.String())
	}
	return obj{
		// client_ip is the connection's address, or CF-Connecting-IP only
		// on a connection from Cloudflare's ranges (D147): a client
		// connecting directly can't claim another address.
		"match":    []any{obj{"not": []any{obj{"client_ip": obj{"ranges": ranges}}}}},
		"handle":   o.withTraceVars([]any{o.page(pageNotAllowed, 403)}, traceOriginVar, traceOriginRefused),
		"terminal": true,
	}
}

// redirectTo is a redirect route's answer: the status and the Location,
// with the request's path and query appended when keepPath is set. The URL
// has no { or } (grammar), so the only placeholder is the request URI.
func redirectTo(r state.RouteRedirect) obj {
	location := string(r.URL)
	if r.KeepPath {
		location += "{http.request.uri}"
	}
	return obj{"handler": "static_response", "status_code": r.Status, "headers": obj{"Location": []string{location}}}
}

// protectionRoutes run forward auth, except for requests whose raw target
// is canonical and under one of the exception prefixes.
func protectionRoutes(p *state.RouteProtection, o Options) []any {
	sub := o.traceRoute(traceStageVar, traceStageAuth)
	auth := obj{"handle": []any{forwardAuthHandler(p.ForwardAuth)}}
	if len(p.Except) > 0 {
		auth["match"] = []any{obj{"not": []any{exceptMatcher(p.Except)}}}
	}
	return append(sub, auth)
}

// rawTarget is the request target exactly as the client sent it (path and
// query, still percent-encoded): exceptions are decided on what the app
// will see, before any decoding or cleaning.
const rawTarget = "{http.request.orig_uri}"

// dotSegment finds a "." or ".." segment in the path part of a raw target,
// also one followed by ";params": servlet containers (Tomcat, Jetty) strip
// path parameters before normalising, so "..;" is ".." to them.
const dotSegment = `^[^?]*/\.\.?(?:[/;?]|$)`

// exceptMatcher matches a request whose raw target starts with one of the
// prefixes, continues only with "/segment" parts of unreserved and
// sub-delim characters (no "%", ";", backslash or empty segment; one
// trailing "/" is fine) and has no dot segment. Anything else, e.g.
// "/api/webhooks/%2e%2e/admin", "/api/webhooks/../admin" or
// "/api/webhooks/..;/admin", goes through forward auth: ";" path parameters
// mean different paths to different app servers, so the path is never
// canonical with one. Case-sensitive: only the exact prefix is exempt.
func exceptMatcher(prefixes []state.RoutePathPrefix) obj {
	return obj{
		"vars_regexp": obj{rawTarget: obj{"pattern": exceptPattern(prefixes)}},
		"not":         []any{obj{"vars_regexp": obj{rawTarget: obj{"pattern": dotSegment}}}},
	}
}

func exceptPattern(prefixes []state.RoutePathPrefix) string {
	quoted := make([]string, 0, len(prefixes))
	for _, p := range prefixes {
		quoted = append(quoted, regexp.QuoteMeta(string(p)))
	}
	slices.Sort(quoted)
	return `^(?:` + strings.Join(quoted, "|") + `)(?:/[A-Za-z0-9._~!$&'()*+,=:@-]+)*/?(?:\?[^#]*)?$`
}

// pathRoutes are a route's paths, longest prefix first: each matches its
// prefix and everything below it, strips the prefix when asked and proxies
// to its own dials (or answers 503 without one).
func (o Options) pathRoutes(r Route) []any {
	type indexed struct {
		path state.RoutePath
		dial []string
	}
	paths := make([]indexed, 0, len(r.Spec.Paths))
	for i, p := range r.Spec.Paths {
		var dial []string
		if i < len(r.PathDial) {
			dial = r.PathDial[i]
		}
		paths = append(paths, indexed{p, dial})
	}
	slices.SortStableFunc(paths, func(a, b indexed) int {
		if d := len(b.path.Prefix) - len(a.path.Prefix); d != 0 {
			return d
		}
		return strings.Compare(string(a.path.Prefix), string(b.path.Prefix))
	})
	out := make([]any, 0, len(paths))
	for _, p := range paths {
		prefix := string(p.path.Prefix)
		var handle []any
		if p.path.Service != "" && p.path.Service.Validate() == nil {
			if h := o.traceVars(traceServiceVar, string(p.path.Service)); h != nil {
				handle = append(handle, h)
			}
		}
		switch {
		case p.path.Static != nil:
			if p.path.Strip {
				handle = append(handle, obj{"handler": "rewrite", "strip_path_prefix": prefix})
			}
			handle = append(handle, obj{"handler": "subroute", "routes": o.staticRoutes(p.path.Static, r.StaticRoots)})
		case len(p.dial) == 0:
			handle = append(handle, o.withTraceVars([]any{o.page(pageUnavailable, 503)}, traceOriginVar, traceOriginUnavailable)...)
		default:
			if p.path.Strip {
				handle = append(handle, obj{"handler": "rewrite", "strip_path_prefix": prefix})
			}
			handle = append(handle, o.withTraceVars([]any{o.proxyHandler(p.dial, true)}, traceStageVar, traceStageApp)...)
		}
		out = append(out, obj{
			"match":    []any{obj{"path": []string{prefix, prefix + "/*"}}},
			"handle":   handle,
			"terminal": true,
		})
	}
	return out
}
