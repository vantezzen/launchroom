package build

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	rpcore "github.com/railwayapp/railpack/core"
	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func writeRepo(t *testing.T, files map[string]string) string {
	t.Helper()
	dir := t.TempDir()
	for name, content := range files {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return dir
}

// A package.json start script runs in bash, so the stop signal reaches the
// app. Only the container gets the setting, no build step.
func TestNodePlanRunsScriptsInBash(t *testing.T) {
	dir := writeRepo(t, map[string]string{
		"package.json": `{"name":"a","version":"1.0.0","scripts":{"start":"node server.js"}}`,
		"server.js":    "require('node:http').createServer().listen(3000)\n",
	})
	r, _ := resolveFor(t, dir, state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion})
	var plan rpplan.BuildPlan
	if err := json.Unmarshal(r.plan, &plan); err != nil {
		t.Fatal(err)
	}
	if plan.Deploy.StartCmd != "npm run start" || plan.Deploy.Variables[scriptShellVar] != "/bin/bash" {
		t.Fatalf("start %q variables %v", plan.Deploy.StartCmd, plan.Deploy.Variables)
	}
	for _, s := range plan.Steps {
		if _, ok := s.Variables[scriptShellVar]; ok {
			t.Errorf("build step %s has %s", s.Name, scriptShellVar)
		}
	}
}

func TestRunScriptsInBashKeepsOtherPlans(t *testing.T) {
	plan := func(provider string, packages, vars map[string]string) *railpackPlan {
		return &railpackPlan{
			result: &rpcore.BuildResult{Plan: &rpplan.BuildPlan{Deploy: rpplan.Deploy{Variables: vars}}},
			info:   presets.Info{Provider: provider, Packages: packages},
		}
	}
	own := plan("node", nil, map[string]string{"npm_config_script_shell": "/bin/sh"})
	runScriptsInBash(own)
	if v := own.result.Plan.Deploy.Variables; len(v) != 1 || v["npm_config_script_shell"] != "/bin/sh" {
		t.Errorf("the app's own script shell was changed: %v", v)
	}
	goApp := plan("golang", nil, nil)
	runScriptsInBash(goApp)
	if v := goApp.result.Plan.Deploy.Variables; len(v) != 0 {
		t.Errorf("an app without Node got %v", v)
	}
	mixed := plan("python", map[string]string{"node": "24.0.0"}, nil)
	runScriptsInBash(mixed)
	if v := mixed.result.Plan.Deploy.Variables; v[scriptShellVar] != "/bin/bash" {
		t.Errorf("an app with Node next to another language got %v", v)
	}
}

// Every start script Railpack ships ends in the PHP server itself.
func TestRailpackPhpStartScriptsExecTheServer(t *testing.T) {
	for name, dir := range map[string]string{
		"plain":   writeRepo(t, map[string]string{"index.php": "<?php echo 'hi';\n"}),
		"laravel": copyRepo(t, "laravel"),
		"symfony": writeRepo(t, map[string]string{
			"composer.json": `{"require":{"php":">=8.4","symfony/framework-bundle":"^7.0","symfony/runtime":"^7.0"}}`,
			"symfony.lock":  "{}",
		}),
	} {
		t.Run(name, func(t *testing.T) {
			r, _ := resolveFor(t, dir, state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion})
			sh := startScript(t, r.plan)
			if strings.Count(sh, "docker-php-entrypoint ") != 1 || !strings.Contains(sh, "\nexec docker-php-entrypoint --config /Caddyfile") {
				t.Fatalf("start script:\n%s", sh)
			}
			for _, w := range r.summary.Warnings {
				if w.Code == "php-start-not-adjusted" {
					t.Fatalf("Railpack's start script changed shape: %s", w.Message)
				}
			}
		})
	}
}
