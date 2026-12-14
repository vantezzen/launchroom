package build

import (
	"io/fs"
	"maps"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"

	rpmise "github.com/railwayapp/railpack/core/mise"

	"github.com/vantezzen/launchroom/daemon/internal/build/secpatch"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Security patches of runtimes (D140, docs/04 §15): Railpack resolves the
// runtime's version (a pin in .nvmrc, package.json engines, go.mod, … or
// its default) and prefers releases older than 14 days. When the service's
// live image runs a runtime with a fix in a newer patch release of the
// same major.minor and this build would install an affected one, the build
// plans again with the newest release of that line, set through Railpack's
// own version variable.

// runtimeTool is Railpack's package name and version variable of a runtime.
type runtimeTool struct {
	pkg, env, label string
	// pins are the files that may pin the version, in Railpack's order.
	pins []string
}

var runtimeTools = map[string]runtimeTool{
	"binary node":   {pkg: "node", env: "RAILPACK_NODE_VERSION", label: "Node.js", pins: []string{".nvmrc", ".node-version", ".tool-versions", "mise.toml", ".mise.toml", "package.json"}},
	"binary python": {pkg: "python", env: "RAILPACK_PYTHON_VERSION", label: "Python", pins: []string{".python-version", "runtime.txt", ".tool-versions", "mise.toml", ".mise.toml", "pyproject.toml"}},
	"binary ruby":   {pkg: "ruby", env: "RAILPACK_RUBY_VERSION", label: "Ruby", pins: []string{".ruby-version", ".tool-versions", "mise.toml", ".mise.toml", "Gemfile"}},
	"go stdlib":     {pkg: "go", env: "RAILPACK_GO_VERSION", label: "Go", pins: []string{"go.mod", ".tool-versions", "mise.toml", ".mise.toml"}},
}

// runtimeReleases lists the releases mise knows of a tool's line (all of
// them: Railpack's minimum release age doesn't apply to a listing).
var runtimeReleases = func(tool, line string) ([]string, error) {
	railpackMu.Lock()
	defer railpackMu.Unlock()
	m, err := rpmise.New(rpmise.InstallDir)
	if err != nil {
		return nil, err
	}
	return m.GetAllVersions(tool, line)
}

func patchResult(sp state.SecurityPatch, status state.PatchStatus, reason state.PatchSkipReason) state.SecurityPatchResult {
	return state.SecurityPatchResult{Ecosystem: sp.Ecosystem, Name: sp.Name, Version: sp.Version, Fixed: sp.Fixed, Status: status, Reason: reason}
}

// skipAllPatches: a build that can't patch anything (Dockerfile builds).
func skipAllPatches(patches []state.SecurityPatch, reason state.PatchSkipReason, sink LogSink) []state.SecurityPatchResult {
	out := make([]state.SecurityPatchResult, 0, len(patches))
	for _, sp := range patches {
		r := patchResult(sp, state.PatchSkipped, reason)
		out = append(out, r)
		sink.Line("plan", state.StreamStdout, secpatch.Describe(r))
	}
	return out
}

// pinFile is the repository file that pins a runtime's version, from
// Railpack's source ("package.json > engines > node", ".nvmrc", …); ""
// when nothing does (Railpack's default).
func pinFile(t runtimeTool, source string, fsys fs.FS, repoDir string) string {
	exists := func(name string) bool {
		fi, err := fs.Stat(fsys, name)
		return err == nil && fi.Mode().IsRegular()
	}
	file := ""
	switch {
	case strings.Contains(strings.ToLower(source), "default"), strings.HasPrefix(source, "RAILPACK_"):
	case strings.HasPrefix(source, "package.json"):
		file = "package.json"
	case slices.Contains(t.pins, source) && exists(source):
		file = source
	default:
		for _, p := range t.pins {
			if p != "package.json" && exists(p) {
				file = p
				break
			}
		}
	}
	if file == "" {
		return ""
	}
	if repoDir != "" && repoDir != "." {
		file = path.Join(repoDir, file)
	}
	if state.RelPath(file).Validate() != nil {
		return ""
	}
	return file
}

// newestOnLine is the newest stable release of a line at or above fixed.
func newestOnLine(versions []string, line string, fixed state.PatchVersion) state.PatchVersion {
	var best state.PatchVersion
	for _, v := range versions {
		pv := state.PatchVersion(strings.TrimSpace(v))
		if pv.Validate() != nil || strings.Contains(string(pv), "-") || pv.Line(true) != line || pv.Compare(fixed) < 0 {
			continue
		}
		if best == "" || pv.Compare(best) > 0 {
			best = pv
		}
	}
	return best
}

// runtimePlan is what planRuntimePatches decided.
type runtimePlan struct {
	// env are Railpack version variables to plan again with.
	env map[string]string
	// results by "ecosystem name version"; applied ones are checked after
	// the new plan (want).
	results map[string]state.SecurityPatchResult
	want    map[string]state.PatchVersion // tool package → version
}

// planRuntimePatches decides the runtime patches against the first plan.
func planRuntimePatches(rp *railpackPlan, patches []state.SecurityPatch, userEnv map[string]string, fsys fs.FS, repoDir string) runtimePlan {
	out := runtimePlan{env: map[string]string{}, results: map[string]state.SecurityPatchResult{}, want: map[string]state.PatchVersion{}}
	byTool := map[string][]state.SecurityPatch{}
	for _, sp := range patches {
		if sp.Runtime() {
			byTool[string(sp.Ecosystem)+" "+string(sp.Name)] = append(byTool[string(sp.Ecosystem)+" "+string(sp.Name)], sp)
		}
	}
	for _, toolKey := range slices.Sorted(maps.Keys(byTool)) {
		sps := byTool[toolKey]
		t, ok := runtimeTools[toolKey]
		set := func(sp state.SecurityPatch, r state.SecurityPatchResult) {
			out.results[string(sp.Ecosystem)+" "+string(sp.Name)+" "+string(sp.Version)] = r
		}
		pkg := rp.result.ResolvedPackages[t.pkg]
		if !ok || pkg == nil || pkg.ResolvedVersion == nil {
			for _, sp := range sps {
				set(sp, patchResult(sp, state.PatchSkipped, state.SkipNotFound))
			}
			continue
		}
		cur := state.PatchVersion(strings.TrimSpace(*pkg.ResolvedVersion))
		source := pinFile(t, pkg.Source, fsys, repoDir)
		var fixed state.PatchVersion
		var onLine []state.SecurityPatch
		for _, sp := range sps {
			if cur.Validate() != nil || cur.Line(true) != sp.Version.Line(true) {
				set(sp, patchResult(sp, state.PatchSkipped, state.SkipNotFound))
				continue
			}
			if cur.Compare(sp.Fixed) >= 0 {
				r := patchResult(sp, state.PatchSkipped, state.SkipAlreadyFixed)
				r.Source = state.RelPath(source)
				set(sp, r)
				continue
			}
			onLine = append(onLine, sp)
			if sp.Fixed.Compare(fixed) > 0 || fixed == "" {
				fixed = sp.Fixed
			}
		}
		if len(onLine) == 0 {
			continue
		}
		skip := func(reason state.PatchSkipReason) {
			for _, sp := range onLine {
				r := patchResult(sp, state.PatchSkipped, reason)
				r.Source = state.RelPath(source)
				set(sp, r)
			}
		}
		if _, own := userEnv[t.env]; own {
			skip(state.SkipSetInLaunchroom)
			continue
		}
		releases, err := runtimeReleases(t.pkg, cur.Line(true))
		target := state.PatchVersion("")
		if err == nil {
			target = newestOnLine(releases, cur.Line(true), fixed)
		}
		if target == "" {
			skip(state.SkipNoRelease)
			continue
		}
		bare := strings.TrimPrefix(strings.TrimPrefix(string(target), "go"), "v")
		out.env[t.env] = bare
		out.want[t.pkg] = target
		for _, sp := range onLine {
			r := patchResult(sp, state.PatchApplied, "")
			r.To = state.PatchVersion(bare)
			r.Source = state.RelPath(source)
			set(sp, r)
		}
	}
	return out
}

// confirm checks the new plan installs the versions asked for; a runtime
// that didn't move is not_verified.
func (r runtimePlan) confirm(rp *railpackPlan) {
	for k, res := range r.results {
		if res.Status != state.PatchApplied {
			continue
		}
		t := runtimeTools[string(res.Ecosystem)+" "+string(res.Name)]
		pkg := rp.result.ResolvedPackages[t.pkg]
		if pkg == nil || pkg.ResolvedVersion == nil || state.PatchVersion(strings.TrimSpace(*pkg.ResolvedVersion)).Compare(res.Fixed) < 0 {
			res.Status, res.To, res.Reason = state.PatchSkipped, "", state.SkipNotVerified
			r.results[k] = res
			continue
		}
		pkg.Source = "launchroom security update"
	}
}

// fail marks the planned runtime moves as not verified (the new plan failed).
func (r runtimePlan) fail() {
	for k, res := range r.results {
		if res.Status == state.PatchApplied {
			res.Status, res.To, res.Reason = state.PatchSkipped, "", state.SkipNotVerified
			r.results[k] = res
		}
	}
}

// orderPatchResults puts results in the order the patches were sent;
// later lists win for the same patch.
func orderPatchResults(patches []state.SecurityPatch, lists ...[]state.SecurityPatchResult) []state.SecurityPatchResult {
	byKey := map[string]state.SecurityPatchResult{}
	for _, l := range lists {
		for _, r := range l {
			byKey[string(r.Ecosystem)+" "+string(r.Name)+" "+string(r.Version)] = r
		}
	}
	out := make([]state.SecurityPatchResult, 0, len(patches))
	for _, sp := range patches {
		if r, ok := byKey[string(sp.Ecosystem)+" "+string(sp.Name)+" "+string(sp.Version)]; ok {
			out = append(out, r)
		}
	}
	return out
}

func resultList(m map[string]state.SecurityPatchResult) []state.SecurityPatchResult {
	out := make([]state.SecurityPatchResult, 0, len(m))
	for _, k := range slices.Sorted(maps.Keys(m)) {
		out = append(out, m[k])
	}
	return out
}

// ownInstall: the service sets its own install command, which launchroom
// doesn't wrap.
func ownInstall(b state.BuilderSpec) bool {
	if b.InstallCommand != "" {
		return true
	}
	for k := range b.RailpackEnv {
		if k == "RAILPACK_INSTALL_CMD" || k == "RAILPACK_NODE_NPM_INSTALL" {
			return true
		}
	}
	return false
}

// patchRuntimes plans again when a runtime patch applies (D140). *rpp
// becomes the new plan when it planned; otherwise the first plan stays and
// the patch is not verified.
func (b *Builder) patchRuntimes(rpp **railpackPlan, job *Job, rpEnv map[string]string, planDir string, appFS fs.FS, sink LogSink) []state.SecurityPatchResult {
	if !slices.ContainsFunc(job.Inputs.SecurityPatches, state.SecurityPatch.Runtime) {
		return nil
	}
	userEnv := map[string]string{}
	for k, v := range job.Inputs.Builder.RailpackEnv {
		userEnv[string(k)] = v
	}
	plan := planRuntimePatches(*rpp, job.Inputs.SecurityPatches, userEnv, appFS, string(job.Inputs.RootDir))
	if len(plan.env) > 0 {
		env := maps.Clone(rpEnv)
		maps.Copy(env, plan.env)
		var moves []string
		for _, pkg := range slices.Sorted(maps.Keys(plan.want)) {
			moves = append(moves, pkg+" "+strings.TrimPrefix(string(plan.want[pkg]), "go"))
		}
		sink.Line("plan", state.StreamStdout, "Planning again for security updates: "+strings.Join(moves, ", "))
		rp, err := planWithRailpack(planDir, env, (*rpp).php, func(level, msg string) {
			if level == "error" {
				sink.Line("plan", state.StreamStderr, msg)
			}
		})
		if err != nil || rp == nil {
			plan.fail()
		} else {
			plan.confirm(rp)
			*rpp = rp
		}
	}
	results := resultList(plan.results)
	for _, r := range results {
		sink.Line("plan", state.StreamStdout, secpatch.Describe(r))
	}
	return results
}

// patchDependencies prepares the npm and Composer patches and adds them to
// the plan's install steps (D140).
func (b *Builder) patchDependencies(rp *railpackPlan, job *Job, planDir string, sink LogSink) *secpatch.Plan {
	repoDir := ""
	if job.srcDir != "" {
		if rel, err := filepath.Rel(job.srcDir, planDir); err == nil && rel != "." && !strings.HasPrefix(rel, "..") {
			repoDir = filepath.ToSlash(rel)
		}
	}
	layout := secpatch.Layout{
		Provider:    rp.info.Provider,
		NodeManager: rp.info.Metadata["nodePackageManager"],
		OwnInstall:  ownInstall(job.Inputs.Builder),
		RepoDir:     repoDir,
	}
	var fsys fs.FS = emptyFS{}
	if root, err := os.OpenRoot(planDir); err == nil {
		defer func() { _ = root.Close() }()
		fsys = root.FS()
	}
	p := secpatch.Prepare(fsys, layout, job.Inputs.SecurityPatches)
	nonce := string(job.Inputs.Deployment)
	if nonce == "" {
		nonce = string(job.Task)
	}
	p.Apply(rp.result.Plan, nonce)
	for _, r := range p.Skipped() {
		sink.Line("plan", state.StreamStdout, secpatch.Describe(r))
	}
	if planned := p.Planned(); len(planned) > 0 {
		sink.Line("plan", state.StreamStdout, "Security updates in the install step: "+strings.Join(planned, ", "))
	}
	return p
}

// emptyFS stands in for a checkout launchroomd couldn't open.
type emptyFS struct{}

func (emptyFS) Open(string) (fs.File, error) { return nil, fs.ErrNotExist }
