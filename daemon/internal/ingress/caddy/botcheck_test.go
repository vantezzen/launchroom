package caddy

import (
	"context"
	"encoding/base64"
	"errors"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func botCheckedRoute(mode state.BotCheckMode) Route {
	r := rateLimitedRoute(state.RateLimitBlock)
	r.Spec.ID = "rt_01J9Z8X7W6V5T4S3R2Q1P0N9B1"
	r.Spec.Hosts = []state.Hostname{"shop.example.com"}
	r.Spec.BotCheck = &state.RouteBotCheck{Mode: mode, Except: []state.RoutePathPrefix{"/webhooks", "/.well-known/launchroom"}}
	return r
}

var botOpts = &BotCheckOptions{KeyID: 7, PreviousKeyID: 6}

// TestRenderBotCheck pins both modes (D158): the handler after the rate
// limits and before the firewall, the canonical exceptions (never the solve
// endpoint), both keys by file, and the access line field.
func TestRenderBotCheck(t *testing.T) {
	for name, mode := range map[string]state.BotCheckMode{"botcheck-on": state.BotCheckOn, "botcheck-log": state.BotCheckLog} {
		t.Run(name, func(t *testing.T) {
			opts := renderOpts
			opts.RateLimit = true
			opts.BotCheck = botOpts
			opts.AccessLogAddress = "127.0.0.1:2022"
			cfg, err := Render([]Route{botCheckedRoute(mode)}, opts)
			if err != nil {
				t.Fatal(err)
			}
			golden(t, name, cfg)
			negotiated(t, cfg)
			s := string(cfg)
			rl, bc := strings.Index(s, `"handler": "lr_rate_limit"`), strings.Index(s, `"handler": "lr_bot_check"`)
			if rl < 0 || bc < 0 || rl > bc {
				t.Fatalf("the bot check must follow the rate limits (rate limit at %d, bot check at %d)", rl, bc)
			}
			if !strings.Contains(s, `"key": "`+"lr_bot"+`"`) || !strings.Contains(s, BotCheckKeyFile) || !strings.Contains(s, BotCheckPreviousKeyFile) {
				t.Fatal("access line field or key files missing")
			}
			if strings.Contains(s, `\\.well-known/launchroom`) || strings.Contains(s, "/.well-known/launchroom|") {
				t.Fatal("an exception covering the solve endpoint was rendered")
			}
		})
	}
}

func TestBotCheckOrderAgainstTheFirewall(t *testing.T) {
	opts := renderOpts
	opts.BotCheck = botOpts
	sub := flatten(opts.botCheckRoutes(botCheckedRoute(state.BotCheckOn).Spec))
	if !strings.Contains(sub, `"mode":"on"`) || !strings.Contains(sub, `"not":[{"not":`) && !strings.Contains(sub, `"not":[{"vars_regexp"`) {
		t.Fatalf("handler route: %s", sub)
	}
	if !strings.Contains(sub, "webhooks") {
		t.Fatalf("exception missing: %s", sub)
	}
}

func TestBotCheckIsLeftOut(t *testing.T) {
	r := botCheckedRoute(state.BotCheckOn)
	opts := renderOpts
	// Without the module or a key.
	if out := opts.botCheckRoutes(r.Spec); out != nil {
		t.Fatalf("rendered without options: %v", out)
	}
	opts.BotCheck = &BotCheckOptions{KeyID: 7}
	// One key only: no previous key file.
	if out := flatten(opts.botCheckRoutes(r.Spec)); strings.Contains(out, BotCheckPreviousKeyFile) {
		t.Fatalf("previous key rendered: %s", out)
	}
	// Protected routes: the session check comes first.
	r.Spec.Protection = &state.RouteProtection{ForwardAuth: state.ForwardAuth{URL: "https://dash.example.com/auth/preview"}}
	if out := opts.botCheckRoutes(r.Spec); out != nil {
		t.Fatalf("rendered on a protected route: %v", out)
	}
	// No bot check on the route.
	r = botCheckedRoute(state.BotCheckOn)
	r.Spec.BotCheck = nil
	if out := opts.botCheckRoutes(r.Spec); out != nil {
		t.Fatal("rendered without a bot check")
	}
	// Stopped routes never reach the app's handlers.
	r = botCheckedRoute(state.BotCheckOn)
	r.Spec.Stopped, r.Spec.RateLimit = true, nil
	cfg, err := Render([]Route{r}, opts)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(cfg), "lr_bot_check") {
		t.Fatal("stopped route got a bot check")
	}
}

