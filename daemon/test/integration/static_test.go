//go:build integration

package integration

import (
	"context"
	"crypto/tls"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/build"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/staticsite"
)

// staticDir is the static volume as the test sees it: the test runs beside
// the dind dockerd, like launchroomd on a dev fake server.
const staticDir = "/var/lib/docker/volumes/" + names.StaticVolume + "/_data"

// TestStaticSiteServedByEdge (D149): a Vite site is built, its files are
// copied out of the image and the edge serves them with no container:
// hashed assets cached for a year (pre-compressed), HTML revalidated, the
// SPA fallback, a 404 for a missing chunk. A second build switches the
// route; switching back (a rollback) serves the old files at once; a site
// that leaves NodeState is deleted. A server app keeps its container.
func TestStaticSiteServedByEdge(t *testing.T) {
	be := setupBuild(t)
	ctx, cancel := context.WithTimeout(t.Context(), 30*time.Minute)
	defer cancel()

	// A server app needs its process: no static output.
	plan, err := be.builder.Run(ctx, build.Job{Task: "tsk_01J9Z8X7W6V5T4S3R2Q1P0N9S0", Inputs: be.inputs("node-hello", state.BuilderAuto), Sink: &captureSink{}})
	if err != nil {
		t.Fatalf("plan node-hello: %v", err)
	}
	if plan.Summary.Static != nil || plan.Summary.StaticKept != "" {
		t.Fatalf("node-hello: static %+v kept %q", plan.Summary.Static, plan.Summary.StaticKept)
	}

	builds := map[string]*build.Outcome{}
	for i, fixture := range []string{"vite-spa", "vite-spa-v2"} {
		task := state.TaskID("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9S" + string(rune('1'+i)))
		be.lease(task)
		sink := &captureSink{}
		out, err := be.builder.Run(ctx, build.Job{Task: task, Inputs: be.inputs(fixture, state.BuilderAuto), Image: appImage, Sink: sink})
		if err != nil {
			t.Fatalf("build %s: %v\n%s", fixture, err, tail(sink.all(), 80))
		}
		s := out.Summary
		if s.Static == nil || s.Static.Root != "/app/dist" || !s.Static.SPA || s.StaticKept != "" {
			t.Fatalf("%s: static %+v kept %q", fixture, s.Static, s.StaticKept)
		}
		if !strings.Contains(sink.all(), "Served by the edge without a container") {
			t.Errorf("%s: no plan line:\n%s", fixture, tail(sink.all(), 40))
		}
		builds[fixture] = out
	}
	be.issuer.mu.Lock()
	be.issuer.nodeApps[state.AppRepository(itService)] = true
	be.issuer.mu.Unlock()

	log := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: slog.LevelInfo}))
	sites, err := staticsite.New(ctx, staticsite.Options{ServerID: string(be.serverID), Docker: be.engine, Dir: staticDir, Grace: time.Second, Log: log})
	if err != nil {
		t.Fatal(err)
	}
	go sites.Run(ctx)

	ask := &caddy.Ask{}
	go func() { _ = ask.Serve(ctx, askAddr) }()
	ingress := caddy.NewManager(caddy.ManagerOptions{
		ServerID: string(be.serverID), Docker: be.engine, Admin: caddy.NewAdminClient(caddy.DefaultAdminListen), Policy: policy.DefaultConfig(),
		Ask: ask, CacheDir: t.TempDir(), Log: log, ReadyTimeout: time.Minute, Static: sites,
		Render: caddy.Options{AdminListen: caddy.DefaultAdminListen, AskURL: "http://" + askAddr + caddy.AskPath, HTTPPort: 80, HTTPSPort: 443, RedirectHTTPSPort: 443},
	})
	mon := health.NewMonitor(ctx, health.MonitorOptions{})
	defer mon.Close()
	rec := reconcile.New(reconcile.Options{ServerID: be.serverID, Docker: be.engine, Policy: policy.DefaultConfig(), Health: mon, Ingress: ingress, StopGrace: 2 * time.Second, Log: log})
	rec.SetStaticSites(sites.SetSites)

	spec := func(out *build.Outcome) state.StaticSiteSpec {
		return state.StaticSiteSpec{ID: state.StaticSiteIDFor(out.Image, "/app/dist"), Image: out.Image, Root: "/app/dist", Service: itService}
	}
	v1, v2 := spec(builds["vite-spa"]), spec(builds["vite-spa-v2"])
	version := int64(0)
	nodeState := func(serve state.StaticSiteSpec, keep ...state.StaticSiteSpec) *state.NodeState {
		version++
		ns := &state.NodeState{
			TypeMeta: state.NewTypeMeta(state.KindNodeState), ServerID: be.serverID, Version: version, IssuedAt: time.Now().UTC(),
			System:   state.SystemSpec{Caddy: state.CaddySpec{SystemContainer: state.SystemContainer{Enabled: true, Image: caddyImage}}},
			Networks: []state.NetworkSpec{}, Volumes: []state.VolumeSpec{}, Workloads: []state.WorkloadSpec{}, Ambassadors: []state.AmbassadorSpec{},
			Firewall:    state.FirewallSpec{MeshAllow: []state.MeshAllowRule{}},
			StaticSites: append([]state.StaticSiteSpec{serve}, keep...),
			Routes: []state.RouteSpec{{
				ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9S9", Hosts: []state.Hostname{testHost}, TLS: state.TLSInternal, Upstreams: []state.RouteUpstream{},
				Static: &state.RouteStatic{Site: serve.ID, SPA: true, Fallback: fallback(keep)}, Headers: map[state.HeaderName]string{"X-Robots-Tag": "noindex"},
			}},
		}
		if err := ns.Validate(); err != nil {
			t.Fatal(err)
		}
		return ns
	}
	ready := func(id state.StaticSiteID) bool {
		for _, s := range sites.Status() {
			if s.ID == id {
				if s.State == state.StaticSiteFailed {
					t.Fatalf("site %s failed: %+v", id, s)
				}
				return s.State == state.StaticSiteReady
			}
		}
		return false
	}
	e := &env{serverID: be.serverID, rec: rec, api: be.api, engine: be.engine, ingress: ingress}
	ns := nodeState(v1)
	converge(t, e, ns, func() bool {
		_, _, ing := rec.Snapshot()
		return ready(v1.ID) && ing != nil && ing.State == state.IngressApplied && ingress.StaticReady()
	})
	if !hasFeature(ingress.Features(), state.FeatureEdgeStatic) {
		t.Fatalf("features %v", ingress.Features())
	}

	tlsClient := &http.Client{Timeout: 10 * time.Second, Transport: &http.Transport{
		Proxy: nil, DisableKeepAlives: true, DisableCompression: true,
		TLSClientConfig: &tls.Config{ServerName: testHost, InsecureSkipVerify: true, MinVersion: tls.VersionTLS12}, //nolint:gosec // internal CA in tests
		DialContext: func(ctx context.Context, network, _ string) (net.Conn, error) {
			var d net.Dialer
			return d.DialContext(ctx, network, "127.0.0.1:443")
		},
	}}
	fetch := func(path string, hdr ...string) (int, http.Header, string) {
		t.Helper()
		var code int
		var h http.Header
		var body string
		deadline := time.Now().Add(60 * time.Second)
		for {
			req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://"+testHost+path, nil) //nolint:gosec // G704: the test's own edge
			if err != nil {
				t.Fatal(err)
			}
			for i := 0; i+1 < len(hdr); i += 2 {
				req.Header.Set(hdr[i], hdr[i+1])
			}
			resp, err := tlsClient.Do(req) //nolint:gosec // G704: the test's own edge
			if err == nil {
				b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
				_ = resp.Body.Close()
				code, h, body = resp.StatusCode, resp.Header, string(b)
				if code != http.StatusServiceUnavailable {
					return code, h, body
				}
			}
			if time.Now().After(deadline) {
				t.Fatalf("GET %s: %d %v", path, code, err)
			}
			time.Sleep(time.Second)
		}
	}

	code, h, index := fetch("/")
	if code != 200 || !strings.Contains(index, "<div id=\"app\">") || h.Get("Cache-Control") != "no-cache" || h.Get("X-Robots-Tag") != "noindex" || h.Get("Etag") == "" {
		t.Fatalf("index: %d %v %q", code, h, index)
	}
	asset := regexp.MustCompile(`/assets/index-[A-Za-z0-9_-]+\.js`).FindString(index)
	if asset == "" {
		t.Fatalf("no hashed script in %q", index)
	}
	code, h, js := fetch(asset)
	if code != 200 || h.Get("Cache-Control") != "public, max-age=31536000, immutable" || !strings.Contains(js, "Hello from launchroom") {
		t.Fatalf("asset: %d %v %q", code, h, js)
	}
	if code, h, _ := fetch(asset, "Accept-Encoding", "zstd, gzip"); code != 200 || h.Get("Content-Encoding") != "zstd" || !strings.Contains(h.Get("Vary"), "Accept-Encoding") {
		t.Fatalf("pre-compressed asset: %d %v", code, h)
	}
	if code, h, _ := fetch(asset, "Accept-Encoding", "gzip"); code != 200 || h.Get("Content-Encoding") != "gzip" {
		t.Fatalf("gzip asset: %d %v", code, h)
	}
	if code, _, body := fetch("/orders/42"); code != 200 || body != index {
		t.Fatalf("SPA fallback: %d %q", code, body)
	}
	if code, h, _ := fetch("/assets/missing-0000.js"); code != 404 || h.Get("Cache-Control") != "no-store" {
		t.Fatalf("missing chunk: %d %v", code, h)
	}

	// No container serves the site: only Caddy runs.
	f := client.Filters{}
	f.Add("label", names.LabelManaged+"=true")
	cs, err := be.api.ContainerList(ctx, client.ContainerListOptions{All: true, Filters: f})
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range cs.Items {
		if c.Labels[names.LabelSystem] == "" && !strings.Contains(strings.Join(c.Names, ","), "zot") {
			t.Errorf("container %v (%v) runs beside a static site", c.Names, c.Labels)
		}
	}

	// A new deployment: the route switches once the new files are ready.
	ns = nodeState(v2, v1)
	converge(t, e, ns, func() bool { return ready(v2.ID) })
	if _, _, body := fetch("/"); body == index {
		t.Fatal("still serving the first build")
	}
	_, _, index2 := fetch("/")
	asset2 := regexp.MustCompile(`/assets/index-[A-Za-z0-9_-]+\.js`).FindString(index2)
	if _, _, js := fetch(asset2); !strings.Contains(js, "Version two") {
		t.Fatalf("second build's script: %q", js)
	}
	// The first build's chunk stays available (old clients during a rollout).
	if code, h, js := fetch(asset); code != 200 || !strings.Contains(js, "Hello from launchroom") || h.Get("Cache-Control") != "public, max-age=31536000, immutable" {
		t.Fatalf("first build's chunk while kept: %d %v", code, h)
	}

	// Rollback: the kept files are served without a copy.
	ns = nodeState(v1, v2)
	start := time.Now()
	converge(t, e, ns, func() bool { return true })
	if _, _, body := fetch("/"); body != index {
		t.Fatal("rollback doesn't serve the first build")
	}
	t.Logf("rollback served after %s", time.Since(start).Round(time.Millisecond))

	// v2 leaves NodeState: deleted after the grace period.
	ns = nodeState(v1)
	converge(t, e, ns, func() bool { return true })
	deadline := time.Now().Add(time.Minute)
	for {
		sites.Kick()
		if _, err := os.Stat(staticDir + "/sites/" + string(v2.ID)); os.IsNotExist(err) {
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("an unlisted site was never deleted")
		}
		time.Sleep(time.Second)
	}
	if _, err := os.Stat(staticDir + "/sites/" + string(v1.ID) + "/files/index.html"); err != nil {
		t.Fatalf("the served site was deleted: %v", err)
	}
	// The static helpers are gone.
	f = client.Filters{}
	f.Add("label", names.LabelHelper+"="+names.HelperStatic)
	if hs, _ := be.api.ContainerList(ctx, client.ContainerListOptions{All: true, Filters: f}); len(hs.Items) != 0 {
		t.Fatalf("static helpers left: %d", len(hs.Items))
	}
}

func fallback(keep []state.StaticSiteSpec) []state.StaticSiteID {
	var out []state.StaticSiteID
	for _, k := range keep {
		out = append(out, k.ID)
	}
	return out
}

func hasFeature(fs []state.DaemonFeature, f state.DaemonFeature) bool {
	for _, x := range fs {
		if x == f {
			return true
		}
	}
	return false
}
