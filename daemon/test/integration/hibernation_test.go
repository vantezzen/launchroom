//go:build integration

package integration

import (
	"context"
	"crypto/rand"
	"encoding/json"
	"io"
	"net/http"
	"net/netip"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Hibernation (D115, docs/24) against launchroom's Caddy with the lr_wake
// module: a preview-like group of a Postgres (stage 0) and a slow-starting
// web app (stage 1) behind testHost.

const (
	hibGroup   = state.HibernationKey("env_01J9Z8X7W6V5T4S3R2Q1P0N9N4")
	hibEnv     = state.EnvironmentID("env_01J9Z8X7W6V5T4S3R2Q1P0N9N4")
	hibWeb     = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9W1")
	hibWebNext = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9W2")
	hibDB      = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9D1")
	hibRoute   = state.RouteID("rt_01J9Z8X7W6V5T4S3R2Q1P0N9N9")
	hibWakeAdr = "127.0.0.1:2024"
)

// webStart starts busybox httpd after $DELAY seconds (a slow app); /up is
// its health path. A config file run by path: no shell string (R1).
const webStart = `#!/bin/sh
sleep "${DELAY:-0}"
mkdir -p /www
echo "app $APP_NAME" > /www/index.html
echo up > /www/up
exec httpd -f -p 8080 -h /www
`

// hibDaemon is the part of launchroomd hibernation needs: the controller
// with its wake endpoint, the reconciler and a reconcile loop.
type hibDaemon struct {
	ctrl   *hibernate.Controller
	rec    *reconcile.Reconciler
	cancel context.CancelFunc
	wg     sync.WaitGroup
}

type hibEdge struct {
	*env
	image  state.ImageRef
	ro     reconcile.Options
	file   string
	token  string
	offset atomic.Int64
	avail  atomic.Int64
	ns     atomic.Pointer[state.NodeState]
	d      *hibDaemon
}

func (h *hibEdge) now() time.Time { return time.Now().Add(time.Duration(h.offset.Load())) }

func setupHibernation(t *testing.T) *hibEdge {
	t.Helper()
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	insp, err := api.ImageInspect(t.Context(), localCaddyImage)
	_ = api.Close()
	if err != nil || len(insp.RepoDigests) == 0 {
		t.Skipf("%s is not loaded (run `make caddy-image`): %v", localCaddyImage, err)
	}
	if insp.Config == nil || !caddy.WakeSupported(insp.Config.Labels) {
		t.Skipf("%s has no wake module (label %s)", localCaddyImage, caddy.LabelWake)
	}
	_, digest, _ := strings.Cut(insp.RepoDigests[0], "@")
	guardAllowSystemDigest(t, names.SystemCaddy, digest)

	h := &hibEdge{image: state.ImageRef("docker.io/library/launchroom-dev-caddy@" + digest), file: filepath.Join(t.TempDir(), "hibernation.json")}
	h.avail.Store(64 << 10)
	tokFile := filepath.Join(t.TempDir(), "wake-token")
	// The controller is built per daemon (restart recovery); the Manager asks
	// whichever runs now.
	wake := &wakeProxy{h: h}
	h.env = setupEdgeRec(t, caddy.Options{}, nil, nil, func(mo *caddy.ManagerOptions, pol *policy.Config) {
		pol.SystemImageDigests[names.SystemCaddy] = append(pol.SystemImageDigests[names.SystemCaddy], digest)
		pol.AllowedRegistries = append(pol.AllowedRegistries, "docker.io/library/")
		mo.Wake, mo.WakeURL = wake, "http://"+hibWakeAdr
	}, func(ro *reconcile.Options) { h.ro = *ro })
	h.start(t, tokFile)
	t.Cleanup(h.stop)
	return h
}

// wakeProxy forwards caddy.WakeRoutes to the running daemon's controller.
type wakeProxy struct{ h *hibEdge }

func (w *wakeProxy) Routes() map[state.RouteID]caddy.RouteWake { return w.h.d.ctrl.Routes() }
func (w *wakeProxy) Token() []byte                             { return w.h.d.ctrl.Token() }

// start runs a launchroomd: a new controller (loading the persisted state),
// a new reconciler, the wake endpoint and a reconcile loop.
func (h *hibEdge) start(t *testing.T, tokFile string) {
	t.Helper()
	d := &hibDaemon{}
	kick := make(chan struct{}, 1)
	notifyKick := func() {
		select {
		case kick <- struct{}{}:
		default:
		}
	}
	d.ctrl = hibernate.New(hibernate.Options{
		Edge: caddy.NewAdminClient(caddy.DefaultAdminListen), EdgeApplied: func() bool { return h.ingress.WakeApplied() },
		File: h.file, Tick: 500 * time.Millisecond, Now: h.now, OnWake: notifyKick,
		MemInfo: func() (int64, int64, bool) { return h.avail.Load(), 64 << 10, true },
	})
	if err := d.ctrl.LoadToken(tokFile); err != nil {
		t.Fatal(err)
	}
	h.token = string(d.ctrl.Token())
	ro := h.ro
	ro.Hibernation = d.ctrl
	ro.OnProgress = notifyKick
	d.rec = reconcile.New(ro)
	d.ctrl.SetRuntime(d.rec)
	h.d = d
	h.rec = d.rec
	ctx, cancel := context.WithCancel(context.Background())
	d.cancel = cancel
	d.wg.Add(3)
	go func() { defer d.wg.Done(); d.ctrl.Run(ctx) }()
	go func() {
		defer d.wg.Done()
		if err := d.ctrl.Serve(ctx, netip.MustParseAddrPort(hibWakeAdr)); err != nil {
			t.Errorf("wake endpoint: %v", err)
		}
	}()
	go func() {
		defer d.wg.Done()
		for {
			if ns := h.ns.Load(); ns != nil {
				pctx, pcancel := context.WithTimeout(ctx, 4*time.Minute)
				if err := d.rec.Reconcile(pctx, ns); err != nil && ctx.Err() == nil {
					t.Logf("reconcile: %v", err)
				}
				pcancel()
			}
			select {
			case <-ctx.Done():
				return
			case <-kick:
			case <-time.After(time.Second):
			}
		}
	}()
}

func (h *hibEdge) stop() {
	if h.d != nil {
		h.d.cancel()
		h.d.wg.Wait()
	}
}

// state is the group: Postgres (stage 0) and the web app (stage 1).
func (h *hibEdge) state(t *testing.T, version int64, web state.WorkloadID, delay string) *state.NodeState {
	t.Helper()
	ns, _ := h.nodeState(t, version, false, true)
	ns.System.Caddy.Image = h.image
	netID := state.NetworkID("net_01J9Z8X7W6V5T4S3R2Q1P0N9N0")
	ns.Networks = []state.NetworkSpec{{ID: netID, Name: "lr-e_itest", Subnet: "10.231.250.0/24"}}
	volID := state.VolumeID("vol_01J9Z8X7W6V5T4S3R2Q1P0N9D3")
	ns.Volumes = []state.VolumeSpec{{ID: volID, Name: "lr-v_itest-hib-db"}}
	seal := func(id state.WorkloadID, env map[string]secret.Secret) state.Sealed {
		s, err := sealed.SealWorkloadEnv(state.WorkloadEnv{ServerID: h.serverID, WorkloadID: id, Env: env}, h.key.PublicKey(), rand.Reader)
		if err != nil {
			t.Fatal(err)
		}
		return s
	}
	pgPort, webPort := state.Port(5432), state.Port(8080)
	ns.Workloads = []state.WorkloadSpec{
		{
			ID: hibDB, Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9D0", Environment: hibEnv, Deployment: "dpl_01J9Z8X7W6V5T4S3R2Q1P0N9D2",
			Image: postgresImage, Port: &pgPort,
			Env:          seal(hibDB, map[string]secret.Secret{"POSTGRES_USER": "app", "POSTGRES_PASSWORD": "pw-hib-123456", "POSTGRES_DB": "app"}),
			Health:       &state.HealthSpec{Type: state.HealthTCP, StartPeriod: "60s", Interval: "1s", Timeout: "1s", FailureThreshold: 3},
			Resources:    state.Resources{CPUs: 1, MemoryMB: 256, Pids: 256},
			Capabilities: []state.Capability{"CHOWN", "SETUID", "SETGID", "DAC_OVERRIDE", "FOWNER"},
			Networks:     []state.NetworkAttachment{{Network: netID, Aliases: []state.Slug{"db"}}},
			Mounts:       []state.Mount{{Volume: volID, Target: "/var/lib/postgresql"}},
			Restart:      state.RestartUnlessStopped, Role: state.RoleServing,
			Stop: &state.StopSpec{Signal: state.SignalInt, Timeout: "60s", NoInit: true},
		},
		{
			ID: web, Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9W0", Environment: hibEnv, Deployment: state.DeploymentID("dpl_" + string(web)[3:]),
			Image: busyboxImage, Port: &webPort,
			Env:       seal(web, map[string]secret.Secret{"DELAY": secret.Secret(delay), "APP_NAME": secret.Secret(strings.ToLower(string(web)))}),
			Files:     []state.ConfigFile{{Path: "/opt/start.sh", Content: webStart}},
			Command:   []string{"sh", "/opt/start.sh"},
			Health:    &state.HealthSpec{Type: state.HealthHTTP, Path: "/up", StartPeriod: "60s", Interval: "1s", Timeout: "1s", FailureThreshold: 3},
			Resources: state.Resources{CPUs: 0.5, MemoryMB: 64, Pids: 64},
			Networks:  []state.NetworkAttachment{{Network: netID, Aliases: []state.Slug{"web"}}},
			Restart:   state.RestartUnlessStopped, Role: state.RoleServing,
		},
	}
	ns.Routes = []state.RouteSpec{{ID: hibRoute, Hosts: []state.Hostname{testHost}, TLS: state.TLSInternal,
		Upstreams: []state.RouteUpstream{{Workload: web, Port: 8080}}}}
	ns.Hibernation = &state.HibernationSpec{Groups: []state.HibernationGroup{{
		Key: hibGroup, Environment: hibEnv, IdleAfter: "30m", WakeScreen: true,
		Members: []state.HibernationMember{{Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9D0", Stage: 0}, {Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9W0", Stage: 1}},
	}}}
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	return ns
}

func (h *hibEdge) group(t *testing.T) state.HibernationGroupStatus {
	t.Helper()
	st := h.d.ctrl.Status()
	if len(st) != 1 {
		t.Fatalf("groups %+v", st)
	}
	return st[0]
}

func (h *hibEdge) waitGroup(t *testing.T, what string, d time.Duration, cond func(state.HibernationGroupStatus) bool) state.HibernationGroupStatus {
	t.Helper()
	deadline := time.Now().Add(d)
	for {
		st := h.d.ctrl.Status()
		if len(st) == 1 && cond(st[0]) {
			return st[0]
		}
		if time.Now().After(deadline) {
			_, ws, ing := h.rec.Snapshot()
			t.Fatalf("waiting for %s: groups=%+v workloads=%+v ingress=%+v", what, st, ws, ing)
		}
		time.Sleep(200 * time.Millisecond)
	}
}

func asleep(st state.HibernationGroupStatus) bool { return st.State == state.HibernationAsleep }
func awake(st state.HibernationGroupStatus) bool  { return st.State == state.HibernationAwake }

func (h *hibEdge) hibernateNow(t *testing.T) {
	t.Helper()
	deadline := time.Now().Add(2 * time.Minute)
	for {
		err := h.d.ctrl.Task(&state.HibernationTaskSpec{Group: hibGroup, Action: state.ActionHibernate})
		if err == nil {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("hibernate now: %v", err)
		}
		time.Sleep(500 * time.Millisecond) // a hold (changing) right after a deploy
	}
	h.waitGroup(t, "asleep", 2*time.Minute, asleep)
}

func (h *hibEdge) running(t *testing.T, id state.WorkloadID) (bool, time.Time) {
	t.Helper()
	insp, err := h.api.ContainerInspect(t.Context(), "lr-"+strings.ToLower(string(id)), client.ContainerInspectOptions{})
	if err != nil {
		t.Fatalf("inspect %s: %v", id, err)
	}
	started, _ := time.Parse(time.RFC3339Nano, insp.Container.State.StartedAt)
	return insp.Container.State.Running, started
}

type hibResp struct {
	code   int
	header http.Header
	body   string
	took   time.Duration
}

func hibGet(t *testing.T, path string, hdr map[string]string) hibResp {
	t.Helper()
	c := edgeClient(false)
	c.Timeout = 60 * time.Second
	req, err := http.NewRequestWithContext(t.Context(), http.MethodGet, "https://"+testHost+path, nil) //nolint:gosec // G704: tests call their own local endpoints
	if err != nil {
		t.Fatal(err)
	}
	for k, v := range hdr {
		req.Header.Set(k, v)
	}
	start := time.Now()
	resp, err := c.Do(req) //nolint:gosec // G704: tests call their own local endpoints
	if err != nil {
		t.Fatalf("GET %s: %v", path, err)
	}
	defer func() { _ = resp.Body.Close() }()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<16))
	return hibResp{resp.StatusCode, resp.Header, string(b), time.Since(start)}
}

