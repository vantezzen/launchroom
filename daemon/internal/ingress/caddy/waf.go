package caddy

import (
	"errors"
	"fmt"
	"net/netip"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/waf"
)

// Web firewall (docs/22 §6.3): Coraza with the OWASP Core Rule Set, compiled
// into launchroom-caddy (module http.handlers.waf). launchroomd renders every
// directive itself from the template below, filled only from grammar-checked
// fields of RouteSpec.waf: no directive text ever comes from the dashboard.
// The directive string is the same for every route of the edge, so
// coraza-caddy's pool compiles the rule set once and shares it between all
// route handlers and across reloads.

// WafOptions turns the firewall on for routes that ask for it. Set only when
// the running Caddy carries the module (WafSupport).
type WafOptions struct {
	// LogAddress is the loopback ip:port of launchroomd's audit record
	// receiver (LR_INGRESS_WAF_LOG_ADDR, internal/waf).
	LogAddress string
}

// WafRouteHeader carries the route id from the route's subroute into the
// shared rule set. It is set right before the firewall (overwriting whatever
// a client sent) and removed right after it.
const WafRouteHeader = "X-Lr-Waf-Route"

// wafLogger is the Caddy logger name of the firewall module. Its lines carry
// client addresses, URIs and matched data, so they never reach Caddy's log.
const wafLogger = "http.handlers.waf"

// Local rule ids (docs/22 §6.3): generated rules use the fixed range
// 10000–99999, outside CRS's 900000–999999; the request trace's rules take
// the last three (traceRuleFirst).
const (
	wafLocalRuleMin = 10000
	wafLocalRuleMax = 99999
)

