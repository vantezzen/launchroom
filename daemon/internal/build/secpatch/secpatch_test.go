package secpatch

import (
	"encoding/json"
	"strings"
	"testing"
	"testing/fstest"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func npmPatch(name, version, fixed string) state.SecurityPatch {
	return state.SecurityPatch{Ecosystem: state.EcosystemNpm, Name: state.PatchName(name), Version: state.PatchVersion(version), Fixed: state.PatchVersion(fixed)}
}

func composerPatch(name, version, fixed string) state.SecurityPatch {
	return state.SecurityPatch{Ecosystem: state.EcosystemPackagist, Name: state.PatchName(name), Version: state.PatchVersion(version), Fixed: state.PatchVersion(fixed)}
}

// npm lockfile v3: nanoid 3.3.6 under postcss, nanoid 5.0.1 at the top
// (a direct dependency on another line), semver 7.5.2 already fixed.
const npmLockV3 = `{
  "name": "app",
  "lockfileVersion": 3,
  "requires": true,
  "packages": {
    "": {"name": "app", "dependencies": {"postcss": "^8.4.31", "nanoid": "^5.0.1", "express": "^4.18.0"}},
    "node_modules/postcss": {"version": "8.4.31"},
    "node_modules/postcss/node_modules/nanoid": {"version": "3.3.6"},
    "node_modules/nanoid": {"version": "5.0.1"},
    "node_modules/semver": {"version": "7.5.2"},
    "node_modules/express": {"version": "4.18.0"},
    "node_modules/local-thing": {"version": "1.0.0", "link": true}
  }
}`

const npmManifest = `{
  "name": "app",
  "version": "1.0.0",
  "scripts": {"start": "node index.js"},
  "dependencies": {"postcss": "^8.4.31", "nanoid": "^5.0.1", "express": "^4.18.0"}
}
`

func result(t *testing.T, rs []state.SecurityPatchResult, name, version string) state.SecurityPatchResult {
	t.Helper()
	for _, r := range rs {
		if string(r.Name) == name && string(r.Version) == version {
			return r
		}
	}
	t.Fatalf("no result for %s %s in %+v", name, version, rs)
	return state.SecurityPatchResult{}
}

func manifestOf(t *testing.T, p *Plan) map[string]any {
	t.Helper()
	if len(p.groups) != 1 {
		t.Fatalf("groups = %d, want 1", len(p.groups))
	}
	var m map[string]any
	if err := json.Unmarshal(p.groups[0].manifest, &m); err != nil {
		t.Fatal(err)
	}
	return m
}

func TestNpmOverridesNestedLine(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(npmManifest)}, "package-lock.json": {Data: []byte(npmLockV3)}}
	p := Prepare(fsys, Layout{Provider: "node", NodeManager: "npm", RepoDir: "web"}, []state.SecurityPatch{
		npmPatch("nanoid", "3.3.6", "3.3.8"),
		npmPatch("semver", "7.5.1", "7.5.2"),
		npmPatch("left-pad", "1.0.0", "1.0.1"),
	})
	m := manifestOf(t, p)
	ov := m["overrides"].(map[string]any)
	if ov["nanoid@^3.0.0"] != "^3.3.8" || len(ov) != 1 {
		t.Fatalf("overrides = %v", ov)
	}
	if m["dependencies"].(map[string]any)["nanoid"] != "^5.0.1" {
		t.Fatal("the direct dependency on another line must stay")
	}
	if !strings.HasPrefix(string(p.groups[0].manifest), "{\n  \"name\": \"app\",\n  \"version\"") {
		t.Fatalf("key order must stay:\n%s", p.groups[0].manifest)
	}
	skipped := p.Skipped()
	if r := result(t, skipped, "semver", "7.5.1"); r.Reason != state.SkipAlreadyFixed || r.Source != "web/package-lock.json" {
		t.Fatalf("semver = %+v", r)
	}
	if r := result(t, skipped, "left-pad", "1.0.0"); r.Reason != state.SkipNotFound {
		t.Fatalf("left-pad = %+v", r)
	}

	// Verification: the lockfile now has 3.3.8 for the 3.x line, 5.0.1 stays.
	ok := p.Results(map[string]Report{"npm nanoid": {Ecosystem: state.EcosystemNpm, Name: "nanoid", Lock: "updated", Versions: []string{"5.0.1", "3.3.8"}}})
	if r := result(t, ok, "nanoid", "3.3.6"); r.Status != state.PatchApplied || r.To != "3.3.8" || r.Source != "web/package-lock.json" {
		t.Fatalf("nanoid = %+v", r)
	}
	still := p.Results(map[string]Report{"npm nanoid": {Ecosystem: state.EcosystemNpm, Name: "nanoid", Lock: "updated", Versions: []string{"3.3.6", "3.3.8"}}})
	if r := result(t, still, "nanoid", "3.3.6"); r.Status != state.PatchSkipped || r.Reason != state.SkipNotVerified {
		t.Fatalf("an affected version left must be not_verified: %+v", r)
	}
	failed := p.Results(map[string]Report{"npm nanoid": {Ecosystem: state.EcosystemNpm, Name: "nanoid", Lock: "failed", Versions: []string{"3.3.6"}}})
	if r := result(t, failed, "nanoid", "3.3.6"); r.Reason != state.SkipResolutionFailed {
		t.Fatalf("failed = %+v", r)
	}
	broken := p.Results(map[string]Report{"npm nanoid": {Ecosystem: state.EcosystemNpm, Name: "nanoid", Lock: "install_failed", Versions: []string{"3.3.6"}}})
	if r := result(t, broken, "nanoid", "3.3.6"); r.Reason != state.SkipInstallFailed {
		t.Fatalf("install_failed = %+v", r)
	}
	if r := result(t, p.Results(nil), "nanoid", "3.3.6"); r.Reason != state.SkipNotVerified {
		t.Fatalf("no report = %+v", r)
	}
}