func TestBotCheckOnStaticRoutes(t *testing.T) {
	opts := renderOpts
	opts.BotCheck = botOpts
	r := botCheckedRoute(state.BotCheckOn)
	r.Spec.Upstreams, r.Dial = nil, nil
	r.Spec.Static = &state.RouteStatic{Site: siteA}
	r.StaticRoots = map[state.StaticSiteID]string{siteA: siteRoot(siteA)}
	cfg, err := Render([]Route{r}, opts)
	if err != nil {
		t.Fatal(err)
	}
	s := string(cfg)
	bc, fs := strings.Index(s, "lr_bot_check"), strings.Index(s, "file_server")
	if bc < 0 || fs < 0 || bc > fs {
		t.Fatalf("a static site must be served after the bot check (bot check at %d, files at %d)", bc, fs)
	}
}

func TestBotCheckLabel(t *testing.T) {
	if !BotCheckSupported(map[string]string{LabelBotCheck: "1"}) || BotCheckSupported(map[string]string{LabelBotCheck: "0"}) || BotCheckSupported(nil) {
		t.Fatal("label")
	}
}

// TestPlanWritesTheTeamKeys: the opened key set becomes two files and the
// render options; an unusable key set leaves the routes unprotected and
// writes nothing.
func TestPlanWritesTheTeamKeys(t *testing.T) {
	k1 := secret.Secret(base64.StdEncoding.EncodeToString([]byte(strings.Repeat("a", 32))))
	k2 := secret.Secret(base64.StdEncoding.EncodeToString([]byte(strings.Repeat("b", 32))))
	open := func(vals map[string]secret.Secret) *Manager {
		return NewManager(ManagerOptions{ServerID: srvID, OpenSecret: func(_ state.Sealed, p state.IngressSecretPurpose) (map[string]secret.Secret, error) {
			if p != state.IngressSecretBotCheck {
				return nil, errors.New("wrong purpose")
			}
			return vals, nil
		}})
	}
	spec := &state.IngressSpec{BotCheck: &state.Sealed{Sealed: "x"}}
	p := open(map[string]secret.Secret{"key": k1, "keyId": "7", "previousKey": k2, "previousKeyId": "6"}).plan(context.Background(), spec)
	if p.botCheck == nil || p.botCheck.KeyID != 7 || p.botCheck.PreviousKeyID != 6 || p.files[BotCheckKeyFile] != k1 || p.files[BotCheckPreviousKeyFile] != k2 {
		t.Fatalf("plan %+v", p.botCheck)
	}
	p = open(map[string]secret.Secret{"key": k1, "keyId": "7"}).plan(context.Background(), spec)
	if p.botCheck == nil || p.botCheck.PreviousKeyID != 0 || !p.files[BotCheckPreviousKeyFile].IsZero() {
		t.Fatalf("one key: %+v", p.botCheck)
	}
	p = open(map[string]secret.Secret{"key": "short", "keyId": "7"}).plan(context.Background(), spec)
	if p.botCheck != nil || !p.files[BotCheckKeyFile].IsZero() || len(p.notes) == 0 || strings.Contains(p.notes[0], "short") {
		t.Fatalf("unusable key: %+v %v", p.botCheck, p.notes)
	}
	// Without ingress.botCheck the files are emptied (a removed key).
	p = open(nil).plan(context.Background(), &state.IngressSpec{})
	if _, ok := p.files[BotCheckKeyFile]; !ok || p.botCheck != nil {
		t.Fatal("stale key files are not overwritten")
	}
}
