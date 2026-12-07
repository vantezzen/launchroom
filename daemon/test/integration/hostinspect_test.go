//go:build integration

package integration

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"encoding/json"
	"errors"
	"log/slog"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/api/types/network"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/guard"
	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/hostinspect"
	"github.com/vantezzen/launchroom/daemon/internal/identity"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// hostInspectSecret is a variable value that may only leave the server
// sealed (docs/09 R53).
const hostInspectSecret = "itest-hostinspect-pw-7f3a"

// TestHostInspection (D143, docs/03 §13.6): a compose-style project
// launchroom didn't create (web with a Traefik router and a basic-auth
// label, a database with a named volume, a tool with the Docker socket, a
// bind mount) is read through a dockerd-guard with the host switch on.
// The result validates, launchroom's own containers and the install's
// compose project are left out, values and the basic-auth label open
// only with the task's key, and neither the completion's clear JSON nor
// the logs carry a value. With the switch off (or expired) the same task
// fails before reading anything.
func TestHostInspection(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	sweep(t, api)
	t.Cleanup(func() { sweep(t, api) })
	ctx, cancel := context.WithTimeout(t.Context(), 5*time.Minute)
	defer cancel()
	pullImage(t, api, busyboxImage)
	server := state.ServerID(randomID("srv"))

	// The foreign project "shop", as docker compose would create it.
	const project = "lritest-shop"
	netName := project + "_default"
	if _, err := api.NetworkCreate(ctx, netName, client.NetworkCreateOptions{Driver: "bridge", Labels: map[string]string{
		"com.docker.compose.project": project, "com.docker.compose.network": "default",
	}}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _, _ = api.NetworkRemove(context.WithoutCancel(ctx), netName, client.NetworkRemoveOptions{}) })
	volName := project + "_db-data"
	if _, err := api.VolumeCreate(ctx, client.VolumeCreateOptions{Name: volName, Labels: map[string]string{
		"com.docker.compose.project": project, "com.docker.compose.volume": "db-data",
	}}); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_, _ = api.VolumeRemove(context.WithoutCancel(ctx), volName, client.VolumeRemoveOptions{Force: true})
	})
	bindDir, err := os.MkdirTemp("", "lr-itest-shop-uploads")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(bindDir) })

	run := func(name string, labels map[string]string, env []string, hc *container.HostConfig, cmd []string) string {
		t.Helper()
		if hc == nil {
			hc = &container.HostConfig{}
		}
		if hc.NetworkMode == "" {
			hc.NetworkMode = container.NetworkMode(netName)
		}
		// Compose gives each container its service name as a network alias.
		var nc *network.NetworkingConfig
		if s := labels["com.docker.compose.service"]; s != "" {
			nc = &network.NetworkingConfig{EndpointsConfig: map[string]*network.EndpointSettings{netName: {Aliases: []string{s}}}}
		}
		cr, err := api.ContainerCreate(ctx, client.ContainerCreateOptions{Name: name,
			Config:           &container.Config{Image: busyboxImage, Cmd: cmd, Env: env, Labels: labels},
			HostConfig:       hc,
			NetworkingConfig: nc,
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
		return cr.ID
	}
	compose := func(service string, extra map[string]string) map[string]string {
		l := map[string]string{"com.docker.compose.project": project, "com.docker.compose.service": service, "com.docker.compose.oneoff": "False"}
		for k, v := range extra {
			l[k] = v
		}
		return l
	}
	sleep := []string{"sleep", "3600"}
	dbID := run(project+"-db-1", compose("db", nil), []string{"POSTGRES_USER=shop", "POSTGRES_PASSWORD=" + hostInspectSecret}, &container.HostConfig{
		Mounts: []mount.Mount{{Type: mount.TypeVolume, Source: volName, Target: "/var/lib/postgresql/data"}},
	}, sleep)
	webID := run(project+"-web-1", compose("web", map[string]string{
		"com.docker.compose.depends_on":                 "db:service_started:false",
		"traefik.http.routers.shop.rule":                "Host(`shop.example.com`)",
		"traefik.http.middlewares.auth.basicauth.users": "admin:$apr1$" + hostInspectSecret,
	}), []string{"DATABASE_URL=postgres://shop:" + hostInspectSecret + "@db:5432/shop"}, &container.HostConfig{
		Mounts:       []mount.Mount{{Type: mount.TypeBind, Source: bindDir, Target: "/app/uploads"}},
		PortBindings: network.PortMap{network.MustParsePort("8080/tcp"): {{HostIP: netip.MustParseAddr("127.0.0.1"), HostPort: "18081"}}},
	}, sleep)
	toolID := run(project+"-watchtower-1", compose("watchtower", nil), nil, &container.HostConfig{
		Mounts: []mount.Mount{{Type: mount.TypeBind, Source: "/var/run/docker.sock", Target: "/var/run/docker.sock"}},
	}, sleep)
	// Neither launchroom's own containers nor the install's compose project
	// may appear.
	ownID := run("lritest-own", map[string]string{names.LabelManaged: "true"}, []string{"SECRET=" + hostInspectSecret}, &container.HostConfig{NetworkMode: "bridge"}, sleep)
	installID := run("lritest-install", map[string]string{"com.docker.compose.project": "launchroom"}, nil, &container.HostConfig{NetworkMode: "bridge"}, sleep)

	priv, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	spec := &state.HostInspectionSpec{SealTo: state.X25519Key(identity.FormatSealingKey(priv.PublicKey()))}

	// Switch off: the task fails before reading.
	offEngine := hostInspectGuard(t, server, guardapi.HostInspectionStatus{})
	if _, err := hostinspect.Inspect(ctx, hostinspect.Options{Docker: offEngine}, spec); !errors.Is(err, docker.ErrHostInspectionOff) {
		t.Fatalf("switch off: %v", err)
	}
	if _, err := offEngine.ForeignContainers(ctx); err == nil {
		t.Fatal("switch off: the foreign container list answered")
	}
	expired := hostInspectGuard(t, server, guardapi.HostInspectionStatus{Read: true, Until: time.Now().Add(-time.Minute)})
	if _, err := hostinspect.Inspect(ctx, hostinspect.Options{Docker: expired}, spec); !errors.Is(err, docker.ErrHostInspectionOff) {
		t.Fatalf("switch expired: %v", err)
	}

	// Switch on.
	engine := hostInspectGuard(t, server, guardapi.HostInspectionStatus{Read: true, Until: time.Now().Add(24 * time.Hour)})
	var logs bytes.Buffer
	res, err := hostinspect.Inspect(ctx, hostinspect.Options{Docker: engine, Log: slog.New(slog.NewJSONHandler(&logs, nil))}, spec)
	if err != nil {
		t.Fatal(err)
	}
	done := state.TaskCompletion{TypeMeta: state.NewTypeMeta(state.KindTaskCompletion), Attempt: 1, Outcome: state.OutcomeSucceeded, TaskResults: state.TaskResults{HostInspection: res}}
	if err := done.Validate(); err != nil {
		t.Fatalf("completion invalid: %v", err)
	}
	body, err := json.Marshal(done)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(body), hostInspectSecret) || strings.Contains(logs.String(), hostInspectSecret) {
		t.Fatal("a sealed value travels in clear")
	}
	if strings.Contains(logs.String(), project) {
		t.Errorf("the log names objects: %s", logs.String())
	}
	t.Logf("log: %s", strings.TrimSpace(logs.String()))

	byID := map[string]state.ForeignContainer{}
	for _, c := range res.Containers {
		byID[c.ID] = c
	}
	for _, id := range []string{ownID, installID} {
		if _, ok := byID[id]; ok {
			t.Errorf("container %s is launchroom's or the install's and was read", id[:12])
		}
	}
	db, web, tool := byID[dbID], byID[webID], byID[toolID]
	if db.Compose == nil || db.Compose.Project != project || db.Compose.Service != "db" {
		t.Errorf("db compose = %+v", db.Compose)
	}
	if !slices.Equal(db.EnvKeys, []string{"POSTGRES_PASSWORD", "POSTGRES_USER"}) {
		t.Errorf("db env keys = %v (PATH equals the image's and stays out)", db.EnvKeys)
	}
	if len(db.Mounts) != 1 || db.Mounts[0].Volume != volName {
		t.Errorf("db mounts = %+v", db.Mounts)
	}
	if web.Compose == nil || !slices.Equal(web.Compose.DependsOn, []string{"db"}) {
		t.Errorf("web compose = %+v", web.Compose)
	}
	if web.Labels["traefik.http.routers.shop.rule"] != "Host(`shop.example.com`)" || !slices.Contains(web.SealedLabels, "traefik.http.middlewares.auth.basicauth.users") {
		t.Errorf("web labels = %v, sealed %v", web.Labels, web.SealedLabels)
	}
	if len(web.Mounts) != 1 || web.Mounts[0].Type != "bind" || web.Mounts[0].Source != bindDir {
		t.Errorf("web mounts = %+v", web.Mounts)
	}
	if len(web.Ports) != 1 || web.Ports[0].HostPort != 18081 || web.Ports[0].ContainerPort != 8080 {
		t.Errorf("web ports = %+v", web.Ports)
	}
	if len(web.Networks) != 1 || web.Networks[0].Network != netName || web.Networks[0].IPv4 == "" || !slices.Contains(web.Networks[0].Aliases, "web") {
		t.Errorf("web networks = %+v", web.Networks)
	}
	if !slices.Contains(tool.Flags, state.FlagSocketMount) {
		t.Errorf("watchtower flags = %v", tool.Flags)
	}
	var vol *state.ForeignVolume
	for i := range res.Volumes {
		if res.Volumes[i].Name == volName {
			vol = &res.Volumes[i]
		}
	}
	if vol == nil || vol.Project != project || !slices.Equal(vol.UsedBy, []string{project + "-db-1"}) {
		t.Errorf("volume = %+v", vol)
	}
	var net *state.ForeignNetwork
	for i := range res.Networks {
		if res.Networks[i].Name == netName {
			net = &res.Networks[i]
		}
	}
	if net == nil || net.Driver != "bridge" || len(net.Subnets) == 0 || net.Project != project {
		t.Errorf("network = %+v", net)
	}

	// Values open with the task's key only.
	plain, err := sealed.Open(res.Sealed, priv)
	if err != nil {
		t.Fatal(err)
	}
	var vals state.HostInspectionValues
	if err := json.Unmarshal(plain, &vals); err != nil {
		t.Fatal(err)
	}
	if vals[dbID].Env["POSTGRES_PASSWORD"] != hostInspectSecret || !strings.Contains(vals[webID].Env["DATABASE_URL"], hostInspectSecret) {
		t.Errorf("sealed env = %v / %v", vals[dbID].Env, vals[webID].Env)
	}
	if !strings.Contains(vals[webID].Labels["traefik.http.middlewares.auth.basicauth.users"], hostInspectSecret) {
		t.Errorf("sealed labels = %v", vals[webID].Labels)
	}
	other, _ := ecdh.X25519().GenerateKey(rand.Reader)
	if _, err := sealed.Open(res.Sealed, other); err == nil {
		t.Error("the sealed values open with another key")
	}
}

