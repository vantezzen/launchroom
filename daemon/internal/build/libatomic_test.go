package build

import (
	"slices"
	"testing"

	rpgenerate "github.com/railwayapp/railpack/core/generate"
	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// nodePlan is the shape of Railpack's plan for a Node.js app whose runtime
// image gets the packages.
func nodePlan(packages ...string) *rpplan.BuildPlan {
	p := rpplan.NewBuildPlan()
	p.Steps = []rpplan.Step{
		{Name: "packages:mise", Inputs: []rpplan.Layer{rpplan.NewImageLayer(rpgenerate.RailpackBuilderImage)}},
		{Name: "build", Inputs: []rpplan.Layer{rpplan.NewStepLayer("packages:mise")}},
		{Name: runtimeAptStep, Inputs: []rpplan.Layer{rpplan.NewImageLayer(rpplan.RailpackRuntimeImage)},
			Commands: []rpplan.Command{(&rpgenerate.BuildStepOptions{}).NewAptInstallCommand(packages)}},
	}
	p.Deploy.Base = rpplan.NewStepLayer(runtimeAptStep)
	p.Deploy.Inputs = []rpplan.Layer{rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"."}})}
	return p
}

func TestCopyLibatomic(t *testing.T) {
	for platform, path := range map[state.Platform]string{
		"linux/amd64": "/usr/lib/x86_64-linux-gnu/libatomic.so.1",
		"linux/arm64": "/usr/lib/aarch64-linux-gnu/libatomic.so.1",
	} {
		p := nodePlan("libatomic1")
		copyLibatomic(p, platform)
		if len(p.Steps) != 2 || p.Deploy.Base.Image != rpplan.RailpackRuntimeImage || p.Deploy.Base.Step != "" {
			t.Fatalf("%s: the package step stays: %+v", platform, p)
		}
		first := p.Deploy.Inputs[0]
		if len(p.Deploy.Inputs) != 2 || first.Image != rpgenerate.RailpackBuilderImage || !slices.Equal(first.Include, []string{path}) {
			t.Fatalf("%s: deploy inputs = %+v", platform, p.Deploy.Inputs)
		}
	}
}

// Anything but the one known package on the one known image keeps apt.
func TestCopyLibatomicLeavesOtherPlans(t *testing.T) {
	otherBase := nodePlan("libatomic1")
	otherBase.Steps[2].Inputs[0].Image = "debian:12"
	shared := nodePlan("libatomic1")
	shared.Steps[1].Inputs = append(shared.Steps[1].Inputs, rpplan.NewStepLayer(runtimeAptStep))
	noBuilder := nodePlan("libatomic1")
	noBuilder.Steps[0].Inputs[0].Image = "node:24"
	for name, c := range map[string]struct {
		plan     *rpplan.BuildPlan
		platform state.Platform
	}{
		"more packages":    {nodePlan("libatomic1", "ffmpeg"), "linux/amd64"},
		"another package":  {nodePlan("ffmpeg"), "linux/amd64"},
		"another platform": {nodePlan("libatomic1"), "linux/riscv64"},
		"another base":     {otherBase, "linux/amd64"},
		"step used twice":  {shared, "linux/amd64"},
		"no builder image": {noBuilder, "linux/amd64"},
	} {
		copyLibatomic(c.plan, c.platform)
		if len(c.plan.Steps) != 3 || c.plan.Deploy.Base.Step != runtimeAptStep || len(c.plan.Deploy.Inputs) != 1 {
			t.Errorf("%s: the plan changed: %+v", name, c.plan)
		}
	}
}
