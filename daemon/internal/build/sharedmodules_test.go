package build

import (
	"slices"
	"strings"
	"testing"

	specs "github.com/opencontainers/image-spec/specs-go/v1"
	rpbuildkit "github.com/railwayapp/railpack/buildkit"
	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/nextadapter"
	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
)

func nextPlan(t *testing.T, app string, finalize string) *rpplan.BuildPlan {
	t.Helper()
	p := miseDeployPlan()
	p.Steps[1].Inputs = append(p.Steps[1].Inputs, rpplan.NewLocalLayer())
	if err := applyPatch(p, presets.PlanPatch{AppendBuildCommands: []string{finalize}, DeployOnly: []string{app + ".next/standalone"}}); err != nil {
		t.Fatal(err)
	}
	return p
}

func TestShareStandaloneModules(t *testing.T) {
	for _, c := range []struct{ app, finalize string }{
		{"", nextadapter.FinalizeCommand},
		{"apps/web/", "cd apps/web && " + nextadapter.FinalizeCommand},
	} {
		p := nextPlan(t, c.app, c.finalize)
		before := len(p.Deploy.Inputs)
		shareStandaloneModules(p)
		n := len(p.Deploy.Inputs)
		if n != before+1 {
			t.Fatalf("%q: deploy inputs = %+v", c.app, p.Deploy.Inputs)
		}
		modules, files := p.Deploy.Inputs[n-2], p.Deploy.Inputs[n-1]
		if modules.Step != "build" || !slices.Equal(modules.Include, []string{c.app + ".next/standalone/node_modules"}) ||
			files.Step != appFilesStep || !slices.Equal(files.Include, []string{c.app + ".next/standalone"}) || len(files.Exclude) != 0 {
			t.Fatalf("%q: the packages need a layer before the app's: %+v", c.app, p.Deploy.Inputs)
		}
		step := p.Steps[len(p.Steps)-1]
		cmd, ok := step.Commands[0].(rpplan.ExecCommand)
		if !ok || step.Name != appFilesStep || len(step.Secrets) != 0 || cmd.CustomName != c.finalize ||
			!strings.HasSuffix(cmd.Cmd, " '"+c.finalize+" && rm -rf -- /app/"+c.app+".next/standalone/node_modules'") {
			t.Fatalf("%q: step = %+v", c.app, step)
		}
		for _, s := range p.Steps {
			if s.Name != "build" {
				continue
			}
			for _, b := range s.Commands {
				if ex, ok := b.(rpplan.ExecCommand); ok && ex.CustomName == c.finalize {
					t.Fatalf("%q: the build step deletes the packages the image takes from it", c.app)
				}
			}
		}
		if _, _, err := rpbuildkit.ConvertPlanToLLB(p, rpbuildkit.ConvertPlanOptions{BuildPlatform: specs.Platform{OS: "linux", Architecture: "amd64"}}); err != nil {
			t.Fatal(err)
		}
	}

	// Another command after the build, or another folder: nothing changes.
	for _, p := range []*rpplan.BuildPlan{nextPlan(t, "", "cp -r .next/static x"), miseDeployPlan()} {
		steps, inputs := len(p.Steps), len(p.Deploy.Inputs)
		shareStandaloneModules(p)
		if len(p.Steps) != steps || len(p.Deploy.Inputs) != inputs {
			t.Fatalf("changed a plan without the adapter: %+v", p.Deploy.Inputs)
		}
	}
}
