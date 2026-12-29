package build

import (
	"encoding/json"
	"testing"

	specs "github.com/opencontainers/image-spec/specs-go/v1"
	rpbuildkit "github.com/railwayapp/railpack/buildkit"
	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
)

// TestPatchedPlanConverts runs Railpack's own conversion to BuildKit steps,
// which the pinned frontend does in every build, on a plan with all of
// launchroom's changes. It panics on a plan it can't express.
func TestPatchedPlanConverts(t *testing.T) {
	p := miseDeployPlan()
	p.Steps[1].Inputs = append(p.Steps[1].Inputs, rpplan.NewLocalLayer())
	if err := applyPatch(p, presets.PlanPatch{
		BuildFiles:  map[string]string{"/opt/launchroom/x/a.js": "a"},
		DeployFiles: map[string]string{"/opt/launchroom/y/b.js": "b"},
		DeployOnly:  []string{".next/standalone"},
	}); err != nil {
		t.Fatal(err)
	}
	copyLibatomic(p, "linux/amd64")
	slimNodeRuntime(p, map[string]string{"node": "24.24.0"}, t.TempDir())
	removeExcluded(p)
	raw, err := json.Marshal(p)
	if err != nil {
		t.Fatal(err)
	}
	var sent rpplan.BuildPlan
	if err := json.Unmarshal(raw, &sent); err != nil {
		t.Fatal(err)
	}
	if _, _, err := rpbuildkit.ConvertPlanToLLB(&sent, rpbuildkit.ConvertPlanOptions{BuildPlatform: specs.Platform{OS: "linux", Architecture: "amd64"}}); err != nil {
		t.Fatal(err)
	}
}
