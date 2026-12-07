package state

import (
	"strings"
	"testing"
)

func TestCaddyIngressValidation(t *testing.T) {
	ns := validNodeStateForStandby(t)
	ns.System.Caddy.Ingress = "maybe"
	if err := ns.Validate(); err == nil || !strings.Contains(err.Error(), "system.caddy.ingress") {
		t.Fatalf("unknown mode: %v", err)
	}
	ns.System.Caddy.Ingress = IngressStandby
	ns.System.Caddy.Enabled, ns.System.Caddy.Image = false, ""
	if err := ns.Validate(); err == nil || !strings.Contains(err.Error(), "only allowed when enabled") {
		t.Fatalf("standby without caddy: %v", err)
	}
}

func validNodeStateForStandby(t *testing.T) *NodeState {
	t.Helper()
	ns, err := Decode[NodeState]([]byte(readFixture(t, "node-state.standby.json")))
	if err != nil {
		t.Fatal(err)
	}
	if !ns.System.Caddy.Standby() {
		t.Fatal("fixture is not in standby")
	}
	return ns
}

func TestStandbyStatusValidation(t *testing.T) {
	r, err := Decode[Report]([]byte(readFixture(t, "report.standby.json")))
	if err != nil {
		t.Fatal(err)
	}
	r.Ingress.Standby.Ports[1].Process = "nginx" // a free port has no holder
	if err := r.Validate(); err == nil || !strings.Contains(err.Error(), "ingress.standby.ports[1].process") {
		t.Fatalf("holder on a free port: %v", err)
	}
	r.Ingress.Standby.Ports[1].Process = ""
	r.Ingress.Mode = IngressPublic
	if err := r.Validate(); err == nil || !strings.Contains(err.Error(), "only sent in standby") {
		t.Fatalf("standby status in public mode: %v", err)
	}
}

func TestDNSCovers(t *testing.T) {
	d := &DNSChallengeSpec{Domains: []Hostname{"example.com"}}
	for h, want := range map[Hostname]bool{"example.com": true, "dash.example.com": true, "a.b.example.com": true, "badexample.com": false, "example.org": false} {
		if d.Covers(h) != want {
			t.Errorf("%s: %v", h, !want)
		}
	}
	var none *DNSChallengeSpec
	if none.Covers("example.com") {
		t.Error("nil provider covers")
	}
}