// wafHead are the engine settings (docs/22 §6.3), then the request body
// processors (Coraza's recommended JSON and XML rules), then CRS's setup.
// Request bodies are inspected up to 32 KiB by default; the rest passes
// uninspected (ProcessPartial). Coraza sizes a transaction's body buffer
// from the engine limit, so ctl:requestBodyLimit can only lower it: the
// engine allows the largest setting (1 MiB), rule 10002 lowers every
// request to 32 KiB and a route's own rule raises it again.
// Allowed request content types are CRS's default list (rule 901162 of CRS
// 4.25, which only sets it when unset) plus text/plain and the browser
// report types: browsers send text/plain from navigator.sendBeacon and
// Next.js server actions called from client code, and CSP and Reporting API
// reports as application/csp-report and application/reports+json, which
// CRS refuses in Block by default (rule 920420). Reports are JSON and are
// parsed as such (rule 10001); a server action's body is the JSON-encoded
// argument list, so a request carrying a Next-Action id is parsed as JSON
// too and its values are inspected like any JSON API's (rule 10003). Other
// text/plain bodies get Coraza's default (form-encoded) parsing.
// Binary uploads (D138): CRS parses a body without a known processor as
// form data (rule 901340), which turns the bytes of an image, a PDF or an
// archive into field names and values that trip attack rules (920270,
// 932130, 941100, 942100 and others). A body whose content type is binary
// (wafBinaryContentType: application/octet-stream, image/*, video/*,
// audio/*, font/*, application/pdf, archives and office documents) is
// handed to the rules whole instead (Coraza's RAW processor, rule 10005),
// and so is the body of a PUT without a content type (rule 10006). The
// rules that read the raw body (Java deserialisation, request smuggling,
// remote file inclusion) still run; the field-based injection rules see
// nothing. Rule 10005 also takes the place of CRS's exact content type
// list (rule 920420) for these types, whose regex is the allow-list, and
// rule 10006 that of the missing content type rules (920340, 920640),
// because a PUT without a type now means a raw upload. URL-encoded and
// multipart bodies stay parsed (form attacks live there), JSON and XML keep
// their processors, and SVG (image/svg+xml, text that can carry script)
// isn't binary.
// Git over HTTP sends its packs as application/x-git-…-pack-request, which
// are binary like these. git compresses larger fetch requests, and CRS
// refuses every Content-Encoding header (rule 920450) because it can't look
// inside; for git's fetch type only, that one header is accepted (rule
// 10008), and its addresses below name.git/ don't count as a published .git
// folder (rule 10009). Types with a +json suffix (wafJSONContentType) are parsed and
// inspected like application/json instead of being refused for their name
// (rule 10007).
// Allowed methods are CRS's default (GET HEAD POST OPTIONS, rule 901160)
// plus PUT, PATCH and DELETE, which every REST API uses (rule 911100 would
// refuse them in Block); TRACE, CONNECT and WebDAV methods stay refused.
// CRS's cost grows with the inspected fields and bytes, so the limit bounds
// the CPU one request can cost the shared edge. Multipart file contents go
// to a temporary file no rule reads: only field names, file names, sizes
// and the other fields are inspected. CRS's cost also grows with the number
// of fields, so Coraza collects at most 256 per collection (engine-wide:
// Coraza has no per-transaction setting); further fields go uninspected.
const wafHead = `SecRuleEngine On
SecRequestBodyAccess On
SecRequestBodyLimit 1048576
SecRequestBodyInMemoryLimit 131072
SecRequestBodyLimitAction ProcessPartial
SecRequestBodyJsonDepthLimit 1024
SecArgumentsLimit 256
SecResponseBodyAccess Off
SecAuditEngine RelevantOnly
SecAuditLogRelevantStatus "^403$"
SecAuditLogParts AKZ
SecAuditLogFormat json
SecAuditLogType https
SecAuditLog %s
SecRule REQUEST_HEADERS:Content-Type "^(?:application(?:/soap\+|/)|text/)xml" "id:10000,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=XML"
SecRule REQUEST_HEADERS:Content-Type "^application/(?:json|csp-report|reports\+json)" "id:10001,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=JSON"
SecAction "id:10002,phase:1,pass,nolog,ctl:requestBodyLimit=32768"
SecRule REQUEST_HEADERS:Next-Action "@rx ^[0-9a-f]{40,64}$" "id:10003,phase:1,t:none,t:lowercase,pass,nolog,ctl:requestBodyProcessor=JSON"
SecAction "id:10004,phase:1,pass,nolog,setvar:'tx.allowed_request_content_type=|application/x-www-form-urlencoded| |multipart/form-data| |text/xml| |application/xml| |application/soap+xml| |application/json| |text/plain| |application/csp-report| |application/reports+json| |application/octet-stream|',setvar:'tx.allowed_methods=GET HEAD POST OPTIONS PUT PATCH DELETE'"
SecRule &REQUEST_HEADERS:Content-Type "@eq 1" "id:10005,phase:1,pass,nolog,chain"
  SecRule REQUEST_HEADERS:Content-Type "@rx ` + wafBinaryContentType + `" "t:none,t:lowercase,ctl:requestBodyProcessor=RAW,ctl:ruleRemoveById=920420"
SecRule REQUEST_METHOD "@streq PUT" "id:10006,phase:1,pass,nolog,chain"
  SecRule &REQUEST_HEADERS:Content-Type "@eq 0" "ctl:requestBodyProcessor=RAW,ctl:ruleRemoveById=920340,ctl:ruleRemoveById=920640"
SecRule &REQUEST_HEADERS:Content-Type "@eq 1" "id:10007,phase:1,pass,nolog,chain"
  SecRule REQUEST_HEADERS:Content-Type "@rx ` + wafJSONContentType + `" "t:none,t:lowercase,ctl:requestBodyProcessor=JSON,ctl:ruleRemoveById=920420"
SecRule &REQUEST_HEADERS:Content-Type "@eq 1" "id:10008,phase:1,pass,nolog,chain"
  SecRule REQUEST_HEADERS:Content-Type "@streq application/x-git-upload-pack-request" "t:none,t:lowercase,ctl:ruleRemoveTargetById=920450;REQUEST_HEADERS_NAMES:content-encoding"
SecRule REQUEST_FILENAME "@rx ` + wafGitPath + `" "id:10009,phase:1,t:none,pass,nolog,ctl:ruleRemoveById=930130"
Include @crs-setup.conf.example
`

