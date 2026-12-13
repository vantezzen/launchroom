package state

import (
	"strings"
	"testing"
)

func staticFixture(t *testing.T) NodeState {
	t.Helper()
	var s NodeState
	if err := decodeFixture(t, "node-state.static-site.json", &s); err != nil {
		t.Fatal(err)
	}
	return s
}

func TestStaticSiteFixture(t *testing.T) {
	s := staticFixture(t)
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	r := s.Routes[0]
	if r.Static == nil || !r.Static.SPA || r.Static.Site != s.StaticSites[0].ID || len(r.Upstreams) != 0 || len(r.Static.Fallback) != 1 {
		t.Fatalf("route static %+v", r.Static)
	}
	if p := r.Paths[0]; p.Static == nil || p.Static.Site != s.StaticSites[2].ID || !p.Strip {
		t.Fatalf("path static %+v", p)
	}
	if s.Routes[1].Static.Base != "/app" {
		t.Fatalf("base %+v", s.Routes[1].Static)
	}
	var rep Report
	if err := decodeFixture(t, "report.static-sites.json", &rep); err != nil {
		t.Fatal(err)
	}
	if err := rep.Validate(); err != nil {
		t.Fatal(err)
	}
	if rep.StaticSites[0].State != StaticSiteReady || rep.StaticSites[0].Files != 42 || rep.StaticSites[2].Failure != StaticFailureTooLarge {
		t.Fatalf("report %+v", rep.StaticSites)
	}
}

func TestStaticSiteID(t *testing.T) {
	// The dashboard computes the same: hash('sha256', "$image\n$root").
	got := StaticSiteIDFor("127.0.0.1:5000/apps/svc_01j9z8x7w6v5t4s3r2q1p0n9n2@sha256:4b5e57f6eb2f42b9039b3d1e13929295f231749c510cbe341cd68036d9af97e2", "/app/dist")
	if got != "a9bffb24cf9680f65c2c950a0ef5b636b3d3faf62b58538fdaa56bc5a9ac4e3c" {
		t.Fatalf("id %s", got)
	}
}

func TestStaticSiteValidation(t *testing.T) {
	cases := map[string]struct {
		mut  func(s *NodeState)
		want string
	}{
		"id not of image": {func(s *NodeState) { s.StaticSites[0].Root = "/app/build" }, "staticSites[0].id"},
		"foreign image": {func(s *NodeState) {
			s.StaticSites[0].Image = "ghcr.io/x/y@sha256:4b5e57f6eb2f42b9039b3d1e13929295f231749c510cbe341cd68036d9af97e2"
			s.StaticSites[0].ID = StaticSiteIDFor(s.StaticSites[0].Image, s.StaticSites[0].Root)
		}, "staticSites[0].image"},
		"duplicate site": {func(s *NodeState) { s.StaticSites = append(s.StaticSites, s.StaticSites[0]) }, "staticSites.id"},
		"unknown site":   {func(s *NodeState) { s.StaticSites = s.StaticSites[1:] }, "routes[0].static.site"},
		"unknown path site": {func(s *NodeState) {
			s.StaticSites = []StaticSiteSpec{s.StaticSites[0], s.StaticSites[1]}
		}, "routes[0].paths[0].static.site"},
		"static and upstreams": {func(s *NodeState) {
			s.Routes[0].Upstreams = []RouteUpstream{{Address: "100.64.0.9:31002"}}
		}, "routes[0].upstreams"},
		"static path upstreams": {func(s *NodeState) {
			s.Routes[0].Paths[0].Upstreams = []RouteUpstream{{Address: "100.64.0.9:31002"}}
		}, "routes[0].paths[0].upstreams"},
		"stopped":      {func(s *NodeState) { s.Routes[0].Stopped = true; s.Routes[0].Paths = nil }, "routes[0].static"},
		"maintenance":  {func(s *NodeState) { s.Routes[0].Maintenance = true; s.Routes[0].Paths = nil }, "routes[0].static"},
		"bad base":     {func(s *NodeState) { s.Routes[1].Static.Base = "/app/../x" }, "routes[1].static.base"},
		"own fallback": {func(s *NodeState) { s.Routes[0].Static.Fallback = []StaticSiteID{s.Routes[0].Static.Site} }, "routes[0].static.fallback[0]"},
		"unknown fallback": {func(s *NodeState) {
			s.Routes[0].Static.Fallback = []StaticSiteID{"0000000000000000000000000000000000000000000000000000000000000000"}
		}, "routes[0].static.fallback[0]"},
		"four fallbacks": {func(s *NodeState) {
			s.Routes[0].Static.Fallback = []StaticSiteID{s.StaticSites[1].ID, s.StaticSites[2].ID, s.StaticSites[1].ID, s.StaticSites[2].ID}
		}, "routes[0].static.fallback"},
	}
	for name, c := range cases {
		s := staticFixture(t)
		c.mut(&s)
		err := s.Validate()
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: want an error at %s, got %v", name, c.want, err)
		}
	}
}

func TestStaticSummaryValidation(t *testing.T) {
	s := BuildSummary{Builder: BuilderRailpack, BuilderReason: ReasonRailpack, Static: &StaticOutput{Root: "/app/dist", SPA: true}}
	e := &errs{}
	s.validate(e, "summary")
	if e.err() != nil {
		t.Fatal(e.err())
	}
	s.StaticKept = StaticKeptCaddyfile
	e = &errs{}
	s.validate(e, "summary")
	if e.err() == nil || !strings.Contains(e.err().Error(), "staticKept") {
		t.Fatalf("static with a kept reason: %v", e.err())
	}
	s = BuildSummary{Builder: BuilderRailpack, BuilderReason: ReasonRailpack, StaticKept: "other"}
	e = &errs{}
	s.validate(e, "summary")
	if e.err() == nil {
		t.Fatal("unknown kept reason accepted")
	}
	for _, root := range []ContainerPath{"/", "/app/../etc", "relative"} {
		s = BuildSummary{Builder: BuilderRailpack, BuilderReason: ReasonRailpack, Static: &StaticOutput{Root: root}}
		e = &errs{}
		s.validate(e, "summary")
		if e.err() == nil {
			t.Errorf("root %q accepted", root)
		}
	}
}
