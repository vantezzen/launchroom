package state

import (
	"fmt"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

// Bot protection at the edge (D158, docs/05 §4, docs/22 §6.9). A route's
// bot check is typed (RouteSpec.botCheck) and rendered by launchroomd into
// launchroom's own Caddy module (lr_bot_check, deploy/images/caddy/
// lrbotcheck); no handler config crosses the protocol. The module signs its
// challenges and pass cookies with the team's key, sealed into every edge
// of the team as IngressSpec.botCheck, so a visitor who passed on one edge
// passes on every other. Counts ride in the per-minute request metrics
// (RequestMetricSample.bot*).

// FeatureBotCheck announces RouteSpec.botCheck, IngressSpec.botCheck and
// RequestMetricSample.botChallenged/botPassed/botFailed/botCrawler/
// botDetected. launchroomd announces it only while the running, pinned
// Caddy carries the bot check module (image label
// io.vantezzen.launchroom.botcheck=1).
const FeatureBotCheck DaemonFeature = "botCheck"

// MaxBotCheckExcept bounds a route's excluded paths.
const MaxBotCheckExcept = 16

var botCheckModes = []string{string(BotCheckOn), string(BotCheckLog)}

// RouteBotCheck shows browser-looking visitors that haven't passed yet a
// short proof-of-work page before the route serves them. Omitted: off.
// Only GET requests that accept HTML, carry a browser user agent and no
// Authorization header are checked; robots.txt, sitemaps, /.well-known,
// /favicon.ico, /api and search engines verified by user agent and
// published address ranges always pass (the module's fixed rules).
type RouteBotCheck struct {
	// Mode on serves the challenge; log only counts who would get it.
	Mode BotCheckMode `json:"mode"`
	// Except are path prefixes never checked (webhook landing pages,
	// embeds). Like RateLimit.except, only a request target that is
	// already canonical under a prefix is excepted.
	Except []RoutePathPrefix `json:"except,omitzero" jsonschema:"maxItems=16,uniqueItems=true"`
}

func (b *RouteBotCheck) validate(e *errs, p string) {
	e.check(p+".mode", b.Mode)
	checkCount(e, p+".except", len(b.Except), 0, MaxBotCheckExcept)
	for i, x := range b.Except {
		e.check(idx(p+".except", i), x)
	}
	unique(e, p+".except", b.Except)
}

// validateBotCheck checks how a bot check combines with the rest of the
// route: only a route that serves an app or its files has one, never a
// protected (preview) route, whose session check comes first anyway.
func (r RouteSpec) validateBotCheck(e *errs, p string) {
	if r.BotCheck == nil {
		return
	}
	r.BotCheck.validate(e, p+".botCheck")
	switch {
	case r.Redirect != nil:
		e.addf(p+".botCheck", "a redirect route has no bot check")
	case r.Stopped:
		e.addf(p+".botCheck", "a stopped route has no bot check")
	case r.Maintenance:
		e.addf(p+".botCheck", "a route in maintenance has no bot check")
	case r.ClientAuth != nil:
		e.addf(p+".botCheck", "a route with client certificates has no bot check")
	case r.Protection != nil:
		e.addf(p+".botCheck", "a protected route has no bot check")
	}
}

// BotCheckMode is how a route's bot check acts.
type BotCheckMode string

// Modes (off = RouteSpec.botCheck omitted).
const (
	BotCheckOn  BotCheckMode = "on"
	BotCheckLog BotCheckMode = "log"
)

// ProtocolSchema implements SchemaDescriber.
func (BotCheckMode) ProtocolSchema() ScalarSchema { return enumSchema(botCheckModes) }

// Validate checks the value.
func (v BotCheckMode) Validate() error {
	return checkEnum("bot check mode", string(v), botCheckModes)
}

// BotCheckKey is an opened bot check key set: the team's current key and,
// for 7 days after a rotation, the previous one (pass cookies it signed
// stay valid).
type BotCheckKey struct {
	ID  uint32
	Key secret.Secret // 32 raw bytes
	// PreviousID is 0 without a previous key.
	PreviousID  uint32
	PreviousKey secret.Secret
}

// BotCheckKeyOf reads the values of an opened IngressSecret of purpose
// "bot_check": "key" and "keyId", optionally "previousKey" and
// "previousKeyId" (both or neither). Errors never contain a key.
func BotCheckKeyOf(vals map[string]secret.Secret) (BotCheckKey, error) {
	for k := range vals {
		switch k {
		case "key", "keyId", "previousKey", "previousKeyId":
		default:
			return BotCheckKey{}, fmt.Errorf("unknown value %q for purpose bot_check", truncate(k))
		}
	}
	key, err := traceKey(vals["key"])
	if err != nil {
		return BotCheckKey{}, fmt.Errorf("key %w", err)
	}
	id, err := ParseTraceKeyID(vals["keyId"].Reveal())
	if err != nil {
		return BotCheckKey{}, fmt.Errorf("keyId %w", err)
	}
	out := BotCheckKey{ID: id, Key: key}
	_, hasPrev := vals["previousKey"]
	_, hasPrevID := vals["previousKeyId"]
	if hasPrev != hasPrevID {
		return BotCheckKey{}, fmt.Errorf("previousKey and previousKeyId go together")
	}
	if hasPrev {
		if out.PreviousKey, err = traceKey(vals["previousKey"]); err != nil {
			return BotCheckKey{}, fmt.Errorf("previousKey %w", err)
		}
		if out.PreviousID, err = ParseTraceKeyID(vals["previousKeyId"].Reveal()); err != nil {
			return BotCheckKey{}, fmt.Errorf("previousKeyId %w", err)
		}
		if out.PreviousID == out.ID {
			return BotCheckKey{}, fmt.Errorf("previousKeyId must differ from keyId")
		}
	}
	return out, nil
}
