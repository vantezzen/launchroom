// Package secpatch applies security patches to Railpack builds (D140,
// docs/04 §15): fixable vulnerabilities of npm and Composer packages are
// fixed inside the build container, never in the repository. launchroomd
// reads the checkout to decide which patches apply, writes the patched
// manifest and three small scripts into the install step, and reads the
// lockfile's versions back after the install to check each patch.
//
// In the build container (the install step of the Railpack plan):
//
//  1. prepare: back up the manifest and lockfile, put the patched manifest
//     in place (npm overrides, pnpm.overrides, yarn resolutions) and update
//     only the lockfile (npm install --package-lock-only, composer update
//     --no-install, …) without running install scripts; when the package
//     manager can't, the originals come back and the build goes on without
//     the patches;
//  2. Railpack's own install, wrapped: when it fails with the patches, the
//     originals come back and it runs once more without them;
//  3. check: list the versions the lockfile now has for the patched names
//     (one "launchroom-security {…}" line per name), also written to a
//     file the build step prints again, so a cached install step still
//     reports.
//
// Nothing here runs a shell in launchroomd: the commands are plan commands
// that BuildKit runs in the build sandbox, like Railpack's own.
package secpatch

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"path"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Layout is what the build knows about the app before patching.
type Layout struct {
	// Provider is Railpack's provider ("node", "php", …).
	Provider string
	// NodeManager is Railpack's nodePackageManager ("npm", "pnpm",
	// "yarn1", "yarnberry", "bun"); "" lets the lockfiles decide.
	NodeManager string
	// OwnInstall: the service sets its own install command.
	OwnInstall bool
	// RepoDir is the repository-relative folder the install runs in (the
	// app folder or its workspace root; "" = the repository root).
	RepoDir string
}

// group is the patches of one package manager.
type group struct {
	eco      state.PackageEcosystem
	kind     lockKind
	lockfile string
	// manifest is the patched package.json (npm family).
	manifest []byte
	// composerArgs are composer update's arguments (Composer).
	composerArgs []string
	targets      []*target
}

// target is one package line a group moves: every SecurityPatch of the
// name whose version is on the line.
type target struct {
	name    string
	line    string
	fixed   state.PatchVersion
	patches []state.SecurityPatch
}

// Plan is the outcome of Prepare: decided results (skips) and the groups
// the build container patches.
type Plan struct {
	decided map[string]state.SecurityPatchResult
	order   []state.SecurityPatch
	groups  []*group
	repoDir string
}

func key(eco state.PackageEcosystem, name string, version state.PatchVersion) string {
	return string(eco) + " " + name + " " + string(version)
}

// Prepare decides, from the checkout's manifests and lockfiles (fsys is the
// install root), which dependency patches the build applies. Runtime
// patches are left out (the build package moves runtimes while planning).
func Prepare(fsys fs.FS, l Layout, patches []state.SecurityPatch) *Plan {
	p := &Plan{decided: map[string]state.SecurityPatchResult{}, repoDir: l.RepoDir}
	var npmPatches, composerPatches []state.SecurityPatch
	for _, sp := range patches {
		switch {
		case sp.Runtime():
			continue
		case sp.Ecosystem == state.EcosystemNpm:
			npmPatches = append(npmPatches, sp)
		case sp.Ecosystem == state.EcosystemPackagist:
			composerPatches = append(composerPatches, sp)
		default:
			continue
		}
		p.order = append(p.order, sp)
	}
	if l.OwnInstall {
		for _, sp := range p.order {
			p.skip(sp, state.SkipOwnInstall, "")
		}
		return p
	}
	if len(npmPatches) > 0 {
		p.prepareNpm(fsys, l, npmPatches)
	}
	if len(composerPatches) > 0 {
		p.prepareComposer(fsys, l, composerPatches)
	}
	return p
}

// Empty says whether the build container has nothing to patch.
func (p *Plan) Empty() bool { return len(p.groups) == 0 }