// wafBinaryContentType matches the content types whose bodies are binary
// (rule 10005, D138), lowercase, followed by parameters or the end. A type
// with a structured suffix (image/svg+xml) doesn't match: the subtype class
// has no "+".
const wafBinaryContentType = `^(?:application/(?:octet-stream|pdf|zip|x-zip-compressed|gzip|x-gzip|x-tar|x-bzip2|x-xz|zstd|x-7z-compressed|vnd\.rar|x-rar-compressed|java-archive|msword|vnd\.ms-(?:excel|powerpoint)|vnd\.openxmlformats-officedocument\.[a-z0-9.-]+|vnd\.oasis\.opendocument\.[a-z0-9.-]+|x-git-(?:upload|receive)-pack-request)|(?:image|video|audio|font)/[a-z0-9][a-z0-9.-]*)(?:[;\s]|$)`

// wafJSONContentType matches the types that say their body is JSON by their
// suffix (rule 10007): JSON:API, ActivityPub, Git LFS, image manifests and
// others. Lowercase, followed by parameters or the end.
const wafJSONContentType = `^application/[a-z0-9][a-z0-9.-]*\+json(?:[;\s]|$)`

// wafGitPath matches the addresses git (and Git LFS) uses below a repository
// (rule 10009): /team/app.git/info/refs. CRS refuses every path with ".git/"
// in it, for .git folders published by accident (rule 930130). No segment may
// start with a dot, so /.git/config, /app/.git/info/refs and ".." don't match.
const wafGitPath = `^(?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)+\.git/(?:info/refs|git-(?:upload|receive)-pack|info/lfs/(?:locks(?:/verify|/[0-9A-Za-z]+/unlock)?|objects/(?:batch|[0-9a-f]{64}(?:/[0-9]+)?)))$`

// wafTail loads CRS's rules after the per-route rules.
const wafTail = "Include @owasp_crs/*.conf\n"

// wafFirstRouteRule is the first id of the per-route rules (10000 and
// 10001 are the body processors, 10002 the default body limit, 10003 the
// server action body processor, 10004 the allowed content types and
// methods, 10005 and 10006 the raw upload body processors, 10007 the JSON
// suffix types, 10008 git's compressed requests, 10009 git's addresses).
const wafFirstRouteRule = 10010

// WafRoutes returns the routes that get the firewall: those asking for it,
// except routes with clientAuth, the dashboard's system route (all upstreams
// local) and routes refused by the local policy (they answer 403 anyway).
// Sorted by route id.
func WafRoutes(routes []Route, o Options) []Route {
	var out []Route
	for _, r := range routes {
		if o.wafOn(r) {
			out = append(out, r)
		}
	}
	slices.SortFunc(out, func(a, b Route) int { return strings.Compare(string(a.Spec.ID), string(b.Spec.ID)) })
	return out
}

func (o Options) wafOn(r Route) bool {
	if o.Waf == nil || r.Spec.Waf == nil || r.Spec.ClientAuth != nil || o.localOnly(r) {
		return false
	}
	return r.Spec.Protection == nil || o.forwardAuthAllowed(r.Spec.Protection)
}

// wafDirectives renders the shared directive string for the given routes
// (WafRoutes order). Every interpolated value is re-checked against its
// grammar: a value that fails stops rendering (the manager then serves the
// routes without the firewall, docs/22 §6.6).
func wafDirectives(routes []Route, logAddress string) (string, error) {
	return wafDirectivesTraced(routes, logAddress, false)
}

