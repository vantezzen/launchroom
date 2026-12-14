package caddy

import (
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Bot protection at the edge (D158, docs/22 §6.9): one lr_bot_check
// handler per route with RouteSpec.botCheck (launchroom-caddy's module,
// deploy/images/caddy/lrbotcheck), after the rate limits and before the
// web firewall, skipped for the route's canonical exceptions like the rate
// limit. The module decides who is checked, serves the challenge page and
// its solve endpoint itself and marks what it did in the var lr_bot_check
// (the access line's lr_bot, the ray). Its keys are the team's
// (IngressSpec.botCheck), written into the secrets directory; without a
// usable key or without the module the route is served unprotected (fail
// open, like the firewall and the rate limits).

// LabelBotCheck is the image label of launchroom-caddy builds with the bot
// check module (value "1").
const LabelBotCheck = "io.vantezzen.launchroom.botcheck"

// BotCheckSupported reads the bot check module label of a Caddy container
// (image labels are merged into container labels, and the image is
// digest-pinned, so the label is as trustworthy as the binary).
func BotCheckSupported(labels map[string]string) bool {
	return labels[LabelBotCheck] == "1"
}

const (
	botCheckHandler = "lr_bot_check"
	// BotCheckVar is what the module sets: challenged, passed, failed,
	// crawler, detected (log only) or pass (a valid pass cookie).
	BotCheckVar = "lr_bot_check"
	// BotCheckSolvePath is the module's solve endpoint: never excepted,
	// or a challenge page would send its answer to the app.
	BotCheckSolvePath = "/.well-known/launchroom/bot-check"
)

// Container paths of the team's bot check keys: the IngressSecret's "key"
// and "previousKey" values (standard base64 of 32 bytes), never in the
// config.
const (
	BotCheckKeyFile         = SecretsDir + "/bot-check-key"
	BotCheckPreviousKeyFile = SecretsDir + "/bot-check-previous-key"
)

// BotCheckOptions turns the bot check on. Set only when the running Caddy
// carries the module and the team's key could be opened.
type BotCheckOptions struct {
	// KeyID signs; PreviousKeyID (0: none) still verifies.
	KeyID, PreviousKeyID uint32
}

func (b *BotCheckOptions) keys() []any {
	keys := []any{obj{"id": b.KeyID, "file": BotCheckKeyFile}}
	if b.PreviousKeyID != 0 && b.PreviousKeyID != b.KeyID {
		keys = append(keys, obj{"id": b.PreviousKeyID, "file": BotCheckPreviousKeyFile})
	}
	return keys
}

// botCheckRoutes are the subroute entries of a route's bot check: the
// handler, unless the request target is one of the route's canonical
// exceptions. nil without a bot check, the module or a key, and on
// protected routes (their session check comes first; the dashboard never
// sends one there and validation refuses it).
func (o Options) botCheckRoutes(r state.RouteSpec) []any {
	if o.BotCheck == nil || r.BotCheck == nil || r.Protection != nil {
		return nil
	}
	h := obj{"handler": botCheckHandler, "mode": string(r.BotCheck.Mode), "keys": o.BotCheck.keys()}
	route := obj{"handle": []any{h}}
	var except []state.RoutePathPrefix
	for _, p := range r.BotCheck.Except {
		if s := string(p); BotCheckSolvePath == s || strings.HasPrefix(BotCheckSolvePath, s+"/") {
			continue
		}
		except = append(except, p)
	}
	if len(except) > 0 {
		route["match"] = []any{obj{"not": []any{exceptMatcher(except)}}}
	}
	return []any{route}
}
