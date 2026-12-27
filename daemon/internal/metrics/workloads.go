package metrics

import (
	"context"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ctrReading is the previous CPU counter of a container.
type ctrReading struct {
	read  time.Time
	cpuNs uint64
}

type workloadReading struct {
	id           state.WorkloadID
	cores, memMB *float64
}

type workloadReadings struct {
	at         time.Time
	items      []workloadReading
	buildCPU   *float64
	components map[state.SystemComponent]*componentReading
}

// sampleWorkloads reads the stats of every running managed workload
// container and of launchroom's own containers (bounded concurrency, per-call
// timeout). A container whose stats fail is left out of this sample; its
// usage shows as not attributed on the dashboard.
func (c *Collector) sampleWorkloads(ctx context.Context, now time.Time) workloadReadings {
	out := workloadReadings{at: now, components: map[state.SystemComponent]*componentReading{}}
	if c.o.Containers == nil || c.o.Stats == nil {
		return out
	}
	lctx, cancel := context.WithTimeout(ctx, statsTimeout)
	ctrs, err := c.o.Containers.ListContainers(lctx, nil)
	cancel()
	if err != nil {
		c.o.Log.Debug("listing containers for metrics failed", "err", err)
		return out
	}
	type job struct {
		id   string
		wl   state.WorkloadID
		part state.SystemComponent
		own  *docker.OwnContainer
	}
	var jobs []job
	for _, ct := range ctrs {
		wl := state.WorkloadID(ct.Labels[names.LabelWorkload])
		if !ct.Running() || (wl != "" && wl.Validate() != nil) {
			continue
		}
		j := job{id: ct.ID, wl: wl}
		if wl == "" {
			j.part = componentOf(ct.Labels)
		}
		jobs = append(jobs, j)
	}
	if c.o.Own != nil {
		octx, cancel := context.WithTimeout(ctx, statsTimeout)
		own, err := c.o.Own.OwnContainers(octx)
		cancel()
		if err != nil {
			c.o.Log.Debug("listing launchroom's own containers for metrics failed", "err", err)
		}
		for i := range own {
			jobs = append(jobs, job{id: own[i].ID, part: ownComponentOf(own[i]), own: &own[i]})
		}
	}
	results := make([]*docker.ContainerStats, len(jobs))
	var wg sync.WaitGroup
	sem := make(chan struct{}, statsWorkers)
	for i, j := range jobs {
		wg.Add(1)
		go func() {
			defer wg.Done()
			select {
			case sem <- struct{}{}:
			case <-ctx.Done():
				return
			}
			defer func() { <-sem }()
			sctx, cancel := context.WithTimeout(ctx, statsTimeout)
			defer cancel()
			var s docker.ContainerStats
			var err error
			if j.own != nil {
				s, err = c.o.Own.OwnContainerStats(sctx, *j.own)
			} else {
				s, err = c.o.Stats.ContainerStats(sctx, j.id)
			}
			if err != nil {
				c.o.Log.Debug("container stats failed", "workload", j.wl, "component", j.part, "err", err)
				return
			}
			results[i] = &s
		}()
	}
	wg.Wait()

	seen := make(map[string]bool, len(jobs))
	for i, j := range jobs {
		s := results[i]
		if s == nil {
			continue
		}
		seen[j.id] = true
		r := workloadReading{id: j.wl}
		read := s.Read
		if read.IsZero() {
			read = now
		}
		if prev, ok := c.prevCtr[j.id]; ok && read.After(prev.read) && s.CPUTotalNs >= prev.cpuNs {
			cores := float64(s.CPUTotalNs-prev.cpuNs) / float64(read.Sub(prev.read).Nanoseconds())
			r.cores = ptr(min(max(cores, 0), 4096))
		}
		c.prevCtr[j.id] = ctrReading{read: read, cpuNs: s.CPUTotalNs}
		if s.HasMemory {
			r.memMB = ptr(float64(s.MemUsedBytes) / (1 << 20))
		}
		if j.wl == "" {
			if j.part == state.ComponentBuilds {
				out.buildCPU = r.cores
			}
			part := out.components[j.part]
			if part == nil {
				part = &componentReading{}
				out.components[j.part] = part
			}
			part.add(r.cores, r.memMB)
			continue
		}
		if r.cores != nil || r.memMB != nil {
			out.items = append(out.items, r)
		}
	}
	for id := range c.prevCtr {
		if !seen[id] {
			delete(c.prevCtr, id)
		}
	}
	return out
}
