package caddy

import (
	"strconv"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Rate limits at the edge (D147, docs/22 §6.8): one lr_rate_limit handler
// per rule of a route (launchroom-caddy's module, deploy/images/caddy/
// lrratelimit), matched by Caddy's path matcher like path rules and skipped
// for the route's canonical exceptions like forward auth. The module only
// marks a request (var lr_rate_limit); in mode block the 429 page follows,
// matched on the mark, with the module's Retry-After.

// LabelRateLimit is the image label of launchroom-caddy builds with the rate
// limit module (value "1").
const LabelRateLimit = "io.vantezzen.launchroom.ratelimit"

// RateLimitSupported reads the rate limit module label of a Caddy container
// (image labels are merged into container labels, and the image is
// digest-pinned, so the label is as trustworthy as the binary).
func RateLimitSupported(labels map[string]string) bool {
	return labels[LabelRateLimit] == "1"
}

const (
	rateLimitHandler = "lr_rate_limit"
	// RateLimitVar is what the module sets on a request over a limit:
	// "limited" (mode block) or "detected" (log only).
	RateLimitVar = "lr_rate_limit"
	// RateLimitLimited is its value in mode block; the 429 page matches it.
	RateLimitLimited = "limited"
)

// pageRateLimited answers a request over a route's rate limit (429).
var pageRateLimited = errorPage{
	title: "Too many requests",
	text:  "Wait a moment, then try again.",
	owner: "If this is your site: the domain’s rate limit in launchroom answered this request.",
	plain: "launchroom: too many requests. Wait a moment, then try again.\n",
	host:  true,
}

// rateLimitZone names a rule's counters: a changed rule starts afresh, an
// unchanged one keeps them across config reloads.
func rateLimitZone(id state.RouteID, i int, r state.RateLimitRule) string {
	return string(id) + "/" + strconv.Itoa(i) + "/" + strconv.Itoa(r.Requests) + "/" + strconv.Itoa(r.WindowSeconds)
}

// rateLimitRoutes are the subroute entries of a route's rate limit: one
// handler per rule, then (mode block) the 429 page. nil without a rate
// limit or without the module.
func (o Options) rateLimitRoutes(r state.RouteSpec) []any {
	if !o.RateLimit || r.RateLimit == nil {
		return nil
	}
	l := r.RateLimit
	var out []any
	for i, rule := range l.Rules {
		h := obj{"handler": rateLimitHandler, "zone": rateLimitZone(r.ID, i, rule), "requests": rule.Requests, "window_seconds": rule.WindowSeconds}
		if l.Mode == state.RateLimitLog {
			h["log_only"] = true
		}
		route := obj{"handle": []any{h}}
		m := obj{}
		if rule.Prefix != "" {
			m["path"] = []string{string(rule.Prefix), string(rule.Prefix) + "/*"}
		}
		if len(l.Except) > 0 {
			m["not"] = []any{exceptMatcher(l.Except)}
		}
		if len(m) > 0 {
			route["match"] = []any{m}
		}
		out = append(out, route)
	}
	if l.Mode == state.RateLimitBlock {
		out = append(out, obj{
			"match":    []any{obj{"vars": obj{RateLimitVar: []string{RateLimitLimited}}}},
			"handle":   o.withTraceVars([]any{o.page(pageRateLimited, 429)}, traceOriginVar, traceOriginEdge),
			"terminal": true,
		})
	}
	return out
}
