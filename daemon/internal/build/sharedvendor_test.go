package build

import (
	"strings"
	"testing"

	rpplan "github.com/railwayapp/railpack/core/plan"
)

func composerPlan(input rpplan.Layer) *rpplan.BuildPlan {
	p := rpplan.NewBuildPlan()
	p.Steps = []rpplan.Step{*rpplan.NewStep(composerStep), *rpplan.NewStep("build")}
	p.Deploy.Base = rpplan.NewStepLayer(composerStep)
	p.Deploy.Inputs = []rpplan.Layer{input}
	return p
}

func TestShareVendor(t *testing.T) {
	for name, exclude := range map[string][]string{"with node_modules": {"node_modules"}, "nothing left out": nil} {
		t.Run(name, func(t *testing.T) {
			p := composerPlan(rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"."}, Exclude: exclude}))
			removeExcluded(p)
			shareVendor(p)
			if len(p.Steps) != 3 || p.Deploy.Inputs[0].Step != appFilesStep || len(p.Deploy.Inputs[0].Exclude) != 0 {
				t.Fatalf("plan %+v", p)
			}
			if got := stepScripts(p, composerStep); !strings.HasSuffix(got, "rm -f /tmp/launchroom-vendor'") || !strings.Contains(got, vendorSum) {
				t.Errorf("composer step %q", got)
			}
			files := stepScripts(p, appFilesStep)
			if !strings.Contains(files, "then rm -rf /app/vendor; fi") || strings.Contains(files, "node_modules") != (exclude != nil) {
				t.Errorf("app files step %q", files)
			}
			if p.Steps[2].Inputs[0].Step != "build" || len(p.Steps[2].Secrets) != 0 {
				t.Errorf("app files step %+v", p.Steps[2])
			}
		})
	}
	// The scripts are quoted with single quotes.
	if strings.Contains(rememberVendor+dropVendor, "'") {
		t.Error("a script has a single quote")
	}
}

func TestShareVendorLeavesOtherPlansAlone(t *testing.T) {
	pattern := composerPlan(rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"."}, Exclude: []string{"*.log"}}))
	otherBase := composerPlan(rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"."}}))
	otherBase.Deploy.Base = rpplan.NewStepLayer("packages:apt:runtime")
	folder := composerPlan(rpplan.NewStepLayer("build", rpplan.Filter{Include: []string{"/app/public"}}))
	for name, p := range map[string]*rpplan.BuildPlan{"pattern": pattern, "other base": otherBase, "one folder": folder} {
		shareVendor(p)
		if len(p.Steps) != 2 || p.Deploy.Inputs[0].Step != "build" || stepScripts(p, composerStep) != "" {
			t.Errorf("%s: changed %+v", name, p)
		}
	}
}

// stepScripts joins the commands of a step.
func stepScripts(p *rpplan.BuildPlan, name string) string {
	var out []string
	for _, s := range p.Steps {
		if s.Name != name {
			continue
		}
		for _, c := range s.Commands {
			if ex, ok := c.(rpplan.ExecCommand); ok {
				out = append(out, ex.Cmd)
			}
		}
	}
	return strings.Join(out, "\n")
}