func TestNpmDirectDependencyOnTheLine(t *testing.T) {
	lock := `{"lockfileVersion": 3, "packages": {"": {}, "node_modules/nanoid": {"version": "3.3.6"}, "node_modules/x/node_modules/nanoid": {"version": "3.3.4"}}}`
	manifest := `{"name":"app","dependencies":{"nanoid":"^3.3.4"},"devDependencies":{"nanoid":"3.3.6"}}`
	p := Prepare(fstest.MapFS{"package.json": {Data: []byte(manifest)}, "package-lock.json": {Data: []byte(lock)}}, Layout{NodeManager: "npm"}, []state.SecurityPatch{
		npmPatch("nanoid", "3.3.6", "3.3.7"), npmPatch("nanoid", "3.3.4", "3.3.8"),
	})
	m := manifestOf(t, p)
	if m["overrides"].(map[string]any)["nanoid@^3.0.0"] != "$nanoid" {
		t.Fatalf("a direct dependency is referenced: %v", m["overrides"])
	}
	for _, d := range []string{"dependencies", "devDependencies"} {
		if got := m[d].(map[string]any)["nanoid"]; got != "^3.3.8" {
			t.Fatalf("%s nanoid = %v, want the highest fix ^3.3.8", d, got)
		}
	}
}

func TestNpmOwnOverrideAndAliases(t *testing.T) {
	lock := `{"lockfileVersion": 3, "packages": {"node_modules/nanoid": {"version": "3.3.6"}, "node_modules/qs": {"version": "6.5.2"}}}`
	manifest := `{"overrides":{"nanoid":"3.3.6"},"dependencies":{"qs":"npm:qs-fork@^6.5.2"}}`
	p := Prepare(fstest.MapFS{"package.json": {Data: []byte(manifest)}, "package-lock.json": {Data: []byte(lock)}}, Layout{NodeManager: "npm"}, []state.SecurityPatch{
		npmPatch("nanoid", "3.3.6", "3.3.8"), npmPatch("qs", "6.5.2", "6.5.3"),
	})
	if !p.Empty() {
		t.Fatal("nothing to patch")
	}
	for _, name := range []string{"nanoid", "qs"} {
		if r := result(t, p.Skipped(), name, map[string]string{"nanoid": "3.3.6", "qs": "6.5.2"}[name]); r.Reason != state.SkipOwnOverride {
			t.Fatalf("%s = %+v", name, r)
		}
	}
}