var browserNav = map[string]string{
	"User-Agent":     "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36",
	"Accept":         "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
	"Sec-Fetch-Mode": "navigate",
	"Sec-Fetch-Dest": "document",
}

// TestHibernation (docs/24 §15): idle hibernation, the health path, a held
// request (a bot), the wake screen for a browser navigation, a deploy
// while asleep, launchroomd restarts and memory admission.
func TestHibernation(t *testing.T) {
	h := setupHibernation(t)
	h.ns.Store(h.state(t, 1, hibWeb, "2"))
	h.waitGroup(t, "both members ready", 3*time.Minute, func(st state.HibernationGroupStatus) bool {
		return awake(st) && status(h.rec, hibWeb).Phase == state.PhaseHealthy && status(h.rec, hibDB).Phase == state.PhaseHealthy && h.ingress.WakeApplied()
	})
	if !h.ingress.WakeSupported() {
		t.Fatal("the wake module isn't seen on launchroom's Caddy")
	}
	if r := hibGet(t, "/", nil); r.code != 200 || !strings.Contains(r.body, "app ") {
		t.Fatalf("awake: %d %q", r.code, r.body)
	}

	t.Run("hibernates after idle", func(t *testing.T) {
		st := h.waitGroup(t, "no hold", time.Minute, func(st state.HibernationGroupStatus) bool { return st.Hold == "" && st.HibernatesAt != nil })
		h.offset.Store(int64(time.Until(*st.HibernatesAt) + time.Minute))
		h.waitGroup(t, "asleep after idle", 2*time.Minute, asleep)
		for _, id := range []state.WorkloadID{hibWeb, hibDB} {
			if run, _ := h.running(t, id); run {
				t.Errorf("%s still runs", id)
			}
		}
		h.waitGroup(t, "phase hibernating", time.Minute, func(state.HibernationGroupStatus) bool {
			return status(h.rec, hibWeb).Phase == state.PhaseHibernating && status(h.rec, hibDB).Phase == state.PhaseHibernating
		})
		evs := h.d.ctrl.PendingEvents()
		if len(evs) == 0 || evs[len(evs)-1].Kind != state.EventHibernated || evs[len(evs)-1].Trigger != state.TriggerIdle {
			t.Fatalf("events %+v", evs)
		}
		var stopped int
		for _, ev := range h.rec.PendingEvents() {
			if ev.Kind == state.EventStopped && ev.Reason == state.ReasonHibernated {
				stopped++
			}
		}
		if stopped != 2 {
			t.Errorf("stopped {hibernated} events: %d", stopped)
		}
		// The report validates with the new fields.
		_, ws, ing := h.rec.Snapshot()
		rep := state.Report{TypeMeta: state.NewTypeMeta(state.KindReport), ServerID: h.serverID, ObservedAt: time.Now().UTC(), Seq: 1, Full: true,
			AppliedVersion: 1, Workloads: ws, Ingress: ing, Hibernation: h.d.ctrl.Status(), HibernationEvents: evs, Events: h.rec.PendingEvents()}
		if err := rep.Validate(); err != nil {
			t.Fatalf("report: %v", err)
		}
		h.offset.Store(0)
	})

	t.Run("health path answers without waking", func(t *testing.T) {
		r := hibGet(t, "/up", map[string]string{"User-Agent": "UptimeRobot/2.0"})
		if r.code != 200 || r.body != "ok\n" || r.header.Get("Cache-Control") != "no-store" {
			t.Fatalf("health: %d %q %v", r.code, r.body, r.header)
		}
		r = hibGet(t, "/.well-known/launchroom/wake", nil)
		var ws struct{ State string }
		if r.code != 200 || json.Unmarshal([]byte(r.body), &ws) != nil || ws.State != "waking" {
			t.Fatalf("status path: %d %q", r.code, r.body)
		}
		time.Sleep(2 * time.Second)
		if st := h.group(t); !asleep(st) {
			t.Fatalf("the health path woke the group: %+v", st)
		}
	})

	t.Run("a bot is held until the app answers", func(t *testing.T) {
		r := hibGet(t, "/", map[string]string{"User-Agent": "curl/8.11.1", "Accept": "text/html"})
		if r.code != 200 || !strings.Contains(r.body, "app "+strings.ToLower(string(hibWeb))) {
			t.Fatalf("held request: %d %q", r.code, r.body)
		}
		t.Logf("held request answered in %s", r.took)
		st := h.waitGroup(t, "awake", time.Minute, awake)
		if st.LastWake == nil || st.LastWake.Trigger != state.TriggerRequest || st.LastWake.Outcome != state.WakeReady {
			t.Fatalf("last wake %+v", st.LastWake)
		}
		_, dbStarted := h.running(t, hibDB)
		_, webStarted := h.running(t, hibWeb)
		if !dbStarted.Before(webStarted) {
			t.Errorf("the database didn't start first: db %s, web %s", dbStarted, webStarted)
		}
	})

	t.Run("a browser navigation sees the wake screen", func(t *testing.T) {
		h.hibernateNow(t)
		r := hibGet(t, "/", browserNav)
		if r.code != 200 || !strings.Contains(r.body, "This app is waking up") || !strings.Contains(r.body, testHost) {
			t.Fatalf("wake screen: %d %q", r.code, r.body)
		}
		if r.took < 900*time.Millisecond {
			t.Errorf("the wake screen came after %s (screen_after 1 s)", r.took)
		}
		if cc := r.header.Get("Cache-Control"); cc != "no-store, private" || r.header.Get("X-Robots-Tag") != "noindex" {
			t.Errorf("headers %v", r.header)
		}
		// What the page's script does: poll, then open the URL again.
		deadline := time.Now().Add(time.Minute)
		for {
			s := hibGet(t, "/.well-known/launchroom/wake", nil)
			if strings.Contains(s.body, `"awake"`) {
				break
			}
			if time.Now().After(deadline) {
				t.Fatalf("never awake: %q", s.body)
			}
			time.Sleep(500 * time.Millisecond)
		}
		if r := hibGet(t, "/", browserNav); r.code != 200 || !strings.Contains(r.body, "app ") {
			t.Fatalf("after the wake: %d %q", r.code, r.body)
		}
	})

	t.Run("a deploy while asleep wakes the group", func(t *testing.T) {
		h.hibernateNow(t)
		h.ns.Store(h.state(t, 2, hibWebNext, "0"))
		st := h.waitGroup(t, "woke for the deploy", 3*time.Minute, func(st state.HibernationGroupStatus) bool {
			return awake(st) && st.LastWake != nil && st.LastWake.Trigger == state.TriggerChange && status(h.rec, hibWebNext).Phase == state.PhaseHealthy
		})
		t.Logf("deploy wake: %+v", st.LastWake)
		if r := hibGet(t, "/", nil); r.code != 200 || !strings.Contains(r.body, "app "+strings.ToLower(string(hibWebNext))) {
			t.Fatalf("new deployment: %d %q", r.code, r.body)
		}
	})

	t.Run("launchroomd restarts while asleep", func(t *testing.T) {
		h.hibernateNow(t)
		h.stop()
		h.start(t, filepath.Join(filepath.Dir(h.file), "wake-token-2"))
		// Passes run; nothing starts the sleeping members.
		time.Sleep(4 * time.Second)
		if st := h.group(t); !asleep(st) {
			t.Fatalf("after a restart: %+v", st)
		}
		if run, _ := h.running(t, hibWebNext); run {
			t.Fatal("a restarted launchroomd started a sleeping member")
		}
		if r := hibGet(t, "/", nil); r.code != 200 {
			t.Fatalf("wake after restart: %d %q", r.code, r.body)
		}
	})

	t.Run("Caddy restarts while asleep", func(t *testing.T) {
		h.hibernateNow(t)
		if _, err := h.api.ContainerRestart(t.Context(), names.CaddyContainer, client.ContainerRestartOptions{Timeout: ptrInt(5)}); err != nil {
			t.Fatal(err)
		}
		// The module's table is empty now: the first request asks launchroomd.
		deadline := time.Now().Add(time.Minute)
		for {
			c := edgeClient(false)
			c.Timeout = 60 * time.Second
			code, body, err := wafDo(t, c, http.MethodGet, "https://"+testHost+"/", nil, map[string]string{"User-Agent": "curl/8.11.1"})
			if err == nil && code == 200 && strings.Contains(body, "app ") {
				break
			}
			if time.Now().After(deadline) {
				t.Fatalf("after a Caddy restart: %d %q %v", code, body, err)
			}
			time.Sleep(time.Second)
		}
		h.waitGroup(t, "awake", time.Minute, awake)
	})

	t.Run("memory admission refuses a wake", func(t *testing.T) {
		h.hibernateNow(t)
		h.avail.Store(300)
		r := hibGet(t, "/", map[string]string{"User-Agent": "curl/8.11.1"})
		if r.code != 503 || !strings.Contains(r.body, "short on memory") || r.header.Get("Retry-After") != "30" {
			t.Fatalf("refused: %d %q %v", r.code, r.body, r.header)
		}
		st := h.group(t)
		if !asleep(st) || st.LastWake == nil || st.LastWake.Outcome != state.WakeRefused {
			t.Fatalf("after a refusal: %+v", st)
		}
		var refused bool
		for _, ev := range h.d.ctrl.PendingEvents() {
			refused = refused || (ev.Kind == state.EventWakeRefused && ev.AvailableMB == 300)
		}
		if !refused {
			t.Fatalf("no wake_refused event: %+v", h.d.ctrl.PendingEvents())
		}
		// Wake anyway (forced).
		h.avail.Store(64 << 10)
		if err := h.d.ctrl.Task(&state.HibernationTaskSpec{Group: hibGroup, Action: state.ActionWake, Force: true}); err != nil {
			t.Fatal(err)
		}
		h.waitGroup(t, "awake", 2*time.Minute, awake)
	})
}

