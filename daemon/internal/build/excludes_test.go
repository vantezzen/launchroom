package build

import (
	"slices"
	"testing"

	rpplan "github.com/railwayapp/railpack/core/plan"
)

func excludePlan(exclude []string, others ...rpplan.Layer) *rpplan.BuildPlan {
	p := rpplan.NewBuildPlan()
	p.Steps = []rpplan.Step{*rpplan.NewStep("install"), *rpplan.NewStep("build")}
	p.Deploy.Inputs = append(others, rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"."}, Exclude: exclude}))
	return p
}

func TestRemoveExcluded(t *testing.T) {
	nodeModules := rpplan.NewStepLayer("install", rpplan.Filter{Include: []string{"/app/node_modules"}})
	mise := rpplan.NewStepLayer("install", rpplan.Filter{Include: []string{"/mise/shims"}})
	for name, c := range map[string]struct {
		plan        *rpplan.BuildPlan
		command     string
		keepPattern bool
	}{
		"nothing else in /app":       {excludePlan([]string{"node_modules"}, mise), "rm -rf -- /app/node_modules", false},
		"node_modules from its step": {excludePlan([]string{"node_modules", ".yarn"}, nodeModules), "rm -rf -- /app/node_modules /app/.yarn", true},
		"nested folder":              {excludePlan([]string{"var/cache"}), "rm -rf -- /app/var/cache", false},
	} {
		t.Run(name, func(t *testing.T) {
			removeExcluded(c.plan)
			removeExcluded(c.plan)
			in := c.plan.Deploy.Inputs[len(c.plan.Deploy.Inputs)-1]
			if in.Step != appFilesStep || (len(in.Exclude) > 0) != c.keepPattern || !slices.Equal(in.Include, []string{"."}) {
				t.Fatalf("input %+v", in)
			}
			if len(c.plan.Steps) != 3 {
				t.Fatalf("%d steps", len(c.plan.Steps))
			}
			step := c.plan.Steps[2]
			if step.Inputs[0].Step != "build" || len(step.Secrets) != 0 || len(step.Caches) != 0 {
				t.Errorf("step %+v", step)
			}
			if ex, ok := step.Commands[0].(rpplan.ExecCommand); !ok || ex.Cmd != c.command {
				t.Errorf("command %+v", step.Commands[0])
			}
		})
	}
}

func TestRemoveExcludedLeavesPatternsAlone(t *testing.T) {
	for _, exclude := range [][]string{nil, {"/app/"}, {"*.log"}, {"!keep"}, {"../x"}, {"a/../../x"}, {"node_modules", "a b"}, {"-rf"}, {""}} {
		p := excludePlan(exclude)
		removeExcluded(p)
		if len(p.Steps) != 2 || p.Deploy.Inputs[0].Step != "build" || len(p.Deploy.Inputs[0].Exclude) != len(exclude) {
			t.Errorf("%q changed the plan: %+v", exclude, p.Deploy.Inputs[0])
		}
	}
}