func TestNpmSkipReasons(t *testing.T) {
	patches := []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")}
	cases := map[string]struct {
		fs     fstest.MapFS
		layout Layout
		want   state.PatchSkipReason
	}{
		"no lockfile":      {fstest.MapFS{"package.json": {Data: []byte(`{}`)}}, Layout{NodeManager: "npm"}, state.SkipNoLockfile},
		"bun":              {fstest.MapFS{"package.json": {Data: []byte(`{}`)}, "bun.lock": {Data: []byte(`{}`)}}, Layout{}, state.SkipUnsupported},
		"lockfile v1":      {fstest.MapFS{"package.json": {Data: []byte(`{}`)}, "package-lock.json": {Data: []byte(`{"lockfileVersion":1,"dependencies":{}}`)}}, Layout{NodeManager: "npm"}, state.SkipUnsupported},
		"pnpm v5":          {fstest.MapFS{"package.json": {Data: []byte(`{}`)}, "pnpm-lock.yaml": {Data: []byte("lockfileVersion: 5.4\n")}}, Layout{NodeManager: "pnpm"}, state.SkipUnsupported},
		"own install":      {fstest.MapFS{}, Layout{OwnInstall: true}, state.SkipOwnInstall},
		"composer w/o php": {fstest.MapFS{"composer.lock": {Data: []byte(`{"packages":[]}`)}}, Layout{Provider: "node"}, state.SkipNotFound},
	}
	for name, c := range cases {
		ps := patches
		if name == "composer w/o php" {
			ps = []state.SecurityPatch{composerPatch("guzzlehttp/psr7", "2.4.4", "2.4.5")}
		}
		p := Prepare(c.fs, c.layout, ps)
		if !p.Empty() || len(p.Skipped()) != 1 || p.Skipped()[0].Reason != c.want {
			t.Errorf("%s: skipped = %+v, want %s", name, p.Skipped(), c.want)
		}
	}
}

const pnpmLock9 = `lockfileVersion: '9.0'

settings:
  autoInstallPeers: true

importers:

  .:
    dependencies:
      postcss:
        specifier: ^8.4.31
        version: 8.4.31

packages:

  nanoid@3.3.6:
    resolution: {integrity: sha512-x}
    engines: {node: ^10 || ^12 || ^13.7 || ^14 || >=15.0.1}
    hasBin: true

  nanoid@5.0.9:
    resolution: {integrity: sha512-y}

  '@babel/core@7.24.0':
    resolution: {integrity: sha512-z}

  postcss@8.4.31:
    resolution: {integrity: sha512-w}

snapshots:

  nanoid@3.3.6: {}
`

