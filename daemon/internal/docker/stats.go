package docker

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"slices"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/names"
)

// ContainerStats is one usage reading of a container (Docker's stats API,
// one-shot, no streaming).
type ContainerStats struct {
	// Read is when Docker took the reading.
	Read time.Time
	// CPUTotalNs is the cumulative CPU time of the container (nanoseconds).
	CPUTotalNs uint64
	// MemUsedBytes is memory usage minus the inactive file cache (what `docker stats` shows).
	MemUsedBytes uint64
	// HasMemory is false when Docker reported no memory usage (e.g. stopped container).
	HasMemory bool
}

// StatsOps reads container usage for metrics (docs/design/direction.md §8.2).
// Only containers managed by this server are read.
type StatsOps interface {
	ContainerStats(ctx context.Context, id string) (ContainerStats, error)
}

// OwnContainer is a running container of launchroom itself that no NodeState
// describes: the control plane's compose services, launchroomd and its guard.
type OwnContainer struct {
	ID string
	// Role is the launchroom.role label; Service the compose service.
	Role, Service string
}

// OwnOps reads the usage of launchroom's own compose containers (D169).
// Only their labels and stats are read: they are never inspected here,
// since an inspect document carries the environment.
type OwnOps interface {
	OwnContainers(ctx context.Context) ([]OwnContainer, error)
	OwnContainerStats(ctx context.Context, c OwnContainer) (ContainerStats, error)
}

var (
	_ StatsOps = (*Engine)(nil)
	_ OwnOps   = (*Engine)(nil)
)

// ownRoles are the role labels of deploy/control-plane and deploy/daemon.
var ownRoles = []string{"control-plane", "launchroomd", "dockerd-guard"}

// OwnContainers implements OwnOps.
func (e *Engine) OwnContainers(ctx context.Context) ([]OwnContainer, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	items, gen, ok := e.own.get()
	if !ok {
		f := client.Filters{}
		f.Add("label", names.LabelManaged+"=true")
		res, err := e.api.ContainerList(ctx, client.ContainerListOptions{Filters: f})
		if err != nil {
			return nil, wrap("list own containers", err)
		}
		items = res.Items
		e.own.put(gen, items)
	}
	var out []OwnContainer
	for _, s := range items {
		if role := s.Labels[names.LabelRole]; slices.Contains(ownRoles, role) {
			out = append(out, OwnContainer{ID: s.ID, Role: role, Service: s.Labels["com.docker.compose.service"]})
		}
	}
	return out, nil
}

// OwnContainerStats implements OwnOps.
func (e *Engine) OwnContainerStats(ctx context.Context, c OwnContainer) (ContainerStats, error) {
	if !slices.Contains(ownRoles, c.Role) {
		return ContainerStats{}, fmt.Errorf("%w: container %s", ErrNotManaged, shortID(c.ID))
	}
	s, err := e.readStats(ctx, c.ID)
	if err != nil {
		e.own.forget() // an update may have replaced it
	}
	return s, err
}

const maxStatsBody = 1 << 20

// ContainerStats implements StatsOps.
func (e *Engine) ContainerStats(ctx context.Context, id string) (ContainerStats, error) {
	if err := e.mustOwnContainer(ctx, id); err != nil {
		return ContainerStats{}, err
	}
	return e.readStats(ctx, id)
}

func (e *Engine) readStats(ctx context.Context, id string) (ContainerStats, error) {
	ctx, cancel := e.call(ctx)
	defer cancel()
	res, err := e.api.ContainerStats(ctx, id, client.ContainerStatsOptions{})
	if err != nil {
		return ContainerStats{}, wrap("container stats", err)
	}
	defer func() { _ = res.Body.Close() }()
	var s container.StatsResponse
	if err := json.NewDecoder(io.LimitReader(res.Body, maxStatsBody)).Decode(&s); err != nil {
		return ContainerStats{}, fmt.Errorf("docker: decode container stats: %w", err)
	}
	return statsFrom(&s), nil
}

func statsFrom(s *container.StatsResponse) ContainerStats {
	out := ContainerStats{Read: s.Read.UTC(), CPUTotalNs: s.CPUStats.CPUUsage.TotalUsage}
	if u := s.MemoryStats.Usage; u > 0 {
		inactive := s.MemoryStats.Stats["inactive_file"] // cgroup v2
		if v, ok := s.MemoryStats.Stats["total_inactive_file"]; ok {
			inactive = v // cgroup v1
		}
		if inactive < u {
			u -= inactive
		}
		out.MemUsedBytes, out.HasMemory = u, true
	}
	return out
}
