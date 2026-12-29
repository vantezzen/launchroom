package build

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	specs "github.com/opencontainers/image-spec/specs-go/v1"
	rpbuildkit "github.com/railwayapp/railpack/buildkit"
	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Railpack's own plan of a Laravel app with a Vite frontend: the assets are
// still built with Node.js, and the runtime image takes neither it nor
// node_modules. Removing the chip brings both back.
func TestLaravelLeavesNodeBehind(t *testing.T) {
	repo := copyRepo(t, "laravel")
	for name, content := range map[string]string{
		"package.json":      `{"private":true,"scripts":{"build":"vite build"},"devDependencies":{"vite":"^8.0.0"}}`,
		"package-lock.json": `{"name":"x","lockfileVersion":3,"packages":{"":{"devDependencies":{"vite":"^8.0.0"}}}}`,
	} {
		if err := os.WriteFile(filepath.Join(repo, name), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	plan := func(off ...state.Slug) (rpplan.BuildPlan, string) {
		r, _ := resolveFor(t, repo, state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion, DisabledDecisions: off})
		var p rpplan.BuildPlan
		if err := json.Unmarshal(r.plan, &p); err != nil {
			t.Fatal(err)
		}
		deploy, err := json.Marshal(p.Deploy.Inputs)
		if err != nil {
			t.Fatal(err)
		}
		return p, string(deploy)
	}

	p, deploy := plan()
	for _, gone := range []string{`"/app/node_modules"`, "/mise/installs", "prune:node"} {
		if strings.Contains(deploy, gone) {
			t.Errorf("the image still takes %s: %s", gone, deploy)
		}
	}
	steps := map[string]bool{}
	for _, s := range p.Steps {
		steps[s.Name] = true
	}
	if steps[runtimeAptStep] || p.Deploy.Base.Step != "install:composer" {
		t.Errorf("libatomic1 is still installed on %+v", p.Deploy.Base)
	}
	if !steps["install:node"] || !steps["build"] || steps["prune:node"] {
		t.Fatalf("steps %v", steps)
	}
	if _, _, err := rpbuildkit.ConvertPlanToLLB(&p, rpbuildkit.ConvertPlanOptions{BuildPlatform: specs.Platform{OS: "linux", Architecture: "amd64"}}); err != nil {
		t.Fatal(err)
	}

	if _, deploy = plan(presets.PhpNodeBuildOnlyDecision); !strings.Contains(deploy, `"/app/node_modules"`) || !strings.Contains(deploy, "/mise/installs") {
		t.Fatalf("the removed chip still applies: %s", deploy)
	}
}
