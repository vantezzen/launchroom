package metrics

import (
	"slices"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// systemParts maps LabelSystem values to the component they count for;
// every other container of this server without a workload is a task.
var systemParts = map[string]state.SystemComponent{
	names.SystemCaddy:      state.ComponentWebTraffic,
	names.SystemBuildkit:   state.ComponentBuilds,
	names.SystemTailscale:  state.ComponentPrivateNetwork,
	names.SystemAmbassador: state.ComponentPrivateNetwork,
}

// controlPlaneParts maps the control plane's compose services.
var controlPlaneParts = map[string]state.SystemComponent{
	"zot": state.ComponentRegistry, "headscale": state.ComponentPrivateNetwork,
	"postgres": state.ComponentDashboardDatabase, "valkey": state.ComponentDashboardCache,
}

// componentOf names the part of launchroom a non-workload container of this
// server belongs to (D169).
func componentOf(labels map[string]string) state.SystemComponent {
	if c, ok := systemParts[labels[names.LabelSystem]]; ok {
		return c
	}
	return state.ComponentTasks
}

// ownComponentOf does the same for the compose containers.
func ownComponentOf(c docker.OwnContainer) state.SystemComponent {
	if c.Role != "control-plane" {
		return state.ComponentServer
	}
	if p, ok := controlPlaneParts[c.Service]; ok {
		return p
	}
	return state.ComponentDashboard
}

// componentReading sums one sample's containers of a component.
type componentReading struct{ cores, memMB *float64 }

func (r *componentReading) add(cores, memMB *float64) {
	r.cores, r.memMB = plus(r.cores, cores), plus(r.memMB, memMB)
}

func plus(a, b *float64) *float64 {
	if a == nil || b == nil {
		if a == nil {
			return b
		}
		return a
	}
	return ptr(*a + *b)
}

// componentAcc averages a component over a minute. A component seen in only
// some samples (a short task) is averaged over as many samples as the host,
// so the parts add up to the host's average.
type componentAcc struct{ cpu, mem avg }

func componentSamples(m map[state.SystemComponent]*componentAcc, cpuSamples, memSamples int) []state.SystemComponentSample {
	var out []state.SystemComponentSample
	for part, a := range m {
		s := state.SystemComponentSample{Component: part, CPUCores: a.cpu.over(cpuSamples).float(1000), MemMB: a.mem.over(memSamples).int()}
		if s.CPUCores != nil || s.MemMB != nil {
			out = append(out, s)
		}
	}
	slices.SortFunc(out, func(a, b state.SystemComponentSample) int {
		if a.Component < b.Component {
			return -1
		}
		return 1
	})
	return out
}

// over spreads the sum over n samples when fewer had a value.
func (a avg) over(n int) avg {
	if a.n > 0 && a.n < n {
		a.n = n
	}
	return a
}
