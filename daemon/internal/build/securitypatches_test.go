package build

import (
	"errors"
	"testing"
	"testing/fstest"

	rpcore "github.com/railwayapp/railpack/core"
	"github.com/railwayapp/railpack/core/resolver"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func planWith(pkgs map[string][2]string) *railpackPlan {
	res := &rpcore.BuildResult{ResolvedPackages: map[string]*resolver.ResolvedPackage{}}
	for name, vs := range pkgs {
		v := vs[0]
		res.ResolvedPackages[name] = &resolver.ResolvedPackage{Name: name, ResolvedVersion: &v, Source: vs[1]}
	}
	return &railpackPlan{result: res}
}

func runtimePatch(eco state.PackageEcosystem, name, version, fixed string) state.SecurityPatch {
	return state.SecurityPatch{Ecosystem: eco, Name: state.PatchName(name), Version: state.PatchVersion(version), Fixed: state.PatchVersion(fixed)}
}

func withReleases(t *testing.T, f func(tool, line string) ([]string, error)) {
	t.Helper()
	old := runtimeReleases
	runtimeReleases = f
	t.Cleanup(func() { runtimeReleases = old })
}

func TestRuntimePatchMovesToNewestOfTheLine(t *testing.T) {
	withReleases(t, func(tool, line string) ([]string, error) {
		if tool != "node" || line != "22.11" {
			t.Fatalf("listed %s %s", tool, line)
		}
		return []string{"22.11.0", "22.11.1", "22.11.4", "22.11.5-rc.1", "22.12.0"}, nil
	})
	fsys := fstest.MapFS{".nvmrc": {Data: []byte("22.11.0\n")}}
	rp := planWith(map[string][2]string{"node": {"22.11.0", ".nvmrc"}})
	plan := planRuntimePatches(rp, []state.SecurityPatch{
		runtimePatch(state.EcosystemBinary, "node", "22.11.0", "22.11.1"),
		runtimePatch(state.EcosystemNpm, "nanoid", "3.3.6", "3.3.8"),
	}, nil, fsys, "web")
	if plan.env["RAILPACK_NODE_VERSION"] != "22.11.4" {
		t.Fatalf("env = %v, want the newest stable 22.11 release", plan.env)
	}
	r := plan.results["binary node 22.11.0"]
	if r.Status != state.PatchApplied || r.To != "22.11.4" || r.Source != "web/.nvmrc" || len(plan.results) != 1 {
		t.Fatalf("results = %+v", plan.results)
	}
	// The new plan installs it: applied; one that didn't move: not verified.
	plan.confirm(planWith(map[string][2]string{"node": {"22.11.4", "RAILPACK_NODE_VERSION"}}))
	if plan.results["binary node 22.11.0"].Status != state.PatchApplied {
		t.Fatal("confirmed")
	}
	plan.confirm(planWith(map[string][2]string{"node": {"22.11.0", ".nvmrc"}}))
	if r := plan.results["binary node 22.11.0"]; r.Status != state.PatchSkipped || r.Reason != state.SkipNotVerified {
		t.Fatalf("unmoved = %+v", r)
	}
}

func TestRuntimePatchSkips(t *testing.T) {
	withReleases(t, func(string, string) ([]string, error) { return []string{"3.12.3"}, nil })
	cases := []struct {
		name    string
		rp      *railpackPlan
		patch   state.SecurityPatch
		userEnv map[string]string
		want    state.PatchSkipReason
	}{
		{"not installed", planWith(nil), runtimePatch(state.EcosystemBinary, "python", "3.12.3", "3.12.4"), nil, state.SkipNotFound},
		{"other line", planWith(map[string][2]string{"python": {"3.13.1", "railpack default"}}), runtimePatch(state.EcosystemBinary, "python", "3.12.3", "3.12.4"), nil, state.SkipNotFound},
		{"already fixed", planWith(map[string][2]string{"python": {"3.12.8", "railpack default"}}), runtimePatch(state.EcosystemBinary, "python", "3.12.3", "3.12.4"), nil, state.SkipAlreadyFixed},
		{"set in launchroom", planWith(map[string][2]string{"python": {"3.12.3", "RAILPACK_PYTHON_VERSION"}}), runtimePatch(state.EcosystemBinary, "python", "3.12.3", "3.12.4"), map[string]string{"RAILPACK_PYTHON_VERSION": "3.12.3"}, state.SkipSetInLaunchroom},
		{"no release yet", planWith(map[string][2]string{"python": {"3.12.3", ".python-version"}}), runtimePatch(state.EcosystemBinary, "python", "3.12.3", "3.12.4"), nil, state.SkipNoRelease},
	}
	for _, c := range cases {
		plan := planRuntimePatches(c.rp, []state.SecurityPatch{c.patch}, c.userEnv, fstest.MapFS{}, "")
		r := plan.results[string(c.patch.Ecosystem)+" "+string(c.patch.Name)+" "+string(c.patch.Version)]
		if r.Status != state.PatchSkipped || r.Reason != c.want || len(plan.env) != 0 {
			t.Errorf("%s: %+v env=%v", c.name, r, plan.env)
		}
	}
	withReleases(t, func(string, string) ([]string, error) { return nil, errors.New("offline") })
	plan := planRuntimePatches(planWith(map[string][2]string{"go": {"1.22.3", "go.mod"}}), []state.SecurityPatch{runtimePatch(state.EcosystemGo, "stdlib", "go1.22.3", "go1.22.5")}, nil, fstest.MapFS{"go.mod": {Data: []byte("go 1.22.3\n")}}, "")
	if r := plan.results["go stdlib go1.22.3"]; r.Reason != state.SkipNoRelease || r.Source != "go.mod" {
		t.Fatalf("go = %+v", r)
	}
}

func TestGoStdlibUsesBareVersion(t *testing.T) {
	withReleases(t, func(tool, line string) ([]string, error) { return []string{"1.22.3", "1.22.5", "1.22.6"}, nil })
	plan := planRuntimePatches(planWith(map[string][2]string{"go": {"1.22.3", "go.mod"}}), []state.SecurityPatch{runtimePatch(state.EcosystemGo, "stdlib", "go1.22.3", "go1.22.5")}, nil, fstest.MapFS{}, "")
	if plan.env["RAILPACK_GO_VERSION"] != "1.22.6" || plan.results["go stdlib go1.22.3"].To != "1.22.6" {
		t.Fatalf("plan = %+v", plan)
	}
}

func TestPinFile(t *testing.T) {
	node := runtimeTools["binary node"]
	fsys := fstest.MapFS{".node-version": {Data: []byte("22")}}
	for source, want := range map[string]string{
		"package.json > engines > node": "app/package.json",
		"railpack default":              "",
		"RAILPACK_NODE_VERSION":         "",
		"idiomatic version file":        "app/.node-version",
	} {
		if got := pinFile(node, source, fsys, "app"); got != want {
			t.Errorf("pinFile(%q) = %q, want %q", source, got, want)
		}
	}
}

func TestOrderPatchResults(t *testing.T) {
	a := runtimePatch(state.EcosystemNpm, "a", "1.0.0", "1.0.1")
	b := runtimePatch(state.EcosystemNpm, "b", "1.0.0", "1.0.1")
	got := orderPatchResults([]state.SecurityPatch{b, a},
		[]state.SecurityPatchResult{patchResult(a, state.PatchSkipped, state.SkipNotVerified), patchResult(b, state.PatchSkipped, state.SkipNotFound)},
		[]state.SecurityPatchResult{{Ecosystem: a.Ecosystem, Name: a.Name, Version: a.Version, Fixed: a.Fixed, Status: state.PatchApplied, To: "1.0.2"}},
	)
	if len(got) != 2 || got[0].Name != "b" || got[1].Status != state.PatchApplied {
		t.Fatalf("got %+v", got)
	}
}

func TestOwnInstall(t *testing.T) {
	if ownInstall(state.BuilderSpec{}) || !ownInstall(state.BuilderSpec{InstallCommand: "npm ci --legacy-peer-deps"}) || !ownInstall(state.BuilderSpec{RailpackEnv: map[state.RailpackEnvName]string{"RAILPACK_INSTALL_CMD": "x"}}) {
		t.Fatal("ownInstall")
	}
}