func (p *Plan) skip(sp state.SecurityPatch, reason state.PatchSkipReason, source string) {
	r := state.SecurityPatchResult{Ecosystem: sp.Ecosystem, Name: sp.Name, Version: sp.Version, Fixed: sp.Fixed, Status: state.PatchSkipped, Reason: reason}
	if source != "" {
		r.Source = state.RelPath(source)
		if r.Source.Validate() != nil {
			r.Source = ""
		}
	}
	p.decided[key(sp.Ecosystem, string(sp.Name), sp.Version)] = r
}

func (p *Plan) repoPath(file string) string {
	if p.repoDir == "" || p.repoDir == "." {
		return file
	}
	return path.Join(p.repoDir, file)
}

// nodeKind is the lockfile the node package manager updates.
func nodeKind(fsys fs.FS, manager string) (lockKind, state.PatchSkipReason) {
	exists := func(name string) bool {
		fi, err := fs.Stat(fsys, name)
		return err == nil && fi.Mode().IsRegular()
	}
	if manager == "" {
		switch {
		case exists("pnpm-lock.yaml"):
			manager = "pnpm"
		case exists("yarn.lock"):
			manager = "yarn"
		case exists("package-lock.json"):
			manager = "npm"
		case exists("bun.lock"), exists("bun.lockb"):
			manager = "bun"
		}
	}
	switch manager {
	case "npm":
		if exists("npm-shrinkwrap.json") {
			return "", state.SkipUnsupported
		}
		if !exists("package-lock.json") {
			return "", state.SkipNoLockfile
		}
		return lockNpm, ""
	case "pnpm":
		if !exists("pnpm-lock.yaml") {
			return "", state.SkipNoLockfile
		}
		return lockPnpm, ""
	case "yarn1", "yarnberry", "yarn":
		if !exists("yarn.lock") {
			return "", state.SkipNoLockfile
		}
		head, _ := readHead(fsys, "yarn.lock", 4096)
		if strings.Contains(head, "__metadata:") {
			return lockBerry, ""
		}
		return lockYarn1, ""
	case "bun":
		return "", state.SkipUnsupported
	}
	return "", state.SkipNoLockfile
}

func readHead(fsys fs.FS, name string, n int) (string, error) {
	f, err := fsys.Open(name)
	if err != nil {
		return "", err
	}
	defer func() { _ = f.Close() }()
	buf := make([]byte, n)
	m, _ := f.Read(buf)
	return string(buf[:m]), nil
}

// maxManifestBytes bounds the files launchroomd reads (package.json,
// lockfiles).
const maxManifestBytes = 32 << 20

func readFile(fsys fs.FS, name string) ([]byte, error) {
	fi, err := fs.Stat(fsys, name)
	if err != nil {
		return nil, err
	}
	if !fi.Mode().IsRegular() || fi.Size() > maxManifestBytes {
		return nil, fmt.Errorf("%s is not a regular file of at most 32 MiB", name)
	}
	return fs.ReadFile(fsys, name)
}

// targets groups patches by name and line and checks them against the
// lockfile: a line without the package is not_found, a line whose versions
// are all fixed already_fixed; the others become targets.
func (p *Plan) targets(patches []state.SecurityPatch, lock map[string][]locked, source string) []*target {
	byKey := map[string]*target{}
	var out []*target
	for _, sp := range patches {
		line := sp.Version.Line(false)
		k := string(sp.Name) + "\x00" + line
		t := byKey[k]
		if t == nil {
			t = &target{name: string(sp.Name), line: line, fixed: sp.Fixed}
			byKey[k] = t
			out = append(out, t)
		}
		if sp.Fixed.Compare(t.fixed) > 0 {
			t.fixed = sp.Fixed
		}
		t.patches = append(t.patches, sp)
	}
	kept := out[:0]
	for _, t := range out {
		onLine, vulnerable := 0, 0
		for _, l := range lock[t.name] {
			v := state.PatchVersion(l.version)
			if v.Validate() != nil || v.Line(false) != t.line {
				continue
			}
			onLine++
			if v.Compare(t.fixed) < 0 {
				vulnerable++
			}
		}
		switch {
		case onLine == 0:
			for _, sp := range t.patches {
				p.skip(sp, state.SkipNotFound, "")
			}
		case vulnerable == 0:
			for _, sp := range t.patches {
				p.skip(sp, state.SkipAlreadyFixed, source)
			}
		default:
			kept = append(kept, t)
		}
	}
	return kept
}

