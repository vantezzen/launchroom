//go:build integration

package integration

import (
	"context"
	"crypto/tls"
	"fmt"
	"io"
	"log/slog"
	"maps"
	"net"
	"net/http"
	"net/netip"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/mesh"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Ports of the public entry's Caddy in this test: Headscale holds port 80 of
// the test daemon's network (Tailscale's control client speaks plain http on
// 80 only), so the edge listens elsewhere.
const (
	entryHTTPPort  = 18080
	entryHTTPSPort = 18443
	homeMeshPort   = 31007
)

// TestPublicEntryRoutesToHomeServer is D151's network path: a public server
// with only the edge role (no workloads, no runtime) in front of a home
// server behind NAT, over the mesh.
//
//   - The test daemon's namespace is the public entry: mesh client tagged
//     tag:lr-edge only, Caddy rendered by launchroomd's ingress manager from a
//     NodeState with no workloads and one route whose upstream is the home
//     server's mesh address.
//   - A peer in its own network namespace is the home server: tagged
//     tag:lr-runtime, it drops every new inbound connection on its underlay
//     (like dev's server-3 behind nat-router), and serves the app on its mesh
//     address.
//   - Requests to the entry reach the app; the home server's underlay
//     address can't be reached directly; the ACL lets the edge-only node
//     reach the runtime's mesh-published range.
//   - With the entry's mesh down (the public server briefly gone), the app
//     keeps running at home and answers locally, the entry answers with an
//     error instead of the app, and traffic flows again once it is back.
func TestPublicEntryRoutesToHomeServer(t *testing.T) {
	if _, err := os.Stat("/dev/net/tun"); err != nil {
		t.Skipf("no /dev/net/tun in the test daemon: %v", err)
	}
	e := setupEdge(t, caddy.Options{}, nil, nil, func(mo *caddy.ManagerOptions, _ *policy.Config) {
		mo.Render.HTTPPort, mo.Render.HTTPSPort, mo.Render.RedirectHTTPSPort = entryHTTPPort, entryHTTPSPort, entryHTTPSPort
	})
	ctx, cancel := context.WithTimeout(context.Background(), 12*time.Minute)
	defer cancel()
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	for _, img := range []string{headscaleImage, string(tailscaleImage), string(whoamiImage), string(caddyImage)} {
		pullImage(t, api, img)
	}
	log := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo}))
	m := &meshEnv{serverID: e.serverID, api: api, engine: e.engine}
	startHeadscale(ctx, t, m)

	// The public entry: an edge-only mesh node.
	entryKey := m.preAuthKey(ctx, t, "tag:lr-edge")
	mgr := mesh.New(mesh.Options{
		ServerID: e.serverID, Docker: e.engine, Exec: e.engine, Policy: policy.DefaultConfig(), InsecureLoginHosts: []string{"127.0.0.1"},
		OpenAuthKey: func(state.Sealed) (secret.Secret, error) { return secret.Secret(entryKey), nil },
		Log:         log,
	})
	meshSpec := state.TailscaleSpec{Enabled: true, Image: tailscaleImage, LoginServer: "http://127.0.0.1", AuthKey: &state.Sealed{Sealed: "aXRlc3Q="}}
	t.Cleanup(func() { mgr.Sync(context.WithoutCancel(ctx), state.TailscaleSpec{}) })
	eventuallyWithin(t, 2*time.Minute, "entry mesh client connected", func() bool {
		return mgr.Sync(ctx, meshSpec).State == state.MeshConnected
	})

	// The home server: its own namespace, no inbound from the underlay.
	f := &fwEnv{t: t, api: api, engine: e.engine, server: e.serverID}
	f.network(fwNet{name: "lr-itest-mesh", subnet: netip.MustParsePrefix(meshSubnet)})
	home := m.startPeer(ctx, t, "home", m.preAuthKey(ctx, t, "tag:lr-runtime"))
	for _, rule := range [][]string{
		{"iptables", "-A", "INPUT", "-i", "eth0", "-m", "conntrack", "--ctstate", "ESTABLISHED,RELATED", "-j", "ACCEPT"},
		{"iptables", "-A", "INPUT", "-i", "eth0", "-j", "DROP"},
	} {
		if out, code := m.exec(ctx, t, home.id, rule...); code != 0 {
			t.Fatalf("home NAT rule %v: %s", rule, out)
		}
	}
	appID, err := fixtureEngine(t, e.serverID).CreateContainer(ctx, &docker.ContainerCreate{
		Name: "lr-itest-home-app",
		Config: &container.Config{Image: string(whoamiImage), Cmd: []string{"-port", fmt.Sprint(homeMeshPort), "-name", "home-app"},
			Labels: maps.Clone(docker.ManagedLabels(string(e.serverID)))},
		HostConfig: &container.HostConfig{NetworkMode: container.NetworkMode("container:" + home.id)},
	})
	if err != nil {
		t.Fatal(err)
	}
	if err := e.engine.StartContainer(ctx, appID); err != nil {
		t.Fatal(err)
	}
	underlay := homeUnderlay(ctx, t, api, home.id)

	// The entry's NodeState: Caddy and one route to the home server's mesh
	// address, nothing else (no networks, volumes or workloads).
	ns, _ := e.nodeState(t, 1, false, true)
	upstream := state.AddrPort(netip.AddrPortFrom(home.ip, homeMeshPort).String())
	ns.Routes = []state.RouteSpec{{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1", Hosts: []state.Hostname{testHost}, TLS: state.TLSInternal,
		Upstreams: []state.RouteUpstream{{Address: upstream, Server: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9P2"}}}}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	if len(ns.Workloads) != 0 {
		t.Fatal("the entry must run no workloads")
	}
	if err := e.rec.Reconcile(ctx, ns); err != nil {
		t.Fatalf("reconcile: %v", err)
	}

	hc := entryClient()
	get := func() (int, string) {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, "https://"+testHost+"/", nil)
		res, err := hc.Do(req) //nolint:gosec // G704: the test's own edge
		if err != nil {
			return 0, err.Error()
		}
		defer func() { _ = res.Body.Close() }()
		b, _ := io.ReadAll(io.LimitReader(res.Body, 64<<10))
		return res.StatusCode, string(b)
	}
	eventuallyWithin(t, 3*time.Minute, "entry serves the home app over the mesh", func() bool {
		code, body := get()
		return code == http.StatusOK && strings.Contains(body, "home-app")
	})

	// Behind NAT: nothing reaches the home server on its own address.
	d := net.Dialer{Timeout: 3 * time.Second}
	if c, err := d.DialContext(ctx, "tcp", netip.AddrPortFrom(underlay, homeMeshPort).String()); err == nil {
		_ = c.Close()
		t.Fatal("the home server's app was reachable on its underlay address")
	}

	// The public server goes away for a while: the home app keeps running
	// and answers at home, the entry can't reach it.
	mgr.Sync(ctx, state.TailscaleSpec{})
	eventuallyWithin(t, time.Minute, "entry stops reaching home", func() bool {
		code, body := get()
		return code != http.StatusOK && !strings.Contains(body, "home-app")
	})
	if out, code := m.exec(ctx, t, home.id, "wget", "-qO-", "-T", "4", fmt.Sprintf("http://127.0.0.1:%d/", homeMeshPort)); code != 0 || !strings.Contains(out, "home-app") {
		t.Fatalf("home app stopped answering while the entry was down: %d %q", code, out)
	}
	insp, err := api.ContainerInspect(ctx, appID, client.ContainerInspectOptions{})
	if err != nil || !insp.Container.State.Running {
		t.Fatalf("home app not running while the entry was down: %v", err)
	}

	// Back: traffic flows again without anything else changing.
	eventuallyWithin(t, 2*time.Minute, "entry mesh client back", func() bool {
		return mgr.Sync(ctx, meshSpec).State == state.MeshConnected
	})
	eventuallyWithin(t, 2*time.Minute, "entry serves the home app again", func() bool {
		code, body := get()
		return code == http.StatusOK && strings.Contains(body, "home-app")
	})
}

// homeUnderlay is the home peer's address on lr-itest-mesh.
func homeUnderlay(ctx context.Context, t *testing.T, api *client.Client, id string) netip.Addr {
	t.Helper()
	insp, err := api.ContainerInspect(ctx, id, client.ContainerInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	for _, n := range insp.Container.NetworkSettings.Networks {
		if n.IPAddress.IsValid() {
			return n.IPAddress
		}
	}
	t.Fatal("home peer has no underlay address")
	return netip.Addr{}
}

func entryClient() *http.Client {
	return &http.Client{Timeout: 10 * time.Second, Transport: &http.Transport{
		Proxy: nil, DisableKeepAlives: true,
		TLSClientConfig: &tls.Config{InsecureSkipVerify: true, MinVersion: tls.VersionTLS12}, //nolint:gosec // internal CA in tests
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			var d net.Dialer
			return d.DialContext(ctx, network, fmt.Sprintf("127.0.0.1:%d", entryHTTPSPort))
		},
	}}
}
