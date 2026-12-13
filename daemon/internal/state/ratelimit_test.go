package state

import (
	"strings"
	"testing"
)

func TestRateLimitFixture(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.rate-limit.json", &s); err != nil {
		t.Fatal(err)
	}
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	l := s.Routes[0].RateLimit
	if l == nil || l.Mode != RateLimitBlock || len(l.Rules) != 2 || l.Rules[1].Prefix != "/login" || l.Except[0] != "/health" {
		t.Fatalf("decoded %+v", l)
	}
	if s.Routes[1].RateLimit.Mode != RateLimitLog {
		t.Fatalf("log only %+v", s.Routes[1].RateLimit)
	}
}

func TestRateLimitValidation(t *testing.T) {
	ok := func() RouteSpec {
		var s NodeState
		if err := decodeFixture(t, "node-state.rate-limit.json", &s); err != nil {
			t.Fatal(err)
		}
		return s.Routes[0]
	}
	cases := map[string]func(r *RouteSpec){
		"mode":           func(r *RouteSpec) { r.RateLimit.Mode = "drop" },
		"no rules":       func(r *RouteSpec) { r.RateLimit.Rules = nil },
		"zero requests":  func(r *RouteSpec) { r.RateLimit.Rules[0].Requests = 0 },
		"too many":       func(r *RouteSpec) { r.RateLimit.Rules[0].Requests = MaxRateLimitRequests + 1 },
		"zero window":    func(r *RouteSpec) { r.RateLimit.Rules[0].WindowSeconds = 0 },
		"long window":    func(r *RouteSpec) { r.RateLimit.Rules[0].WindowSeconds = MaxRateLimitWindow + 1 },
		"bad prefix":     func(r *RouteSpec) { r.RateLimit.Rules[1].Prefix = "/login/../admin" },
		"placeholder":    func(r *RouteSpec) { r.RateLimit.Except = []RoutePathPrefix{"/{env.X}"} },
		"duplicate rule": func(r *RouteSpec) { r.RateLimit.Rules = append(r.RateLimit.Rules, r.RateLimit.Rules[0]) },
		"duplicate exc.": func(r *RouteSpec) { r.RateLimit.Except = []RoutePathPrefix{"/a", "/a"} },
		"nine rules":     func(r *RouteSpec) { r.RateLimit.Rules = make([]RateLimitRule, 9) },
		"redirect route": func(r *RouteSpec) {
			r.Upstreams = nil
			r.Redirect = &RouteRedirect{URL: "https://x.example.com", Status: 308}
		},
		"stopped route": func(r *RouteSpec) { r.Upstreams = nil; r.Stopped = true },
		"maintenance":   func(r *RouteSpec) { r.Upstreams = nil; r.Maintenance = true },
	}
	for name, mut := range cases {
		r := ok()
		mut(&r)
		e := &errs{}
		r.validate(e, "routes[0]", nil)
		if e.err() == nil || !strings.Contains(e.err().Error(), "rateLimit") {
			t.Errorf("%s: %v", name, e.err())
		}
	}
	r := ok()
	e := &errs{}
	r.validate(e, "routes[0]", nil)
	if strings.Contains(errString(e), "rateLimit") {
		t.Errorf("valid rate limit refused: %v", e.err())
	}
}

func errString(e *errs) string {
	if err := e.err(); err != nil {
		return err.Error()
	}
	return ""
}