// lineRange is the semver range of a line ("^3.0.0", "~0.4.0"): no ">" (pnpm
// reads it as a parent selector) and no spaces.
func lineRange(line string) string {
	major, minor, _ := strings.Cut(line, ".")
	if major == "0" {
		return "~0." + minor + ".0"
	}
	return "^" + major + ".0.0"
}

// fixedRange asks for the fixed version or a newer one on its line.
func fixedRange(v state.PatchVersion) string {
	return "^" + strings.TrimPrefix(string(v), "v")
}

// plainRange says whether a dependency spec is a semver range (not a tag,
// alias, git, file or workspace reference).
func plainRange(spec string) bool {
	if spec == "" || strings.ContainsAny(spec, ":/#") {
		return false
	}
	return strings.IndexFunc(spec, func(r rune) bool { return !strings.ContainsRune("0123456789.^~<>= |-xX*", r) }) < 0
}

var depMaps = []string{"dependencies", "devDependencies", "optionalDependencies"}

func (p *Plan) prepareNpm(fsys fs.FS, l Layout, patches []state.SecurityPatch) {
	skipAll := func(reason state.PatchSkipReason, source string) {
		for _, sp := range patches {
			p.skip(sp, reason, source)
		}
	}
	kind, why := nodeKind(fsys, l.NodeManager)
	if why != "" {
		skipAll(why, "")
		return
	}
	lockfile := lockfileName[kind]
	source := p.repoPath(lockfile)
	rawManifest, err := readFile(fsys, "package.json")
	if err != nil {
		skipAll(state.SkipNoLockfile, "")
		return
	}
	manifest, err := parseObject(rawManifest)
	if err != nil {
		skipAll(state.SkipUnsupported, source)
		return
	}
	rawLock, err := readFile(fsys, lockfile)
	if err != nil {
		skipAll(state.SkipNoLockfile, "")
		return
	}
	names := map[string]bool{}
	for _, sp := range patches {
		names[string(sp.Name)] = true
	}
	lock, err := readLock(kind, rawLock, names)
	if err != nil {
		skipAll(state.SkipUnsupported, source)
		return
	}
	if kind == lockPnpm {
		if ws, err := readFile(fsys, "pnpm-workspace.yaml"); err == nil && hasTopLevelKey(string(ws), "overrides") {
			skipAll(state.SkipOwnOverride, source)
			return
		}
	}
	targets := p.targets(patches, lock, source)
	if len(targets) == 0 {
		return
	}
	var kept []*target
	var editErr error
	switch kind {
	case lockNpm:
		kept, editErr = p.npmOverrides(manifest, targets, lock, source)
	case lockPnpm:
		kept, editErr = p.pnpmOverrides(manifest, targets, source)
	case lockYarn1:
		kept, editErr = p.yarnResolutions(manifest, targets, lock, source)
	case lockBerry:
		kept, editErr = p.berryResolutions(manifest, targets, lock, source)
	}
	if editErr != nil {
		for _, t := range targets {
			for _, sp := range t.patches {
				p.skip(sp, state.SkipUnsupported, source)
			}
		}
		return
	}
	if len(kept) == 0 {
		return
	}
	patched, err := manifest.pretty()
	if err != nil {
		for _, t := range kept {
			for _, sp := range t.patches {
				p.skip(sp, state.SkipUnsupported, source)
			}
		}
		return
	}
	p.groups = append(p.groups, &group{eco: state.EcosystemNpm, kind: kind, lockfile: lockfile, manifest: patched, targets: kept})
}

func (p *Plan) skipTarget(t *target, reason state.PatchSkipReason, source string) {
	for _, sp := range t.patches {
		p.skip(sp, reason, source)
	}
}

// ownKey says whether an overrides/resolutions object already names the
// package: the app's own choice wins.
func ownKey(o *object, name string) bool {
	for _, k := range o.keys {
		bare := strings.TrimPrefix(k, "**/")
		if bare == name || strings.HasPrefix(bare, name+"@") || strings.HasSuffix(bare, "/"+name) || strings.Contains(bare, "/"+name+"@") || strings.Contains(k, ">"+name) {
			return true
		}
	}
	return false
}

