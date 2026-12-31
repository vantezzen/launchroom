package watchdog

import (
	"context"
	"fmt"
	"slices"
	"strings"
	"sync"
	"time"

	cerrdefs "github.com/containerd/errdefs"
	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Container is one control-plane container as the watchdog sees it.
type Container struct {
	ID        string
	Service   state.ControlPlaneService
	State     state.ServiceState
	StartedAt *time.Time
	// Restarts is Docker's restart count.
	Restarts  int
	OOMKilled bool
	// ExitCode is the last exit code (stopped containers).
	ExitCode int
	// StartFailed: Docker could not start it (a full disk).
	StartFailed bool
}

// Engine reaches the control-plane containers. Through dockerd-guard it
// may only list, inspect and restart them (guard kind control-plane, D49
// addendum); restarting Postgres or Valkey is refused there too.
type Engine interface {
	// Containers are the control-plane containers of this host's install.
	Containers(ctx context.Context) ([]Container, error)
	// Restart restarts one, waiting up to stop for it to exit.
	Restart(ctx context.Context, id string, stop time.Duration) error
}

// The control plane's compose project (deploy/control-plane/compose.yml).
const (
	controlPlaneProject = "launchroom"
	labelComposeProject = "com.docker.compose.project"
	labelComposeService = "com.docker.compose.service"
)

// NewEngine adapts a Docker client (launchroomd's DOCKER_HOST: the guard).
func NewEngine(api *client.Client) Engine { return &mobyEngine{api: api} }

// knownFor is how long the containers' ids are remembered. A list costs
// Docker about 14 ms of CPU per container on a small server, inspecting one
// half a millisecond (D189).
const knownFor = 10 * time.Minute

type mobyEngine struct {
	api *client.Client

	mu    sync.Mutex
	known []service
	at    time.Time
}

type service struct {
	id   string
	name state.ControlPlaneService
}

func (e *mobyEngine) Containers(ctx context.Context) ([]Container, error) {
	e.mu.Lock()
	defer e.mu.Unlock()
	if len(e.known) > 0 && time.Since(e.at) < knownFor {
		if out, gone := e.inspect(ctx, e.known); !gone {
			return out, nil
		}
	}
	list, err := e.list(ctx)
	if err != nil {
		return nil, err
	}
	// A missing service can appear at any time, and only a list shows it.
	e.known, e.at = nil, time.Now()
	if complete(list) {
		e.known = list
	}
	out, _ := e.inspect(ctx, list)
	return out, nil
}

func (e *mobyEngine) list(ctx context.Context) ([]service, error) {
	f := client.Filters{}
	f.Add("label", names.LabelManaged+"=true", names.LabelRole+"=control-plane", labelComposeProject+"="+controlPlaneProject)
	list, err := e.api.ContainerList(ctx, client.ContainerListOptions{All: true, Filters: f})
	if err != nil {
		return nil, fmt.Errorf("list control-plane containers: %w", err)
	}
	var out []service
	for _, s := range list.Items {
		svc := state.ControlPlaneService(s.Labels[labelComposeService])
		if svc.Validate() != nil {
			continue // launchroomd, dockerd-guard, headscale: not watched
		}
		out = append(out, service{id: s.ID, name: svc})
	}
	return out, nil
}

// inspect looks at the containers. gone: one no longer exists, so it was
// probably recreated under another id.
func (e *mobyEngine) inspect(ctx context.Context, list []service) (out []Container, gone bool) {
	for _, s := range list {
		res, err := e.api.ContainerInspect(ctx, s.id, client.ContainerInspectOptions{})
		if err != nil {
			gone = gone || cerrdefs.IsNotFound(err)
			continue
		}
		out = append(out, fromInspect(s.name, res.Container))
	}
	return out, gone
}

func complete(list []service) bool {
	for _, svc := range allServices {
		if !slices.ContainsFunc(list, func(s service) bool { return s.name == svc }) {
			return false
		}
	}
	return true
}

func fromInspect(svc state.ControlPlaneService, r container.InspectResponse) Container {
	c := Container{ID: r.ID, Service: svc, State: state.ServiceStopped, Restarts: r.RestartCount}
	st := r.State
	if st == nil {
		return c
	}
	c.OOMKilled, c.ExitCode, c.StartFailed = st.OOMKilled, st.ExitCode, st.Error != ""
	switch {
	case st.Restarting:
		c.State = state.ServiceRestarting
	case st.Running && st.Health != nil && st.Health.Status == container.Unhealthy && !checkCannotRun(st.Health):
		c.State = state.ServiceUnhealthy
	case st.Running:
		c.State = state.ServiceRunning
	}
	if t, err := time.Parse(time.RFC3339Nano, st.StartedAt); err == nil && !t.IsZero() && t.Year() > 1 {
		t = t.UTC()
		c.StartedAt = &t
	}
	return c
}

// checkCannotRun: Docker couldn't start the health check on a full disk. That
// says nothing about the service, and a restart would only stop it: Docker
// can't start anything until there is space again (D194).
func checkCannotRun(h *container.Health) bool {
	if len(h.Log) == 0 {
		return false
	}
	last := h.Log[len(h.Log)-1]
	return last != nil && last.ExitCode == -1 && strings.Contains(last.Output, "no space left on device")
}

func (e *mobyEngine) Restart(ctx context.Context, id string, stop time.Duration) error {
	secs := int(stop / time.Second)
	_, err := e.api.ContainerRestart(ctx, id, client.ContainerRestartOptions{Timeout: &secs})
	return err
}

// stopGrace is how long a restart waits for a service to exit (compose's
// stop_grace_period: Horizon finishes its jobs).
func stopGrace(s state.ControlPlaneService) time.Duration {
	if s == state.CPHorizon {
		return 60 * time.Second
	}
	return 10 * time.Second
}

func restartable(s state.ControlPlaneService) bool {
	return slices.Contains(state.RestartableControlPlaneServices, s)
}
