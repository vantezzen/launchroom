package caddy

import (
	"crypto/tls"
	"encoding/json"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker/dockerfake"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// standbyRoutes: a host the DNS provider covers (acme), one it doesn't
// (on-demand custom domain), one more covered on-demand host, an internal
// one and a wildcard route under the provider's domain.
func standbyRoutes() []Route {
	specs := []state.RouteSpec{
		{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9", Hosts: []state.Hostname{"shop.example.com"}, TLS: state.TLSACME, Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}}},
		{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NA", Hosts: []state.Hostname{"custom.example.org"}, TLS: state.TLSOnDemand, Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}}},
		{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NB", Hosts: []state.Hostname{"web.localhost"}, TLS: state.TLSInternal, Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}}},
		{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9NC", Hosts: []state.Hostname{"blog.example.com"}, TLS: state.TLSOnDemand, Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}}},
		{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9ND", Hosts: []state.Hostname{"web.p1.apps.example.com"}, TLS: state.TLSWildcard, Upstreams: []state.RouteUpstream{{Workload: wlA, Port: 3000}}},
	}
	return ResolveRoutes(specs, resolver(map[state.WorkloadID]ingress.Endpoint{
		wlA: {Addr: netip.MustParseAddr("10.231.4.5"), Serving: true, Ready: true},
	}))
}

func standbyOpts() Options {
	o := renderOpts
	o.Standby, o.HTTPPort, o.HTTPSPort = true, 18080, 18443
	return o
}

type renderedTLS struct {
	Apps struct {
		HTTP struct {
			HTTPPort  int `json:"http_port"`
			HTTPSPort int `json:"https_port"`
			Servers   map[string]struct {
				Listen         []string       `json:"listen"`
				AutomaticHTTPS map[string]any `json:"automatic_https"`
			} `json:"servers"`
		} `json:"http"`
		TLS struct {
			Certificates struct {
				Automate []string `json:"automate"`
			} `json:"certificates"`
			Automation struct {
				Policies []struct {
					Subjects []string         `json:"subjects"`
					OnDemand bool             `json:"on_demand"`
					Issuers  []map[string]any `json:"issuers"`
				} `json:"policies"`
			} `json:"automation"`
		} `json:"tls"`
	} `json:"apps"`
}

func parseRendered(t *testing.T, cfg []byte) renderedTLS {
	t.Helper()
	var r renderedTLS
	if err := json.Unmarshal(cfg, &r); err != nil {
		t.Fatal(err)
	}
	return r
}

// The standby edge (D141): loopback listeners on the standby ports,
// certificates only for the internal CA and the DNS-covered hosts, by
// DNS-01 with HTTP-01 and TLS-ALPN-01 off, nothing on demand.
func TestRenderStandby(t *testing.T) {
	dns := &state.DNSChallengeSpec{Provider: state.DNSCloudflare, Domains: []state.Hostname{"example.com"}}
	cfg, err := RenderTLS(standbyRoutes(), TLS{DNS: dns}, standbyOpts())
	if err != nil {
		t.Fatal(err)
	}
	r := parseRendered(t, cfg)
	if r.Apps.HTTP.HTTPPort != 18080 || r.Apps.HTTP.HTTPSPort != 18443 {
		t.Errorf("ports %d/%d", r.Apps.HTTP.HTTPPort, r.Apps.HTTP.HTTPSPort)
	}
	if got := r.Apps.HTTP.Servers[serverHTTPS].Listen; !slices.Equal(got, []string{"127.0.0.1:18443"}) {
		t.Errorf("https listen %v", got)
	}
	if got := r.Apps.HTTP.Servers[serverHTTP].Listen; !slices.Equal(got, []string{"127.0.0.1:18080"}) {
		t.Errorf("http listen %v", got)
	}
	if r.Apps.HTTP.Servers[serverHTTPS].AutomaticHTTPS["disable_certificates"] != true {
		t.Error("automatic certificates are not off")
	}
	// The internal CA's host first, then the covered hosts, then the wildcard.
	want := []string{"web.localhost", "blog.example.com", "shop.example.com", "*.p1.apps.example.com"}
	if got := r.Apps.TLS.Certificates.Automate; !slices.Equal(got, want) {
		t.Errorf("automate %v, want %v", got, want)
	}
	if strings.Contains(string(cfg), "custom.example.org\"]") || strings.Contains(string(cfg), `"on_demand": true`) {
		t.Error("the uncovered host or on-demand issuance is in the standby config")
	}
	acme := 0
	for _, p := range r.Apps.TLS.Automation.Policies {
		if p.OnDemand {
			t.Errorf("on-demand policy %v", p.Subjects)
		}
		for _, iss := range p.Issuers {
			if iss["module"] != "acme" {
				continue
			}
			acme++
			ch, _ := iss["challenges"].(map[string]any)
			if ch["dns"] == nil || ch["http"] == nil || ch["tls-alpn"] == nil {
				t.Errorf("policy %v: challenges %v", p.Subjects, ch)
			}
			for _, off := range []string{"http", "tls-alpn"} {
				if c, _ := ch[off].(map[string]any); c["disabled"] != true {
					t.Errorf("policy %v: %s not disabled", p.Subjects, off)
				}
			}
		}
	}
	if acme != 2 {
		t.Errorf("%d acme policies, want 2 (wildcard and covered hosts)", acme)
	}
}

// Without a DNS provider the standby edge requests no public certificate.
func TestRenderStandbyWithoutProvider(t *testing.T) {
	cfg, err := RenderTLS(standbyRoutes(), TLS{}, standbyOpts())
	if err != nil {
		t.Fatal(err)
	}
	r := parseRendered(t, cfg)
	if got := r.Apps.TLS.Certificates.Automate; !slices.Equal(got, []string{"web.localhost"}) {
		t.Errorf("automate %v", got)
	}
	if strings.Contains(string(cfg), `"acme"`) {
		t.Error("an acme issuer in standby without a provider")
	}
}

// The public config is unchanged by the standby code: listeners on every
// address, HTTP-01 for the uncovered hosts, on-demand for custom domains.
func TestRenderPublicUnchanged(t *testing.T) {
	cfg, err := RenderTLS(standbyRoutes(), TLS{}, renderOpts)
	if err != nil {
		t.Fatal(err)
	}
	r := parseRendered(t, cfg)
	if got := r.Apps.HTTP.Servers[serverHTTPS].Listen; !slices.Equal(got, []string{":443"}) {
		t.Errorf("https listen %v", got)
	}
	if _, ok := r.Apps.HTTP.Servers[serverHTTPS].AutomaticHTTPS["disable_certificates"]; ok {
		t.Error("certificates off in the public config")
	}
	if !strings.Contains(string(cfg), `"on_demand": true`) {
		t.Error("no on-demand policy")
	}
}

// The manager renders standby for system.caddy.ingress "standby", reports
// the mode and the host's ports, and switches back with one load.
func TestManagerStandbySwitch(t *testing.T) {
	ctx := t.Context()
	d := dockerfake.New(srvID)
	admin := &fakeAdmin{}
	image := state.ImageRef("docker.io/library/caddy@" + policy.DefaultSystemImageDigests[names.SystemCaddy][0])
	proc := fakeProc(t) // nginx holds :80, 443 is free
	m := NewManager(ManagerOptions{ServerID: srvID, Docker: d, Admin: admin, Policy: policy.DefaultConfig(), Render: renderOpts,
		CacheDir: t.TempDir(), ProcRoot: proc, StandbyPorts: [2]int{18081, 18444}})
	sys := state.CaddySpec{SystemContainer: state.SystemContainer{Enabled: true, Image: image}, Ingress: state.IngressStandby}
	routes := ResolveRoutes(routeSpecs()[1:2], resolver(nil))

	st := m.sync(ctx, sys, routes)
	if st.State != state.IngressApplied || st.Mode != state.IngressStandby || st.Standby == nil {
		t.Fatalf("status %+v", st)
	}
	if !strings.Contains(string(admin.loads[0]), `"127.0.0.1:18444"`) || strings.Contains(string(admin.loads[0]), `":443"`) {
		t.Fatalf("standby config listens elsewhere: %s", admin.loads[0])
	}
	want := []state.PublicPortStatus{{Port: 80, Process: "nginx"}, {Port: 443, Free: true}}
	if !slices.Equal(st.Standby.Ports, want) || st.Standby.HTTPPort != 18081 || st.Standby.HTTPSPort != 18444 {
		t.Fatalf("standby %+v", st.Standby)
	}

	// Switch now: one load with :80/:443, no new container.
	sys.Ingress = state.IngressPublic
	d.Calls()
	st = m.sync(ctx, sys, routes)
	if st.State != state.IngressApplied || st.Mode != state.IngressPublic || st.Standby != nil {
		t.Fatalf("status %+v", st)
	}
	if len(admin.loads) != 2 || !strings.Contains(string(admin.loads[1]), `":443"`) {
		t.Fatalf("switch not loaded")
	}
	for _, c := range d.Calls() {
		if strings.HasPrefix(c, "create ") || strings.HasPrefix(c, "remove ") {
			t.Errorf("the switch touched the container: %s", c)
		}
	}

	// A refused switch back keeps the applied mode.
	sys.Ingress = state.IngressStandby
	admin.err = &AdminStatusError{Method: "POST", Path: "/load", Status: 400, Body: "boom"}
	st = m.sync(ctx, sys, routes)
	if st.State != state.IngressFailed || st.Mode != state.IngressPublic {
		t.Fatalf("status %+v", st)
	}
	admin.err = nil
	if st = m.sync(ctx, sys, routes); st.Mode != state.IngressStandby {
		t.Fatalf("status %+v", st)
	}
}

func TestPortInUse(t *testing.T) {
	proc := fakeProc(t)
	if !PortInUse(proc, 80) {
		t.Error(":80 is listened on")
	}
	if PortInUse(proc, 443) {
		t.Error(":443 is free")
	}
	// A listener in tcp6 counts too.
	if err := os.WriteFile(filepath.Join(proc, "net/tcp6"), []byte("  sl  local_address rem_address st tx rx tr retr uid timeout inode\n"+
		"   0: 00000000000000000000000000000000:01BB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000 0 0 7777 1 0\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if !PortInUse(proc, 443) {
		t.Error(":443 in tcp6 not seen")
	}
}

// After Switch now (D141) every routed host without a certificate gets a
// TLS connection at once, so an on-demand custom domain is certified
// before its first visitor; issued hosts and wildcards are left alone.
func TestSwitchObtainsCertificates(t *testing.T) {
	ctx := t.Context()
	var mu sync.Mutex
	var sni []string
	srv := httptest.NewUnstartedServer(http.NotFoundHandler())
	srv.TLS = &tls.Config{MinVersion: tls.VersionTLS12, GetConfigForClient: func(hi *tls.ClientHelloInfo) (*tls.Config, error) {
		mu.Lock()
		sni = append(sni, hi.ServerName)
		mu.Unlock()
		return nil, nil
	}}
	srv.StartTLS()
	t.Cleanup(srv.Close)
	port := srv.Listener.Addr().(*net.TCPAddr).Port //nolint:forcetypeassert // a TCP listener

	d := dockerfake.New(srvID)
	image := state.ImageRef("docker.io/library/caddy@" + policy.DefaultSystemImageDigests[names.SystemCaddy][0])
	render := renderOpts
	render.HTTPSPort = port
	m := NewManager(ManagerOptions{ServerID: srvID, Docker: d, Admin: &fakeAdmin{}, Policy: policy.DefaultConfig(), Render: render,
		CacheDir: t.TempDir(), ProcRoot: fakeProc(t), StandbyPorts: [2]int{18081, 18444}})
	sys := state.CaddySpec{SystemContainer: state.SystemContainer{Enabled: true, Image: image}, Ingress: state.IngressStandby}
	routes := ResolveRoutes(routeSpecs()[0:2], resolver(nil))
	if st := m.sync(ctx, sys, routes); st.Mode != state.IngressStandby {
		t.Fatalf("status %+v", st)
	}
	m.mu.Lock()
	m.certs = []state.CertificateStatus{{Host: "shop.example.com", State: state.CertIssued}}
	m.mu.Unlock()

	// A standby reload changes nothing.
	if st := m.sync(ctx, sys, routes); st.Mode != state.IngressStandby {
		t.Fatalf("status %+v", st)
	}
	sys.Ingress = state.IngressPublic
	if st := m.sync(ctx, sys, routes); st.Mode != state.IngressPublic {
		t.Fatalf("status %+v", st)
	}
	want := []string{"custom.example.org", "www.shop.example.com"}
	deadline := time.Now().Add(10 * time.Second)
	for {
		mu.Lock()
		got := slices.Sorted(slices.Values(sni))
		mu.Unlock()
		if slices.Equal(got, want) {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("connections for %v, want %v", got, want)
		}
		time.Sleep(20 * time.Millisecond)
	}

	// Later public reloads don't knock again.
	if st := m.sync(ctx, sys, routes); st.Mode != state.IngressPublic {
		t.Fatalf("status %+v", st)
	}
	time.Sleep(100 * time.Millisecond)
	mu.Lock()
	defer mu.Unlock()
	if len(sni) != 2 {
		t.Fatalf("connections after a later reload: %v", sni)
	}
}
