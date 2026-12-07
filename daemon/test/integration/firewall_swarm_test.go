//go:build integration

package integration

import (
	"context"
	"net/http"
	"net/netip"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/network"
	"github.com/moby/moby/api/types/swarm"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// TestFirewallForeignPublishedPorts (H1 of docs/notes/2026-12-imports/phase3
// p3h-design.md, proof V1): on a host that also runs another platform, a
// workload must not reach that platform's containers through the host, not
// by a port a foreign bridge container publishes (Docker DNATs the hairpin
// before launchroom's forward hook, the packet leaves on br-*) and not by a
// port a Swarm service publishes in ingress mode (it leaves on
// docker_gwbridge). docker_gwbridge is created with a subnet outside every
// private range first, as on a swarm whose address pool isn't private, so
// only the by-name drop catches it. The host itself (launchroomd, host
// network) still reaches both, which the same-host import relay relies on
// (proof V2).
func TestFirewallForeignPublishedPorts(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	sweep(t, api)
	t.Cleanup(func() { sweep(t, api) })
	f := &fwEnv{t: t, api: api, server: state.ServerID(randomID("srv"))}
	f.engine, err = docker.NewEngine(docker.EngineOptions{Host: engineHost, ServerID: string(f.server), UserAgent: "launchroom-itest"})
	if err != nil {
		t.Fatal(err)
	}
	ctx := t.Context()
	pullImage(t, api, busyboxImage)

	backend := firewall.NewBackend()
	_ = backend.Remove()
	t.Cleanup(func() { _ = backend.Remove() })

	envA := fwNet{name: "lr-e_itest_fwswarm", subnet: netip.MustParsePrefix("10.231.249.0/24"), managed: true}
	foreign := fwNet{name: "lr-itest-shop_default", subnet: netip.MustParsePrefix("172.29.249.0/24")}
	for _, n := range []fwNet{envA, foreign} {
		f.network(n)
	}

	// A foreign compose-style database publishing its port on the host.
	const bridgePort, swarmPort = 15432, 18080
	cr, err := api.ContainerCreate(ctx, client.ContainerCreateOptions{
		Config: &container.Config{Image: busyboxImage, Cmd: []string{"httpd", "-f", "-h", "/etc", "-p", "5432"},
			Labels: map[string]string{"launchroom.dev": "true"}, ExposedPorts: network.PortSet{network.MustParsePort("5432/tcp"): {}}},
		HostConfig: &container.HostConfig{NetworkMode: container.NetworkMode(foreign.name), PortBindings: network.PortMap{
			network.MustParsePort("5432/tcp"): {{HostPort: "15432"}},
		}},
	})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.ContainerRemove(context.WithoutCancel(ctx), cr.ID, client.ContainerRemoveOptions{Force: true})
	})
	if _, err := api.ContainerStart(ctx, cr.ID, client.ContainerStartOptions{}); err != nil {
		t.Fatal(err)
	}

	// Swarm with a docker_gwbridge outside the private ranges (TEST-NET-2),
	// created before swarm init as Docker documents for custom gwbridges.
	gw := netip.MustParsePrefix("198.51.100.0/24")
	if _, err := api.NetworkCreate(ctx, firewall.DockerGWBridge, client.NetworkCreateOptions{
		Driver: "bridge",
		IPAM:   &network.IPAM{Driver: "default", Config: []network.IPAMConfig{{Subnet: gw}}},
		Options: map[string]string{
			"com.docker.network.bridge.name":                 firewall.DockerGWBridge,
			"com.docker.network.bridge.enable_icc":           "false",
			"com.docker.network.bridge.enable_ip_masquerade": "true",
		},
		Labels: map[string]string{"launchroom.dev": "true"},
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := api.SwarmInit(ctx, client.SwarmInitOptions{ListenAddr: "127.0.0.1:2377", AdvertiseAddr: "127.0.0.1"}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
		defer cancel()
		_, _ = api.SwarmLeave(cctx, client.SwarmLeaveOptions{Force: true})
		// The ingress sandbox leaves the gwbridge shortly after.
		for range 20 {
			if _, err := api.NetworkRemove(cctx, firewall.DockerGWBridge, client.NetworkRemoveOptions{}); err == nil {
				return
			}
			time.Sleep(500 * time.Millisecond)
		}
	})
	svc, err := api.ServiceCreate(ctx, client.ServiceCreateOptions{Spec: swarm.ServiceSpec{
		Annotations: swarm.Annotations{Name: "lr-itest-dbsvc", Labels: map[string]string{"launchroom.dev": "true"}},
		TaskTemplate: swarm.TaskSpec{ContainerSpec: &swarm.ContainerSpec{
			Image: busyboxImage, Command: []string{"httpd", "-f", "-h", "/etc", "-p", "8080"},
		}},
		EndpointSpec: &swarm.EndpointSpec{Ports: []swarm.PortConfig{{
			Protocol: network.TCP, TargetPort: 8080, PublishedPort: swarmPort, PublishMode: swarm.PortConfigPublishModeIngress,
		}}},
	}})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _, _ = api.ServiceRemove(context.WithoutCancel(ctx), svc.ID, client.ServiceRemoveOptions{}) })

	url := func(a netip.Addr, port uint16) string {
		return "http://" + netip.AddrPortFrom(a, port).String() + "/hostname"
	}
	gateway := envA.gateway()
	// Sanity: without launchroom's table, the hairpins work, so the test can
	// see the drop.
	eventuallyTrue(t, "foreign bridge port", func() bool { return f.reach(ctx, envA, url(gateway, bridgePort)) })
	eventuallyTrue(t, "swarm ingress port", func() bool { return f.reach(ctx, envA, url(gateway, swarmPort)) })

	m := firewall.New(firewall.Options{Backend: backend, Networks: f.engine.ListNetworks})
	if err := m.Sync(ctx); err != nil {
		t.Fatal(err)
	}
	if f.reach(ctx, envA, url(gateway, bridgePort)) {
		t.Error("workload reaches a foreign container's published port through the host")
	}
	if f.reach(ctx, envA, url(gateway, swarmPort)) {
		t.Error("workload reaches a swarm service's ingress port through docker_gwbridge")
	}

	// The host (launchroomd's namespace) still reaches both (V2).
	hostReach := func(u string) bool {
		rctx, cancel := context.WithTimeout(ctx, 5*time.Second)
		defer cancel()
		req, _ := http.NewRequestWithContext(rctx, http.MethodGet, u, nil)
		res, err := http.DefaultClient.Do(req)
		if err != nil {
			return false
		}
		_ = res.Body.Close()
		return res.StatusCode == http.StatusOK
	}
	lo := netip.MustParseAddr("127.0.0.1")
	if !hostReach(url(lo, bridgePort)) {
		t.Error("host does not reach the foreign published port on loopback")
	}
	eventuallyTrue(t, "host → swarm ingress port", func() bool { return hostReach(url(lo, swarmPort)) })
	// A task's docker_gwbridge address is in GET /networks/docker_gwbridge,
	// keyed by its container id (not in the container's own networks).
	gwn, err := api.NetworkInspect(ctx, firewall.DockerGWBridge, client.NetworkInspectOptions{})
	if err != nil {
		t.Fatal(err)
	}
	var taskAddr netip.Addr
	for id, ep := range gwn.Network.Containers {
		if id == "ingress-sbox" {
			continue
		}
		taskAddr = ep.IPv4Address.Addr()
	}
	if !taskAddr.IsValid() || !gw.Contains(taskAddr) {
		t.Fatalf("no task endpoint on docker_gwbridge: %+v", gwn.Network.Containers)
	}
	if !hostReach(url(taskAddr, 8080)) {
		t.Errorf("host does not reach the swarm task at its docker_gwbridge address %s", taskAddr)
	}
}
