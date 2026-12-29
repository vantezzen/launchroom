package build

import (
	"os"
	"path/filepath"
	"slices"
	"testing"

	rpplan "github.com/railwayapp/railpack/core/plan"
)

func miseDeployPlan() *rpplan.BuildPlan {
	p := nodePlan("libatomic1")
	p.Deploy.StartCmd = "npm run start"
	p.Deploy.Inputs = slices.Insert(p.Deploy.Inputs, 0, rpplan.NewStepLayer("packages:mise", rpplan.Filter{Include: slices.Clone(miseLayer)}))
	return p
}

func TestSlimNodeRuntime(t *testing.T) {
	p := miseDeployPlan()
	slimNodeRuntime(p, map[string]string{"node": "24.24.0"}, t.TempDir())
	l := p.Deploy.Inputs[0]
	if !slices.Equal(l.Include, []string{"/mise/installs/node/24.24.0"}) || !slices.Equal(l.Exclude, []string{"include"}) {
		t.Fatalf("layer = %+v", l)
	}
	if !slices.Equal(p.Deploy.Paths, []string{"/app/node_modules/.bin", "/mise/installs/node/24.24.0/bin"}) {
		t.Fatalf("paths = %v", p.Deploy.Paths)
	}
}

// Apps with other tools, or that may call mise themselves, keep it.
func TestSlimNodeRuntimeKeepsMise(t *testing.T) {
	withFile := t.TempDir()
	if err := os.WriteFile(filepath.Join(withFile, ".tool-versions"), []byte("nodejs 24\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	start := miseDeployPlan()
	start.Deploy.StartCmd = "mise run start"
	for name, c := range map[string]struct {
		plan     *rpplan.BuildPlan
		packages map[string]string
		dir      string
	}{
		"pnpm":          {miseDeployPlan(), map[string]string{"node": "24.24.0", "pnpm": "10.1.0"}, ""},
		"no node":       {miseDeployPlan(), map[string]string{"bun": "1.3.0"}, ""},
		"loose version": {miseDeployPlan(), map[string]string{"node": "24"}, ""},
		"mise files":    {miseDeployPlan(), map[string]string{"node": "24.24.0"}, withFile},
		"mise command":  {start, map[string]string{"node": "24.24.0"}, ""},
	} {
		dir := c.dir
		if dir == "" {
			dir = t.TempDir()
		}
		slimNodeRuntime(c.plan, c.packages, dir)
		if !slices.Equal(c.plan.Deploy.Inputs[0].Include, miseLayer) || len(c.plan.Deploy.Paths) != 0 {
			t.Errorf("%s: the plan changed: %+v", name, c.plan.Deploy)
		}
	}
}

// The files a preset needs come before the app's code and start from the
// build image, so a push doesn't write them again.
func TestBuildFilesStayCached(t *testing.T) {
	p := nodePlan("libatomic1")
	p.Steps[1].Inputs = append(p.Steps[1].Inputs, rpplan.NewLocalLayer())
	if err := addBuildFiles(p, map[string]string{"/opt/launchroom/x/b/c.js": "c", "/opt/launchroom/x/a.js": "a", "/etc/lr.conf": "e"}); err != nil {
		t.Fatal(err)
	}
	files, build := p.Steps[1], p.Steps[2]
	if files.Name != buildFilesStep || len(files.Commands) != 3 || files.Inputs[0].Image == "" || len(files.Secrets) != 0 {
		t.Fatalf("files step = %+v", files)
	}
	if len(build.Inputs) != 3 || build.Inputs[1].Step != buildFilesStep || !build.Inputs[2].Local ||
		!slices.Equal(build.Inputs[1].Include, []string{"/etc/lr.conf", "/opt/launchroom/x"}) {
		t.Fatalf("build inputs = %+v", build.Inputs)
	}
	for _, path := range []string{"relative.js", "/opt/../etc/x"} {
		if err := addBuildFiles(nodePlan("libatomic1"), map[string]string{path: "x"}); err == nil {
			t.Errorf("%s accepted", path)
		}
	}
}