// hostInspectGuard starts a dockerd-guard with the given host switch (as
// its .env would set it) and returns an Engine through it.
func hostInspectGuard(t *testing.T, server state.ServerID, sw guardapi.HostInspectionStatus) *docker.Engine {
	t.Helper()
	pol := policy.DefaultConfig()
	pol.AllowedRegistries = slices.Clone(guardRegistries)
	g, err := guard.New(guard.Options{
		Upstream: "/var/run/docker.sock", Policy: pol, HostInspection: sw,
		Log: slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelWarn})).With("component", "dockerd-guard-hostinspect"),
	})
	if err != nil {
		t.Fatal(err)
	}
	dir, err := os.MkdirTemp("", "lr-itest-higuard")
	if err != nil {
		t.Fatal(err)
	}
	sock := filepath.Join(dir, "docker.sock")
	l, err := guard.Listen(sock)
	if err != nil {
		t.Fatal(err)
	}
	gctx, stop := context.WithCancel(context.Background())
	go func() { _ = g.Serve(gctx, l) }()
	e, err := docker.NewEngine(docker.EngineOptions{Host: "unix://" + sock, ServerID: string(server), UserAgent: "launchroom-itest"})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		_ = e.Close()
		stop()
		_ = os.RemoveAll(dir)
	})
	return e
}