// wafDirectivesTraced is wafDirectives, with the request trace's rules
// after CRS's when trace is set (docs/23 §3).
func wafDirectivesTraced(routes []Route, logAddress string, trace bool) (string, error) {
	ap, err := netip.ParseAddrPort(logAddress)
	if err != nil || !ap.Addr().IsLoopback() || ap.Port() == 0 {
		return "", errors.New("caddy: the firewall log address must be a loopback ip:port")
	}
	var b strings.Builder
	fmt.Fprintf(&b, wafHead, "http://"+ap.String()+waf.Path)
	id := wafFirstRouteRule
	next := func() (int, error) {
		if id >= traceRuleFirst { // 99997–99999 are the request trace's
			return 0, errors.New("caddy: too many firewall rules for the local rule id range")
		}
		id++
		return id - 1, nil
	}
	for _, r := range routes {
		w := r.Spec.Waf
		if err := r.Spec.ID.Validate(); err != nil {
			return "", fmt.Errorf("caddy: firewall route: %w", err)
		}
		match := fmt.Sprintf("SecRule REQUEST_HEADERS:%s \"@streq %s\"", WafRouteHeader, r.Spec.ID)
		if err := w.Mode.Validate(); err != nil {
			return "", fmt.Errorf("caddy: route %s: %w", r.Spec.ID, err)
		}
		if w.Mode == state.WafModeLog {
			n, err := next()
			if err != nil {
				return "", err
			}
			fmt.Fprintf(&b, "%s \"id:%d,phase:1,pass,nolog,ctl:ruleEngine=DetectionOnly\"\n", match, n)
		}
		switch w.InspectBodyKiB {
		case 0, state.WafInspectBodyDefaultKiB:
		case 128, 1024:
			id, err := next()
			if err != nil {
				return "", err
			}
			fmt.Fprintf(&b, "%s \"id:%d,phase:1,pass,nolog,ctl:requestBodyLimit=%d\"\n", match, id, w.InspectBodyBytes())
		default:
			return "", fmt.Errorf("caddy: route %s: inspectBodyKiB %d is not 32, 128 or 1024", r.Spec.ID, w.InspectBodyKiB)
		}
		switch w.Paranoia {
		case 0, 1:
		case 2:
			n, err := next()
			if err != nil {
				return "", err
			}
			fmt.Fprintf(&b, "%s \"id:%d,phase:1,pass,nolog,setvar:tx.blocking_paranoia_level=2\"\n", match, n)
		default:
			return "", fmt.Errorf("caddy: route %s: paranoia %d is not 1 or 2", r.Spec.ID, w.Paranoia)
		}
		for _, x := range w.Exclusions {
			if x.Rule.Validate() != nil || x.Rule < state.WafExcludableMin || x.Rule > state.WafExcludableMax {
				return "", fmt.Errorf("caddy: route %s: rule %d can't be excluded", r.Spec.ID, x.Rule)
			}
			if x.Path != "" && x.Path.Validate() != nil || x.Target != "" && x.Target.Validate() != nil {
				return "", fmt.Errorf("caddy: route %s: invalid exclusion of rule %d", r.Spec.ID, x.Rule)
			}
			ctl := "ctl:ruleRemoveById=" + strconv.Itoa(int(x.Rule))
			if x.Target != "" {
				ctl = "ctl:ruleRemoveTargetById=" + strconv.Itoa(int(x.Rule)) + ";" + string(x.Target)
			}
			n, err := next()
			if err != nil {
				return "", err
			}
			if x.Path == "" {
				fmt.Fprintf(&b, "%s \"id:%d,phase:1,pass,nolog,%s\"\n", match, n, ctl)
				continue
			}
			fmt.Fprintf(&b, "%s \"id:%d,phase:1,pass,nolog,chain\"\n", match, n)
			fmt.Fprintf(&b, "  SecRule REQUEST_FILENAME \"@beginsWith %s\" \"%s\"\n", x.Path, ctl)
		}
		for _, p := range w.UninspectedBodies {
			if err := p.Validate(); err != nil {
				return "", fmt.Errorf("caddy: route %s: %w", r.Spec.ID, err)
			}
			n, err := next()
			if err != nil {
				return "", err
			}
			fmt.Fprintf(&b, wafUninspectedBody, match, n, wafBodyPathRegexp(p))
		}
	}
	b.WriteString(wafTail)
	if trace {
		b.WriteString(traceRules)
	}
	return b.String(), nil
}

