package build

import (
	"encoding/json"
	"slices"
	"strings"
	"testing"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/buildkitd"
	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func planStep(t *testing.T, p *rpplan.BuildPlan, name string) rpplan.Step {
	t.Helper()
	for _, s := range p.Steps {
		if s.Name == name {
			return s
		}
	}
	t.Fatalf("no step %s in the plan", name)
	return rpplan.Step{}
}

// The assets are built before the server is compiled, in a step of their
// own, and only public/ leaves it (D174).
func TestRailpackPlansCompiledLaravel(t *testing.T) {
	for _, tc := range []struct{ name, provider, toolchain, start, compile string }{
		{"laravel-rust", "rust", "rust", "./bin/guestbook", "cargo build --release"},
		{"laravel-go", "golang", "go", "./out", "go build"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			r, sink := resolveFor(t, copyRepo(t, tc.name), state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion})
			if r.summary.Framework != state.Ident(tc.name) || r.summary.Provider != state.Ident(tc.provider) || *r.summary.Port != 8080 || r.summary.StartCommand != tc.start {
				t.Fatalf("summary %+v\n%s", r.summary, strings.Join(sink.lines, "\n"))
			}
			if slices.ContainsFunc(r.summary.Warnings, func(w state.BuildWarning) bool { return w.Code == "preset-not-applied" }) {
				t.Fatalf("warnings %+v", r.summary.Warnings)
			}
			versions := map[state.Ident]string{}
			for _, p := range r.summary.Packages {
				versions[p.Name] = p.Version
			}
			if !strings.HasPrefix(versions["node"], "24.") || versions[state.Ident(tc.toolchain)] == "" {
				t.Fatalf("packages %v", versions)
			}
			var plan rpplan.BuildPlan
			if err := json.Unmarshal(r.plan, &plan); err != nil {
				t.Fatal(err)
			}
			front := planStep(t, &plan, frontendStep)
			if got := stepCommands(&plan, frontendStep); got != "npm ci --include=dev && npm run build && mkdir -p public" {
				t.Fatalf("frontend commands %q", got)
			}
			if !slices.Equal(front.Caches, []string{"npm-install"}) || plan.Caches["npm-install"].Directory != "/root/.npm" {
				t.Fatalf("frontend caches %v %+v", front.Caches, plan.Caches)
			}
			build := planStep(t, &plan, "build")
			if last := build.Inputs[len(build.Inputs)-1]; last.Step != frontendStep || !slices.Equal(last.Include, []string{"public"}) {
				t.Fatalf("build inputs %+v", build.Inputs)
			}
			if !strings.Contains(stepCommands(&plan, "build"), tc.compile) {
				t.Fatalf("build commands %q", stepCommands(&plan, "build"))
			}
			for _, l := range plan.Deploy.Inputs {
				if l.Step != "build" && l.Step != appFilesStep && l.Step != "packages:apt:runtime" && l.Image == "" {
					t.Fatalf("the image takes files from %q: %+v", l.Step, plan.Deploy.Inputs)
				}
			}
			if slices.Contains(plan.Secrets, presets.RailpackPackages) {
				t.Fatalf("plan secrets %v", plan.Secrets)
			}
			if tc.provider != "rust" {
				return
			}
			if strings.Contains(stepCommands(&plan, "install"), "cargo build") || !strings.HasPrefix(stepCommands(&plan, "build"), "find . ") {
				t.Fatalf("install %q build %q", stepCommands(&plan, "install"), stepCommands(&plan, "build"))
			}
			for _, cache := range []string{"cargo_registry", "cargo_git", "cargo_target"} {
				if !slices.Contains(build.Caches, cache) {
					t.Fatalf("build caches %v lack %s", build.Caches, cache)
				}
			}
		})
	}
}

// The user's own package list and install command survive the preset.
func TestCompiledLaravelKeepsOwnSettings(t *testing.T) {
	r, _ := resolveFor(t, copyRepo(t, "laravel-rust"), state.BuilderSpec{
		Kind: state.BuilderAuto, RailpackVersion: RailpackVersion, InstallCommand: "cargo fetch",
		RailpackEnv: map[state.RailpackEnvName]string{"RAILPACK_PACKAGES": "node@22"},
	})
	var plan rpplan.BuildPlan
	if err := json.Unmarshal(r.plan, &plan); err != nil {
		t.Fatal(err)
	}
	if got := stepCommands(&plan, "install"); !strings.Contains(got, "cargo fetch") {
		t.Fatalf("install %q", got)
	}
	for _, p := range r.summary.Packages {
		if p.Name == "node" && !strings.HasPrefix(p.Version, "22.") {
			t.Fatalf("node %s", p.Version)
		}
	}
}

func TestLimitCargoBuild(t *testing.T) {
	p := rpplan.NewBuildPlan()
	p.Steps = []rpplan.Step{{Name: "install"}, {Name: "build"}}
	small := buildkitd.Resources{Small: true, Workers: 1}
	limitCargoBuild(p, small, map[string]secret.Secret{"CARGO_BUILD_JOBS": "3"})
	if p.Steps[1].Variables != nil {
		t.Fatal("the user's own value wins")
	}
	limitCargoBuild(p, buildkitd.Resources{Workers: 4}, nil)
	if p.Steps[1].Variables != nil {
		t.Fatal("no limit on a large server")
	}
	limitCargoBuild(p, small, nil)
	if p.Steps[1].Variables["CARGO_BUILD_JOBS"] != "1" || p.Steps[0].Variables != nil {
		t.Fatalf("steps %+v", p.Steps)
	}
}