// npmOverrides: "overrides": {"nanoid@^3.0.0": "^3.3.8"}. A direct
// dependency on the line gets the fixed range itself and the override
// points at it ("$nanoid"), as npm refuses an override that contradicts a
// direct dependency.
func (p *Plan) npmOverrides(m *object, targets []*target, lock map[string][]locked, source string) ([]*target, error) {
	overrides, err := m.child("overrides")
	if err != nil {
		return nil, err
	}
	deps := map[string]*object{}
	for _, d := range depMaps {
		if deps[d], err = m.child(d); err != nil {
			return nil, err
		}
	}
	var kept []*target
	touched := map[string]bool{}
	for _, t := range targets {
		if ownKey(overrides, t.name) {
			p.skipTarget(t, state.SkipOwnOverride, source)
			continue
		}
		value := fixedRange(t.fixed)
		rootOnLine := ""
		for _, l := range lock[t.name] {
			if v := state.PatchVersion(l.version); l.root && v.Validate() == nil && v.Line(false) == t.line {
				rootOnLine = l.version
			}
		}
		direct := false
		for _, d := range depMaps {
			if deps[d].has(t.name) {
				direct = true
				if !plainRange(deps[d].str(t.name)) {
					p.skipTarget(t, state.SkipOwnOverride, source)
					direct = false
					value = ""
					break
				}
			}
		}
		if value == "" {
			continue
		}
		if direct && rootOnLine != "" {
			spec := t.fixed
			if v := state.PatchVersion(rootOnLine); v.Compare(spec) > 0 {
				spec = v
			}
			for _, d := range depMaps {
				if deps[d].has(t.name) {
					if err := deps[d].set(t.name, fixedRange(spec)); err != nil {
						return nil, err
					}
					touched[d] = true
				}
			}
			value = "$" + t.name
		}
		if err := overrides.set(t.name+"@"+lineRange(t.line), value); err != nil {
			return nil, err
		}
		kept = append(kept, t)
	}
	if len(kept) == 0 {
		return nil, nil
	}
	for _, d := range depMaps {
		if touched[d] {
			if err := m.set(d, deps[d]); err != nil {
				return nil, err
			}
		}
	}
	return kept, m.set("overrides", overrides)
}

// pnpmOverrides: "pnpm": {"overrides": {"nanoid@^3.0.0": "^3.3.8"}}; pnpm
// applies a selector to the specs inside its range, direct ones included.
func (p *Plan) pnpmOverrides(m *object, targets []*target, source string) ([]*target, error) {
	pn, err := m.child("pnpm")
	if err != nil {
		return nil, err
	}
	overrides, err := pn.child("overrides")
	if err != nil {
		return nil, err
	}
	var kept []*target
	for _, t := range targets {
		if ownKey(overrides, t.name) {
			p.skipTarget(t, state.SkipOwnOverride, source)
			continue
		}
		if err := overrides.set(t.name+"@"+lineRange(t.line), fixedRange(t.fixed)); err != nil {
			return nil, err
		}
		kept = append(kept, t)
	}
	if len(kept) == 0 {
		return nil, nil
	}
	if err := pn.set("overrides", overrides); err != nil {
		return nil, err
	}
	return kept, m.set("pnpm", pn)
}

// yarnResolutions (yarn 1): "resolutions": {"**/nanoid": "^3.3.8"}; yarn 1
// can't select a line, so a package with versions on several lines is
// skipped.
func (p *Plan) yarnResolutions(m *object, targets []*target, lock map[string][]locked, source string) ([]*target, error) {
	res, err := m.child("resolutions")
	if err != nil {
		return nil, err
	}
	lines := map[string]map[string]bool{}
	for name, ls := range lock {
		lines[name] = map[string]bool{}
		for _, l := range ls {
			lines[name][state.PatchVersion(l.version).Line(false)] = true
		}
	}
	var kept []*target
	for _, t := range targets {
		switch {
		case ownKey(res, t.name):
			p.skipTarget(t, state.SkipOwnOverride, source)
			continue
		case len(lines[t.name]) > 1:
			p.skipTarget(t, state.SkipSeveralLines, source)
			continue
		}
		if err := res.set("**/"+t.name, fixedRange(t.fixed)); err != nil {
			return nil, err
		}
		kept = append(kept, t)
	}
	if len(kept) == 0 {
		return nil, nil
	}
	return kept, m.set("resolutions", res)
}