// wafUninspectedBody hands the POST bodies of one address over whole
// (Coraza's RAW, like rule 10005): the attack rules read parsed form and
// JSON fields, so they don't look inside. Whatever type the body names is
// accepted, and compressed bodies too, which CRS refuses because it can't
// look inside (rules 920420 and 920450).
const wafUninspectedBody = `%s "id:%d,phase:1,pass,nolog,chain"
  SecRule REQUEST_FILENAME "@rx %s" "t:none,chain"
  SecRule REQUEST_METHOD "@streq POST" "t:none,ctl:requestBodyProcessor=RAW,ctl:ruleRemoveById=920420,ctl:ruleRemoveTargetById=920450;REQUEST_HEADERS_NAMES:content-encoding"
`

// wafBodyPathRegexp matches exactly the addresses of p. A "*" segment has
// the grammar of the others, so an encoded slash or ".." never matches.
func wafBodyPathRegexp(p state.WafBodyPath) string {
	segments := strings.Split(string(p), "/")
	for i, s := range segments {
		if s == "*" {
			segments[i] = `[A-Za-z0-9_~-][A-Za-z0-9._~-]*`
		} else {
			segments[i] = regexp.QuoteMeta(s)
		}
	}
	return "^" + strings.Join(segments, "/") + "$"
}

// wafHandlers are the subroute entries of a firewalled route: the route
// header, the firewall with the shared directives, the header removed again.
// With the request trace, the firewall's transaction id is the request id
// the trace handler set (docs/23 §3), so the block page's reference is it too.
func wafHandlers(id state.RouteID, directives string, trace bool) []any {
	w := obj{"handler": "waf", "load_owasp_crs": true, "directives": directives}
	if trace {
		w["tx_id_req_header"] = traceRequestIDHeader
	}
	return []any{
		obj{"handle": []any{obj{"handler": "headers", "request": obj{"set": obj{WafRouteHeader: []string{string(id)}}}}}},
		obj{"handle": []any{w}},
		obj{"handle": []any{obj{"handler": "headers", "request": obj{"delete": []string{WafRouteHeader}}}}},
	}
}

// pageBlocked answers a request the firewall refused (403), with Coraza's
// transaction id as the reference (docs/22 §6.3).
var pageBlocked = errorPage{
	title:     "This request was blocked",
	text:      "It looked like an attack on this site. If you were doing something normal, send the reference below to the site’s owner.",
	owner:     "If this is your site: paste the reference into Ray in launchroom.",
	plain:     "launchroom: this request was blocked by the web firewall. Reference: " + wafReferencePlaceholder + "\n",
	host:      true,
	reference: true,
}

// wafReferencePlaceholder is the firewall's transaction id of a blocked
// request (coraza-caddy returns it as the handler error's id).
const wafReferencePlaceholder = "{http.error.id}"

// wafErrorRoute answers 403 errors of firewalled hosts with pageBlocked.
func (o Options) wafErrorRoute(hosts []string) obj {
	return obj{
		"match":    []any{obj{"host": hosts, "vars": obj{errorStatusPlaceholder: []string{"403"}}}},
		"handle":   []any{o.page(pageBlocked, 403)},
		"terminal": true,
	}
}

// WafSupport is what the running Caddy image says about its firewall
// module: launchroom-caddy carries the versions as image labels (deploy/
// images/caddy), and since the image is digest-pinned (docs/09 R31) the
// labels are as trustworthy as the binary. Zero value: no module.
type WafSupport struct {
	Engine, RuleSet state.WafLabel
}

// Image labels of launchroom-caddy naming the firewall versions.
const (
	LabelWafEngine  = "io.vantezzen.launchroom.waf.engine"
	LabelWafRuleSet = "io.vantezzen.launchroom.waf.ruleset"
)

// WafSupportOf reads the labels of a Caddy container (image labels are
// merged into container labels). Labels failing their grammar count as no
// module.
func WafSupportOf(labels map[string]string) WafSupport {
	e, r := state.WafLabel(labels[LabelWafEngine]), state.WafLabel(labels[LabelWafRuleSet])
	if e.Validate() != nil || r.Validate() != nil {
		return WafSupport{}
	}
	return WafSupport{Engine: e, RuleSet: r}
}

// Available reports whether the module is there.
func (s WafSupport) Available() bool { return s.Engine != "" }