func TestPnpmOverrides(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(`{"name":"app","pnpm":{"onlyBuiltDependencies":["esbuild"]}}`)}, "pnpm-lock.yaml": {Data: []byte(pnpmLock9)}}
	p := Prepare(fsys, Layout{NodeManager: "pnpm"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8"), npmPatch("@babel/core", "7.24.0", "7.26.10")})
	m := manifestOf(t, p)
	pn := m["pnpm"].(map[string]any)
	ov := pn["overrides"].(map[string]any)
	if ov["nanoid@^3.0.0"] != "^3.3.8" || ov["@babel/core@^7.0.0"] != "^7.26.10" {
		t.Fatalf("pnpm.overrides = %v", ov)
	}
	if pn["onlyBuiltDependencies"] == nil {
		t.Fatal("other pnpm settings must stay")
	}
	if p.groups[0].kind != lockPnpm || p.groups[0].lockfile != "pnpm-lock.yaml" {
		t.Fatalf("group = %+v", p.groups[0])
	}
	// pnpm 10 overrides in pnpm-workspace.yaml: the app's own.
	fsys["pnpm-workspace.yaml"] = &fstest.MapFile{Data: []byte("packages:\n  - 'apps/*'\noverrides:\n  foo: 1.0.0\n")}
	p = Prepare(fsys, Layout{NodeManager: "pnpm"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")})
	if !p.Empty() || p.Skipped()[0].Reason != state.SkipOwnOverride {
		t.Fatalf("workspace overrides = %+v", p.Skipped())
	}
}

const yarn1Lock = `# THIS IS AN AUTOGENERATED FILE. DO NOT EDIT THIS FILE DIRECTLY.
# yarn lockfile v1


"@babel/code-frame@^7.0.0":
  version "7.22.13"
  resolved "https://registry.yarnpkg.com/@babel/code-frame/-/code-frame-7.22.13.tgz"

nanoid@^3.3.4, nanoid@^3.3.6:
  version "3.3.6"
  resolved "https://registry.yarnpkg.com/nanoid/-/nanoid-3.3.6.tgz"

qs@6.5.2:
  version "6.5.2"

qs@^6.11.0:
  version "6.11.0"
`

func TestYarn1Resolutions(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(`{"name":"app"}`)}, "yarn.lock": {Data: []byte(yarn1Lock)}}
	p := Prepare(fsys, Layout{NodeManager: "yarn1"}, []state.SecurityPatch{
		npmPatch("nanoid", "3.3.6", "3.3.8"), npmPatch("qs", "6.5.2", "6.5.3"), npmPatch("@babel/code-frame", "7.22.13", "7.26.2"),
	})
	m := manifestOf(t, p)
	res := m["resolutions"].(map[string]any)
	// qs 6.5.2 and 6.11.0 share the major: one resolution moves both to ^6.5.3.
	if res["**/nanoid"] != "^3.3.8" || res["**/@babel/code-frame"] != "^7.26.2" || res["**/qs"] != "^6.5.3" {
		t.Fatalf("resolutions = %v", res)
	}
}

func TestYarn1SeveralLines(t *testing.T) {
	lock := "nanoid@^3.3.6:\n  version \"3.3.6\"\n\nnanoid@^5.0.0:\n  version \"5.0.1\"\n"
	p := Prepare(fstest.MapFS{"package.json": {Data: []byte(`{}`)}, "yarn.lock": {Data: []byte(lock)}}, Layout{NodeManager: "yarn1"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")})
	if !p.Empty() || p.Skipped()[0].Reason != state.SkipSeveralLines {
		t.Fatalf("skipped = %+v", p.Skipped())
	}
}

const berryLock = `# This file is generated by running "yarn install" inside your project.

__metadata:
  version: 8
  cacheKey: 10c0

"app@workspace:.":
  version: 0.0.0-use.local
  resolution: "app@workspace:."

"nanoid@npm:^3.3.4, nanoid@npm:^3.3.6":
  version: 3.3.6
  resolution: "nanoid@npm:3.3.6"

"nanoid@npm:^5.0.0":
  version: 5.0.9
  resolution: "nanoid@npm:5.0.9"

"left-pad@patch:left-pad@npm%3A1.3.0#~/.yarn/patches/left-pad.patch":
  version: 1.3.0
`

func TestBerryResolutions(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(`{"name":"app","packageManager":"yarn@4.5.0"}`)}, "yarn.lock": {Data: []byte(berryLock)}}
	p := Prepare(fsys, Layout{}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8"), npmPatch("left-pad", "1.3.0", "1.3.1")})
	if p.groups[0].kind != lockBerry {
		t.Fatalf("kind = %s", p.groups[0].kind)
	}
	res := manifestOf(t, p)["resolutions"].(map[string]any)
	if res["nanoid@npm:^3.3.4"] != "npm:^3.3.8" || res["nanoid@npm:^3.3.6"] != "npm:^3.3.8" || len(res) != 2 {
		t.Fatalf("resolutions = %v", res)
	}
	if r := result(t, p.Skipped(), "left-pad", "1.3.0"); r.Reason != state.SkipOwnOverride {
		t.Fatalf("a patched package is the app's own: %+v", r)
	}
}

const composerLock = `{
  "packages": [
    {"name": "guzzlehttp/psr7", "version": "2.4.4"},
    {"name": "laravel/framework", "version": "v11.9.2"},
    {"name": "symfony/http-foundation", "version": "v7.1.0"}
  ],
  "packages-dev": [
    {"name": "phpunit/phpunit", "version": "11.0.0"}
  ]
}`

func TestComposerUpdate(t *testing.T) {
	fsys := fstest.MapFS{"composer.json": {Data: []byte(`{}`)}, "composer.lock": {Data: []byte(composerLock)}}
	p := Prepare(fsys, Layout{Provider: "php"}, []state.SecurityPatch{
		composerPatch("laravel/framework", "v11.9.2", "11.31.0"),
		composerPatch("guzzlehttp/psr7", "2.4.4", "2.4.5"),
		composerPatch("symfony/http-foundation", "7.0.3", "7.0.7"),
	})
	if len(p.groups) != 1 {
		t.Fatalf("groups = %+v", p.groups)
	}
	args := strings.Join(p.groups[0].composerArgs, " ")
	if args != "guzzlehttp/psr7 laravel/framework --with-dependencies --with=laravel/framework:^11.31.0 --with=guzzlehttp/psr7:^2.4.5" {
		t.Fatalf("args = %s", args)
	}
	if r := result(t, p.Skipped(), "symfony/http-foundation", "7.0.3"); r.Reason != state.SkipAlreadyFixed {
		t.Fatalf("symfony = %+v", r)
	}
	script := p.groups[0].prepareScript()
	if !strings.Contains(script, "COMPOSER_NO_BLOCKING=1 composer update "+args+" --no-install --no-scripts") {
		t.Fatalf("prepare script:\n%s", script)
	}
	rs := p.Results(map[string]Report{
		"packagist laravel/framework": {Lock: "updated", Versions: []string{"v11.44.0"}},
		"packagist guzzlehttp/psr7":   {Lock: "updated", Versions: []string{"2.4.4"}},
	})
	if r := result(t, rs, "laravel/framework", "v11.9.2"); r.Status != state.PatchApplied || r.To != "v11.44.0" {
		t.Fatalf("laravel = %+v", r)
	}
	if r := result(t, rs, "guzzlehttp/psr7", "2.4.4"); r.Reason != state.SkipNotVerified {
		t.Fatalf("psr7 = %+v", r)
	}
	failed := p.Results(map[string]Report{"packagist laravel/framework": {Lock: "failed"}})
	if r := result(t, failed, "laravel/framework", "v11.9.2"); r.Reason != state.SkipResolutionFailed {
		t.Fatalf("a constraint that forbids the fix: %+v", r)
	}
}

func railpackNodePlan() *rpplan.BuildPlan {
	return &rpplan.BuildPlan{Steps: []rpplan.Step{
		{Name: "packages:mise"},
		{Name: "install", Commands: []rpplan.Command{rpplan.NewCopyCommand("package.json"), rpplan.NewCopyCommand("package-lock.json"), rpplan.NewExecCommand("npm install")}},
		{Name: "build", Commands: []rpplan.Command{rpplan.NewExecCommand("npm run build")}},
	}}
}

func TestApplyAddsStepsAroundTheInstall(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(npmManifest)}, "package-lock.json": {Data: []byte(npmLockV3)}}
	p := Prepare(fsys, Layout{NodeManager: "npm"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")})
	bp := railpackNodePlan()
	p.Apply(bp, "dpl_01JABC")
	install := bp.Steps[1]
	var execs []string
	for _, c := range install.Commands {
		if ex, ok := c.(rpplan.ExecCommand); ok {
			execs = append(execs, ex.Cmd+" ["+ex.CustomName+"]")
		}
	}
	want := []string{
		"sh /opt/launchroom/security/npm/prepare.sh [Apply security updates]",
		"sh /opt/launchroom/security/npm/install.sh [npm install]",
		"node /opt/launchroom/security/npm/check.mjs [Check security updates]",
	}
	if strings.Join(execs, "\n") != strings.Join(want, "\n") {
		t.Fatalf("install commands:\n%s", strings.Join(execs, "\n"))
	}
	if _, ok := install.Commands[0].(rpplan.CopyCommand); !ok {
		t.Fatal("Railpack's copies stay first")
	}
	for _, f := range []string{"prepare.sh", "install.sh", "check.mjs", "check.json", "package.json.patched"} {
		if install.Assets[assetPrefix+"/opt/launchroom/security/npm/"+f] == "" {
			t.Errorf("asset %s missing", f)
		}
	}
	if s := install.Assets[assetPrefix+"/opt/launchroom/security/npm/install.sh"]; !strings.Contains(s, "\nnpm install\nrc=$?") || !strings.Contains(s, "install_failed") {
		t.Fatalf("install.sh:\n%s", s)
	}
	if s := install.Assets[assetPrefix+"/opt/launchroom/security/npm/prepare.sh"]; !strings.Contains(s, "npm install --package-lock-only --ignore-scripts") || !strings.Contains(s, "cp \"$d/lock.orig\" package-lock.json") {
		t.Fatalf("prepare.sh:\n%s", s)
	}
	last := bp.Steps[2].Commands[len(bp.Steps[2].Commands)-1].(rpplan.ExecCommand)
	if !strings.Contains(last.Cmd, "cat /app/.launchroom-security-*.txt") || !strings.Contains(last.Cmd, "# dpl_01JABC") || strings.Count(last.Cmd, "'") != 2 {
		t.Fatalf("report command = %q", last.Cmd)
	}
}

func TestApplyWithoutInstallStepSkips(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(npmManifest)}, "package-lock.json": {Data: []byte(npmLockV3)}}
	p := Prepare(fsys, Layout{NodeManager: "npm"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")})
	bp := &rpplan.BuildPlan{Steps: []rpplan.Step{{Name: "install", Commands: []rpplan.Command{rpplan.NewExecCommand("npm install && echo 'x'")}}}}
	p.Apply(bp, "dpl_x")
	if !p.Empty() || p.Skipped()[0].Reason != state.SkipUnsupported {
		t.Fatalf("an install command launchroom doesn't know stays alone: %+v", p.Skipped())
	}
}

func TestParseReport(t *testing.T) {
	r, ok := ParseReport(`launchroom-security {"ecosystem":"npm","name":"nanoid","lock":"updated","versions":["3.3.8","not a version","5.0.9"]}`)
	if !ok || len(r.Versions) != 2 {
		t.Fatalf("report = %+v %v", r, ok)
	}
	for _, bad := range []string{
		`launchroom-security {"ecosystem":"deb","name":"x","lock":"updated","versions":[]}`,
		`launchroom-security {"ecosystem":"npm","name":"../x","lock":"updated","versions":[]}`,
		`launchroom-security {"ecosystem":"npm","name":"x","lock":"maybe","versions":[]}`,
		`launchroom-security not json`,
		`other line`,
	} {
		if _, ok := ParseReport(bad); ok {
			t.Errorf("accepted %s", bad)
		}
	}
}

type lines []string

func (l *lines) Line(_ string, _ state.LogStream, text string) { *l = append(*l, text) }

func TestCaptureTurnsReportsIntoSentences(t *testing.T) {
	fsys := fstest.MapFS{"package.json": {Data: []byte(npmManifest)}, "package-lock.json": {Data: []byte(npmLockV3)}}
	p := Prepare(fsys, Layout{NodeManager: "npm"}, []state.SecurityPatch{npmPatch("nanoid", "3.3.6", "3.3.8")})
	var out lines
	c := NewCapture(&out, p)
	c.Line("install", state.StreamStdout, "added 12 packages")
	report := `launchroom-security {"ecosystem":"npm","name":"nanoid","lock":"updated","versions":["3.3.8","5.0.1"]}`
	c.Line("install", state.StreamStdout, report)
	c.Line("build", state.StreamStdout, report)
	if len(out) != 2 || out[1] != "Security update: package-lock.json wants nanoid 3.3.6; this build uses 3.3.8 instead. Update your lockfile next time you work on this project." {
		t.Fatalf("log = %q", out)
	}
	if r := c.Results(); len(r) != 1 || r[0].Status != state.PatchApplied {
		t.Fatalf("results = %+v", r)
	}
}

func TestLineRanges(t *testing.T) {
	for line, want := range map[string]string{"3": "^3.0.0", "0.4": "~0.4.0", "12": "^12.0.0"} {
		if got := lineRange(line); got != want {
			t.Errorf("lineRange(%s) = %s", line, got)
		}
	}
	if fixedRange("v11.31.0") != "^11.31.0" {
		t.Fatal(fixedRange("v11.31.0"))
	}
}