// berryResolutions (yarn 2+): one resolution per descriptor that resolves
// to an affected version ("nanoid@npm:^3.3.6": "npm:^3.3.8").
func (p *Plan) berryResolutions(m *object, targets []*target, lock map[string][]locked, source string) ([]*target, error) {
	res, err := m.child("resolutions")
	if err != nil {
		return nil, err
	}
	var kept []*target
	for _, t := range targets {
		if ownKey(res, t.name) || slices.ContainsFunc(lock[t.name], func(l locked) bool { return l.patched }) {
			p.skipTarget(t, state.SkipOwnOverride, source)
			continue
		}
		var descriptors []string
		for _, l := range lock[t.name] {
			v := state.PatchVersion(l.version)
			if v.Validate() == nil && v.Line(false) == t.line && v.Compare(t.fixed) < 0 {
				descriptors = append(descriptors, l.descriptors...)
			}
		}
		slices.Sort(descriptors)
		for _, d := range slices.Compact(descriptors) {
			if err := res.set(d, "npm:"+fixedRange(t.fixed)); err != nil {
				return nil, err
			}
		}
		kept = append(kept, t)
	}
	if len(kept) == 0 {
		return nil, nil
	}
	return kept, m.set("resolutions", res)
}

// hasTopLevelKey looks for "key:" at the start of a line of a YAML file.
func hasTopLevelKey(yaml, key string) bool {
	for line := range strings.SplitSeq(yaml, "\n") {
		if strings.HasPrefix(line, key+":") {
			return true
		}
	}
	return false
}

func (p *Plan) prepareComposer(fsys fs.FS, l Layout, patches []state.SecurityPatch) {
	skipAll := func(reason state.PatchSkipReason, source string) {
		for _, sp := range patches {
			p.skip(sp, reason, source)
		}
	}
	if l.Provider != "php" {
		skipAll(state.SkipNotFound, "")
		return
	}
	source := p.repoPath("composer.lock")
	raw, err := readFile(fsys, "composer.lock")
	if err != nil {
		skipAll(state.SkipNoLockfile, "")
		return
	}
	names := map[string]bool{}
	for _, sp := range patches {
		names[string(sp.Name)] = true
	}
	lock, err := readLock(lockComposer, raw, names)
	if err != nil {
		skipAll(state.SkipUnsupported, source)
		return
	}
	targets := p.targets(patches, lock, source)
	if len(targets) == 0 {
		return
	}
	var updates, withs []string
	for _, t := range targets {
		updates = append(updates, t.name)
		withs = append(withs, "--with="+t.name+":"+fixedRange(t.fixed))
	}
	slices.Sort(updates)
	args := append(slices.Compact(updates), "--with-dependencies")
	args = append(args, withs...)
	p.groups = append(p.groups, &group{eco: state.EcosystemPackagist, kind: lockComposer, lockfile: "composer.lock", composerArgs: args, targets: targets})
}

// Report is one "launchroom-security" line of the check script.
type Report struct {
	Ecosystem state.PackageEcosystem `json:"ecosystem"`
	Name      string                 `json:"name"`
	// Lock is the outcome of the lockfile update: "updated", "failed"
	// (the package manager couldn't), "install_failed" (the install failed
	// with the patch and ran again without it).
	Lock     string   `json:"lock"`
	Versions []string `json:"versions"`
}

// ReportPrefix starts the check script's lines.
const ReportPrefix = "launchroom-security "

