package state

// Rate limiting at the edge and Cloudflare in front (D147, docs/05 §4,
// docs/22 §6.8). A route's rate limit is typed (RouteSpec.rateLimit) and
// rendered by launchroomd into launchroom's own Caddy module (lr_rate_limit,
// deploy/images/caddy/lrratelimit); no handler config crosses the protocol.
// Counts ride in the per-minute request metrics (RequestMetricSample
// rateLimited/rateDetected).

// FeatureRateLimit announces RouteSpec.rateLimit and
// RequestMetricSample.rateLimited/rateDetected. launchroomd announces it
// only while the running, pinned Caddy carries the rate limit module (image
// label io.vantezzen.launchroom.ratelimit=1).
const FeatureRateLimit DaemonFeature = "rateLimit"

// FeatureCloudflareTrust announces that the edge takes the visitor's address
// from CF-Connecting-IP on connections from Cloudflare's published ranges
// (and from nothing else), and sends apps a single X-Forwarded-For value.
// It has no protocol field: the dashboard uses it to say whether a domain
// reached through Cloudflare sees its visitors.
const FeatureCloudflareTrust DaemonFeature = "cloudflareTrust"

// Limits of a route's rate limit.
const (
	MaxRateLimitRules    = 8
	MaxRateLimitExcept   = 16
	MaxRateLimitRequests = 100000
	MaxRateLimitWindow   = 3600
)

var rateLimitModes = []string{string(RateLimitBlock), string(RateLimitLog)}

// RouteRateLimit limits how many requests one visitor (an IPv4 address or
// an IPv6 /64) may send to the route. Omitted: no limit.
type RouteRateLimit struct {
	// Mode block answers requests over a limit with the edge's 429 page and
	// Retry-After; log only counts them.
	Mode RateLimitMode `json:"mode"`
	// Rules each count the visitor's requests under their prefix; a request
	// over any of them is limited. Requests that are limited don't count.
	Rules []RateLimitRule `json:"rules" jsonschema:"minItems=1,maxItems=8"`
	// Except are path prefixes whose requests are never counted or limited
	// (health checks, webhooks). Like RouteProtection.except, only a request
	// target that is already canonical under a prefix is excepted.
	Except []RoutePathPrefix `json:"except,omitzero" jsonschema:"maxItems=16,uniqueItems=true"`
}

// RateLimitRule allows Requests per WindowSeconds: a burst of up to Requests
// at once, then one request every WindowSeconds/Requests.
type RateLimitRule struct {
	// Prefix limits the rule to requests under it ("/login" matches
	// "/login" and "/login/…", case-insensitive, like path rules); omitted:
	// every request of the route.
	Prefix        RoutePathPrefix `json:"prefix,omitzero"`
	Requests      int             `json:"requests" jsonschema:"minimum=1,maximum=100000"`
	WindowSeconds int             `json:"windowSeconds" jsonschema:"minimum=1,maximum=3600"`
}

func (l *RouteRateLimit) validate(e *errs, p string) {
	e.check(p+".mode", l.Mode)
	checkCount(e, p+".rules", len(l.Rules), 1, MaxRateLimitRules)
	for i, r := range l.Rules {
		q := idx(p+".rules", i)
		if r.Prefix != "" {
			e.check(q+".prefix", r.Prefix)
		}
		if r.Requests < 1 || r.Requests > MaxRateLimitRequests {
			e.addf(q+".requests", "must be between 1 and %d", MaxRateLimitRequests)
		}
		if r.WindowSeconds < 1 || r.WindowSeconds > MaxRateLimitWindow {
			e.addf(q+".windowSeconds", "must be between 1 and %d", MaxRateLimitWindow)
		}
	}
	unique(e, p+".rules", l.Rules)
	checkCount(e, p+".except", len(l.Except), 0, MaxRateLimitExcept)
	for i, x := range l.Except {
		e.check(idx(p+".except", i), x)
	}
	unique(e, p+".except", l.Except)
}

// validateRateLimit checks how a rate limit combines with the rest of the
// route: only a route that proxies to an app has one.
func (r RouteSpec) validateRateLimit(e *errs, p string) {
	if r.RateLimit == nil {
		return
	}
	r.RateLimit.validate(e, p+".rateLimit")
	switch {
	case r.Redirect != nil:
		e.addf(p+".rateLimit", "a redirect route has no rate limit")
	case r.Stopped:
		e.addf(p+".rateLimit", "a stopped route has no rate limit")
	case r.Maintenance:
		e.addf(p+".rateLimit", "a route in maintenance has no rate limit")
	case r.ClientAuth != nil:
		e.addf(p+".rateLimit", "a route with client certificates has no rate limit")
	}
}

// RateLimitMode is how a route's rate limit acts.
type RateLimitMode string

// Modes (off = RouteSpec.rateLimit omitted).
const (
	RateLimitBlock RateLimitMode = "block"
	RateLimitLog   RateLimitMode = "log"
)

// ProtocolSchema implements SchemaDescriber.
func (RateLimitMode) ProtocolSchema() ScalarSchema { return enumSchema(rateLimitModes) }

// Validate checks the value.
func (v RateLimitMode) Validate() error {
	return checkEnum("rate limit mode", string(v), rateLimitModes)
}

// CloudflareRanges are Cloudflare's published address ranges
// (https://www.cloudflare.com/ips-v4 and /ips-v6, checked 2026-12-13),
// pinned in this release (D147). The edge trusts CF-Connecting-IP only on
// connections from them; LR_CLOUDFLARE_IPS on a server replaces the list
// (or turns the trust off). The dashboard's App\Services\Dns\ProxyRanges
// carries the same list (a contract test compares them).
var CloudflareRanges = []string{
	"173.245.48.0/20", "103.21.244.0/22", "103.22.200.0/22", "103.31.4.0/22", "141.101.64.0/18",
	"108.162.192.0/18", "190.93.240.0/20", "188.114.96.0/20", "197.234.240.0/22", "198.41.128.0/17",
	"162.158.0.0/15", "104.16.0.0/13", "104.24.0.0/14", "172.64.0.0/13", "131.0.72.0/22",
	"2400:cb00::/32", "2606:4700::/32", "2803:f800::/32", "2405:b500::/32", "2405:8100::/32",
	"2a06:98c0::/29", "2c0f:f248::/32",
}
