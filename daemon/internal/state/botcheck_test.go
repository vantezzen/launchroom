package state

import (
	"encoding/base64"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

func TestBotCheckFixture(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.bot-check.json", &s); err != nil {
		t.Fatal(err)
	}
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	b := s.Routes[0].BotCheck
	if b == nil || b.Mode != BotCheckOn || len(b.Except) != 2 || b.Except[0] != "/webhooks" {
		t.Fatalf("decoded %+v", b)
	}
	if s.Routes[1].BotCheck.Mode != BotCheckLog || s.Routes[1].RateLimit == nil {
		t.Fatalf("log only %+v", s.Routes[1].BotCheck)
	}
	if s.Ingress == nil || s.Ingress.BotCheck == nil {
		t.Fatal("ingress.botCheck missing")
	}
}

func TestBotCheckValidation(t *testing.T) {
	ok := func() RouteSpec {
		var s NodeState
		if err := decodeFixture(t, "node-state.bot-check.json", &s); err != nil {
			t.Fatal(err)
		}
		return s.Routes[0]
	}
	tooMany := make([]RoutePathPrefix, MaxBotCheckExcept+1)
	for i := range tooMany {
		tooMany[i] = RoutePathPrefix("/p" + strings.Repeat("x", i+1))
	}
	cases := map[string]func(r *RouteSpec){
		"mode":       func(r *RouteSpec) { r.BotCheck.Mode = "block" },
		"bad except": func(r *RouteSpec) { r.BotCheck.Except = []RoutePathPrefix{"/a/../b"} },
		"duplicate":  func(r *RouteSpec) { r.BotCheck.Except = []RoutePathPrefix{"/a", "/a"} },
		"too many":   func(r *RouteSpec) { r.BotCheck.Except = tooMany },
		"redirect": func(r *RouteSpec) {
			r.Redirect = &RouteRedirect{URL: "https://example.org", Status: 301}
			r.Upstreams = nil
		},
		"stopped":     func(r *RouteSpec) { r.Stopped = true; r.Upstreams = nil },
		"maintenance": func(r *RouteSpec) { r.Maintenance = true; r.Upstreams = nil },
		"protected": func(r *RouteSpec) {
			r.Protection = &RouteProtection{ForwardAuth: ForwardAuth{URL: "https://dash.example.com/forward-auth/previews"}}
		},
	}
	for name, mutate := range cases {
		t.Run(name, func(t *testing.T) {
			r := ok()
			mutate(&r)
			var e errs
			r.validate(&e, "routes[0]", map[WorkloadID]bool{"wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7": true})
			if e.err() == nil || !strings.Contains(e.err().Error(), "botCheck") {
				t.Fatalf("want a botCheck error, got %v", e.err())
			}
		})
	}
}

func TestBotCheckKeyOf(t *testing.T) {
	k1 := secret.Secret(base64.StdEncoding.EncodeToString([]byte(strings.Repeat("a", 32))))
	k2 := secret.Secret(base64.StdEncoding.EncodeToString([]byte(strings.Repeat("b", 32))))
	got, err := BotCheckKeyOf(map[string]secret.Secret{"key": k1, "keyId": "7", "previousKey": k2, "previousKeyId": "6"})
	if err != nil || got.ID != 7 || got.PreviousID != 6 || got.Key.Reveal() != strings.Repeat("a", 32) {
		t.Fatalf("got %+v, %v", got, err)
	}
	if got, err := BotCheckKeyOf(map[string]secret.Secret{"key": k1, "keyId": "7"}); err != nil || got.PreviousID != 0 {
		t.Fatalf("without previous: %+v, %v", got, err)
	}
	bad := []map[string]secret.Secret{
		{"key": "c2hvcnQ=", "keyId": "7"},
		{"key": k1, "keyId": "0"},
		{"key": k1, "keyId": "7", "previousKey": k2},
		{"key": k1, "keyId": "7", "previousKey": k2, "previousKeyId": "7"},
		{"key": k1, "keyId": "7", "other": "x"},
	}
	for i, v := range bad {
		if _, err := BotCheckKeyOf(v); err == nil {
			t.Fatalf("case %d accepted", i)
		} else if strings.Contains(err.Error(), k1.Reveal()) {
			t.Fatalf("case %d: error carries the key", i)
		}
	}
	s := &IngressSecret{ServerID: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", Purpose: IngressSecretBotCheck, Values: map[string]secret.Secret{"key": k1, "keyId": "7"}}
	if err := s.Validate(); err != nil {
		t.Fatalf("valid secret refused: %v", err)
	}
	s.Values["previousKey"] = k2
	if err := s.Validate(); err == nil {
		t.Fatal("previousKey without previousKeyId accepted")
	}
}