// ParseReport reads one report line; ok is false for any other line or an
// invalid report.
func ParseReport(line string) (Report, bool) {
	raw, ok := strings.CutPrefix(strings.TrimSpace(line), ReportPrefix)
	if !ok || len(raw) > 16<<10 {
		return Report{}, false
	}
	var r Report
	if err := json.Unmarshal([]byte(raw), &r); err != nil {
		return Report{}, false
	}
	if (r.Ecosystem != state.EcosystemNpm && r.Ecosystem != state.EcosystemPackagist) || state.PatchName(r.Name).Validate() != nil || len(r.Versions) > 64 {
		return Report{}, false
	}
	switch r.Lock {
	case "updated", "failed", "install_failed", "missing", "unreadable":
	default:
		return Report{}, false
	}
	r.Versions = slices.DeleteFunc(r.Versions, func(v string) bool { return state.PatchVersion(v).Validate() != nil })
	return r, true
}

// Results is what the build did with each dependency patch, in the order
// they were sent: the decided skips and, for the patched groups, the
// reports read back after the install (a group without a report is
// not_verified).
func (p *Plan) Results(reports map[string]Report) []state.SecurityPatchResult {
	out := make([]state.SecurityPatchResult, 0, len(p.order))
	planned := map[string]state.SecurityPatchResult{}
	for _, g := range p.groups {
		source := p.repoPath(g.lockfile)
		for _, t := range g.targets {
			rep, ok := reports[string(g.eco)+" "+t.name]
			for _, sp := range t.patches {
				planned[key(sp.Ecosystem, string(sp.Name), sp.Version)] = verdict(sp, t, rep, ok, source)
			}
		}
	}
	for _, sp := range p.order {
		k := key(sp.Ecosystem, string(sp.Name), sp.Version)
		if r, ok := planned[k]; ok {
			out = append(out, r)
		} else if r, ok := p.decided[k]; ok {
			out = append(out, r)
		}
	}
	return out
}

func verdict(sp state.SecurityPatch, t *target, rep Report, ok bool, source string) state.SecurityPatchResult {
	r := state.SecurityPatchResult{Ecosystem: sp.Ecosystem, Name: sp.Name, Version: sp.Version, Fixed: sp.Fixed, Status: state.PatchSkipped, Source: state.RelPath(source)}
	if r.Source.Validate() != nil {
		r.Source = ""
	}
	switch {
	case !ok:
		r.Reason = state.SkipNotVerified
		return r
	case rep.Lock == "failed":
		r.Reason = state.SkipResolutionFailed
		return r
	case rep.Lock == "install_failed":
		r.Reason = state.SkipInstallFailed
		return r
	case rep.Lock != "updated":
		r.Reason = state.SkipNotVerified
		return r
	}
	var lowest state.PatchVersion
	for _, v := range rep.Versions {
		pv := state.PatchVersion(v)
		if pv.Line(false) != t.line {
			continue
		}
		if pv.Compare(sp.Fixed) < 0 {
			r.Reason = state.SkipNotVerified
			return r
		}
		if lowest == "" || pv.Compare(lowest) < 0 {
			lowest = pv
		}
	}
	if lowest == "" {
		r.Reason = state.SkipNotVerified
		return r
	}
	r.Status, r.To = state.PatchApplied, lowest
	return r
}

// Skipped are the patches decided against before the build, in order.
func (p *Plan) Skipped() []state.SecurityPatchResult {
	var out []state.SecurityPatchResult
	for _, sp := range p.order {
		if r, ok := p.decided[key(sp.Ecosystem, string(sp.Name), sp.Version)]; ok {
			out = append(out, r)
		}
	}
	return out
}

// Planned describes the moves the build container makes ("nanoid 3.x to
// 3.3.8 or newer").
func (p *Plan) Planned() []string {
	var out []string
	for _, g := range p.groups {
		for _, t := range g.targets {
			out = append(out, t.name+" "+t.line+".x to "+strings.TrimPrefix(string(t.fixed), "v")+" or newer")
		}
	}
	return out
}

// Decided returns the results known before the build (every patch when
// nothing is patched in the container).
func (p *Plan) Decided() []state.SecurityPatchResult { return p.Results(nil) }

// errNoStep: the plan has no install step for a group.
var errNoStep = errors.New("no install step")
