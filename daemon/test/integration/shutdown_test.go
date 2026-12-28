//go:build integration

package integration

import (
	"context"
	"crypto/rand"
	"io"
	"net/http"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/build"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// The stop signal reaches an app behind `npm run start` and Railpack's PHP
// start script, so a request that takes 3 seconds still gets its answer when
// the container stops (docs/04 §8 Stopping, D186).
func TestStopLetsWorkInProgressFinish(t *testing.T) {
	be := setupBuild(t)
	ctx, cancel := context.WithTimeout(t.Context(), 30*time.Minute)
	defer cancel()
	be.issuer.mu.Lock()
	be.issuer.nodeApps[state.AppRepository(itService)] = true
	be.issuer.mu.Unlock()

	image := func(task state.TaskID, fixture, start string) state.ImageRef {
		t.Helper()
		be.lease(task)
		sink := &captureSink{}
		out, err := be.builder.Run(ctx, build.Job{Task: task, Inputs: be.inputs(fixture, state.BuilderAuto), Image: appImage, Sink: sink})
		if err != nil {
			t.Fatalf("build %s: %v\n%s", fixture, err, tail(sink.all(), 80))
		}
		if out.Summary.StartCommand != start {
			t.Fatalf("%s starts with %q, want %q", fixture, out.Summary.StartCommand, start)
		}
		return out.Image
	}
	node := image("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9S1", "node-shutdown", "npm run start")
	php := image("tsk_01J9Z8X7W6V5T4S3R2Q1P0N9S2", "php-shutdown", "/start-container.sh")

	for _, c := range []struct {
		name    string
		id      state.WorkloadID
		image   state.ImageRef
		command []string
		env     map[string]secret.Secret
		drain   time.Duration
		log     string
		// measure only logs the outcome: what happens without the setting.
		measure bool
	}{
		{name: "npm", id: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9S3", image: node, log: "clean exit"},
		{name: "npm as a command of its own", id: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9S4", image: node, command: []string{"npm", "run", "start"}, log: "clean exit"},
		{name: "php", id: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9S5", image: php, log: "shutdown complete"},
		{name: "npm with sh", id: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9S6", image: node, env: map[string]secret.Secret{"NPM_CONFIG_SCRIPT_SHELL": "/bin/sh"}, measure: true},
		{name: "npm with sh, drained first", id: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9S7", image: node, env: map[string]secret.Secret{"NPM_CONFIG_SCRIPT_SHELL": "/bin/sh"}, drain: 8 * time.Second, measure: true},
	} {
		t.Run(c.name, func(t *testing.T) {
			mon := health.NewMonitor(ctx, health.MonitorOptions{})
			defer mon.Close()
			rec := reconcile.New(reconcile.Options{
				ServerID: be.serverID, Docker: be.engine, Policy: policy.DefaultConfig(), Health: mon,
				EnvHashKey: docker.EnvHashKey(be.key.Bytes()),
				OpenEnv: func(s *state.WorkloadSpec) (map[string]secret.Secret, error) {
					return sealed.OpenWorkloadEnv(s.Env, be.key, be.serverID, s.ID)
				},
			})
			env := map[string]secret.Secret{"PORT": "8080"}
			for k, v := range c.env {
				env[k] = v
			}
			envSealed, err := sealed.SealWorkloadEnv(state.WorkloadEnv{ServerID: be.serverID, WorkloadID: c.id, Env: env}, be.key.PublicKey(), rand.Reader)
			if err != nil {
				t.Fatal(err)
			}
			port := state.Port(8080)
			ns := &state.NodeState{
				TypeMeta: state.NewTypeMeta(state.KindNodeState), ServerID: be.serverID, Version: 1, IssuedAt: time.Now().UTC(),
				Networks: []state.NetworkSpec{{ID: "net_01J9Z8X7W6V5T4S3R2Q1P0N9S8", Name: "lr-e_itest-stop", Subnet: "10.231.248.0/24"}},
				Volumes:  []state.VolumeSpec{}, Ambassadors: []state.AmbassadorSpec{}, Routes: []state.RouteSpec{},
				Firewall: state.FirewallSpec{MeshAllow: []state.MeshAllowRule{}},
				Workloads: []state.WorkloadSpec{{
					ID: c.id, Service: itService, Environment: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Deployment: itDeployment,
					Image: c.image, Command: c.command, Env: envSealed, Port: &port,
					Health:    &state.HealthSpec{Type: state.HealthHTTP, Path: "/", StartPeriod: "60s", Interval: "1s", Timeout: "1s", FailureThreshold: 5},
					Resources: state.Resources{CPUs: 1, MemoryMB: 256, Pids: 256},
					Networks:  []state.NetworkAttachment{{Network: "net_01J9Z8X7W6V5T4S3R2Q1P0N9S8", Aliases: []state.Slug{"app"}}},
					Restart:   state.RestartUnlessStopped, Role: state.RoleServing,
					Capabilities: []state.Capability{"NET_BIND_SERVICE"},
				}},
			}
			if err := ns.Validate(); err != nil {
				t.Fatal(err)
			}
			until := func(what string, done func() bool) {
				t.Helper()
				for deadline := time.Now().Add(3 * time.Minute); !done(); time.Sleep(500 * time.Millisecond) {
					if time.Now().After(deadline) {
						t.Fatalf("%s never happened: %+v", what, status(rec, c.id))
					}
					if err := rec.Reconcile(ctx, ns); err != nil {
						t.Logf("reconcile: %v", err)
					}
				}
			}
			until("healthy", func() bool { return status(rec, c.id).Phase == state.PhaseHealthy })
			id := status(rec, c.id).ContainerID
			insp, err := be.api.ContainerInspect(ctx, id, client.ContainerInspectOptions{})
			if err != nil {
				t.Fatal(err)
			}
			url := "http://" + insp.Container.NetworkSettings.Networks["lr-e_itest-stop"].IPAddress.String() + ":8080/slow"

			answer := make(chan string, 1)
			go func() {
				req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
				if err != nil {
					answer <- err.Error()
					return
				}
				resp, err := noRedirect.Do(req) //nolint:gosec // G704: the test's own container
				if err != nil {
					answer <- err.Error()
					return
				}
				defer func() { _ = resp.Body.Close() }()
				body, err := io.ReadAll(resp.Body)
				if err != nil {
					answer <- err.Error()
					return
				}
				answer <- strings.TrimSpace(string(body))
			}()
			time.Sleep(time.Second)

			drainUntil := time.Now().UTC().Add(c.drain)
			ns.Workloads[0].Role, ns.Workloads[0].DrainUntil = state.RoleDraining, &drainUntil
			ns.Version = 2
			exit := -1
			until("the stop", func() bool {
				i, err := be.api.ContainerInspect(ctx, id, client.ContainerInspectOptions{})
				if err != nil || i.Container.State.Running {
					return false
				}
				exit = i.Container.State.ExitCode
				return true
			})
			got, logs := <-answer, containerLogs(t, be.api, id) //nolint:contextcheck // uses the test's own context
			t.Logf("answer %q, exit code %d, %d stop signals", got, exit, strings.Count(logs, "stop signal"))
			if c.measure {
				return
			}
			if got != "done" || exit != 0 || !strings.Contains(logs, c.log) || strings.Contains(logs, "stop signal 2") {
				t.Fatalf("answer %q, exit code %d, want the full answer and a clean exit\n%s", got, exit, tail(logs, 30))
			}
		})
	}
}