// TestProxyHoldFix (docs/24 §6.6, the lab's scenario B): a route with one
// replica whose process listens only after a restart and 1 or 3 s answers
// 200, never a 502, through the rendered config.
func TestProxyHoldFix(t *testing.T) {
	h := setupHibernation(t)
	for _, delay := range []string{"1", "3"} {
		t.Run("listen after "+delay+"s", func(t *testing.T) {
			ns := h.state(t, 1, hibWeb, delay)
			ns.Hibernation = nil
			ns.Workloads = ns.Workloads[1:] // the app alone
			h.ns.Store(ns)
			deadline := time.Now().Add(3 * time.Minute)
			for status(h.rec, hibWeb).Phase != state.PhaseHealthy || hibGet(t, "/", nil).code != 200 {
				if time.Now().After(deadline) {
					t.Fatalf("never served: %+v", status(h.rec, hibWeb))
				}
				time.Sleep(time.Second)
			}
			ctx := t.Context()
			name := "lr-" + strings.ToLower(string(hibWeb))
			if _, err := h.api.ContainerRestart(ctx, name, client.ContainerRestartOptions{Timeout: ptrInt(1)}); err != nil {
				t.Fatal(err)
			}
			r := hibGet(t, "/", nil)
			if r.code != 200 {
				t.Fatalf("listen after %ss: %d %q after %s", delay, r.code, r.body, r.took)
			}
			t.Logf("listen after %ss: 200 in %s", delay, r.took)
			// Recreate for the next delay.
			h.ns.Store(nil)
			sweepWorkloads(t, h.api)
		})
	}
}

func ptrInt(v int) *int { return &v }

// sweepWorkloads removes the workload containers (the edge stays).
func sweepWorkloads(t *testing.T, api *client.Client) {
	t.Helper()
	f := client.Filters{}
	f.Add("label", names.LabelWorkload)
	cs, err := api.ContainerList(t.Context(), client.ContainerListOptions{All: true, Filters: f})
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range cs.Items {
		_, _ = api.ContainerRemove(t.Context(), c.ID, client.ContainerRemoveOptions{Force: true})
	}
}
