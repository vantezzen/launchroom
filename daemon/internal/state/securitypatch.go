package state

import (
	"fmt"
	"regexp"
	"strconv"
	"strings"
)

// Security patches (D140, docs/04 §15): the dashboard lists fixable
// vulnerabilities of a service (a package or runtime its live image runs,
// and the lowest fixed version on the same line); a Railpack build applies
// them inside the build container, never in the repository, and reports
// per entry what it did.

// FeatureSecurityPatches announces BuildInputs.securityPatches,
// BuildSummary.securityPatches and InventorySource.patches.
const FeatureSecurityPatches DaemonFeature = "securityPatches"

// MaxSecurityPatches bounds BuildInputs.securityPatches,
// BuildSummary.securityPatches and InventorySource.patches.
const MaxSecurityPatches = 64

// PatchVersion is a release version a patch moves from or to: three numeric
// parts with an optional pre-release, optionally prefixed with "v"
// (Composer tags) or "go" (Go's stdlib as the scanner reports it).
type PatchVersion string

var rePatchVersion = regexp.MustCompile(`^(?:v|go)?[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}(?:-[0-9A-Za-z][0-9A-Za-z.-]{0,63})?$`)

// ProtocolSchema implements SchemaDescriber.
func (PatchVersion) ProtocolSchema() ScalarSchema { return strSchema(rePatchVersion, 96) }

// Validate checks the grammar.
func (v PatchVersion) Validate() error {
	return checkPattern("patch version", string(v), rePatchVersion, 96)
}

// Parts returns major, minor, patch and the pre-release ("" for a release).
func (v PatchVersion) Parts() (major, minor, patch int, pre string, ok bool) {
	s := strings.TrimPrefix(strings.TrimPrefix(string(v), "go"), "v")
	s, pre, _ = strings.Cut(s, "-")
	nums := strings.Split(s, ".")
	if len(nums) != 3 {
		return 0, 0, 0, "", false
	}
	var out [3]int
	for i, n := range nums {
		x, err := strconv.Atoi(n)
		if err != nil {
			return 0, 0, 0, "", false
		}
		out[i] = x
	}
	return out[0], out[1], out[2], pre, true
}

// Compare orders two versions: numeric parts first, then a release after
// its pre-releases (pre-releases compare as strings). Invalid versions sort
// first.
func (v PatchVersion) Compare(o PatchVersion) int {
	a1, a2, a3, ap, aok := v.Parts()
	b1, b2, b3, bp, bok := o.Parts()
	switch {
	case !aok || !bok:
		return boolCompare(aok, bok)
	case a1 != b1:
		return intCompare(a1, b1)
	case a2 != b2:
		return intCompare(a2, b2)
	case a3 != b3:
		return intCompare(a3, b3)
	case ap == bp:
		return 0
	case ap == "":
		return 1
	case bp == "":
		return -1
	}
	return strings.Compare(ap, bp)
}

// Line is the compatibility line of a version: the major for packages
// (major and minor below 1.0, as semver ranges treat them), major and
// minor for runtimes, whose minor releases carry new features.
func (v PatchVersion) Line(runtime bool) string {
	major, minor, _, _, ok := v.Parts()
	if !ok {
		return ""
	}
	if runtime || major == 0 {
		return strconv.Itoa(major) + "." + strconv.Itoa(minor)
	}
	return strconv.Itoa(major)
}

func intCompare(a, b int) int {
	switch {
	case a < b:
		return -1
	case a > b:
		return 1
	}
	return 0
}

func boolCompare(a, b bool) int {
	switch {
	case a == b:
		return 0
	case a:
		return 1
	}
	return -1
}

// PatchName names what a patch updates: an npm package ("nanoid",
// "@scope/name"), a Composer package ("vendor/name") or a runtime
// (PatchRuntimes).
type PatchName string

var (
	rePatchName = regexp.MustCompile(`^@?[A-Za-z0-9][A-Za-z0-9._-]{0,150}(?:/[a-z0-9][a-z0-9._-]{0,150})?$`)
	reNpmName   = regexp.MustCompile(`^(?:@[a-z0-9][a-z0-9._-]{0,100}/)?[A-Za-z0-9][A-Za-z0-9._-]{0,150}$`)
)

// ProtocolSchema implements SchemaDescriber.
func (PatchName) ProtocolSchema() ScalarSchema { return strSchema(rePatchName, 256) }

// Validate checks the grammar (the ecosystem's own rules are checked by
// SecurityPatch).
func (v PatchName) Validate() error {
	return checkPattern("patch name", string(v), rePatchName, 256)
}

// PatchRuntimes are the runtimes a build can move to a newer patch release,
// as the inventory names them: ecosystem binary (Railpack installs them
// with mise) and Go's stdlib (the toolchain). PHP comes from FrankenPHP
// images of a minor line, which already carry its newest patch.
var PatchRuntimes = map[PackageEcosystem][]PatchName{
	EcosystemBinary: {"node", "python", "ruby"},
	EcosystemGo:     {"stdlib"},
}

// IsRuntime says whether ecosystem and name are a runtime.
func IsRuntime(eco PackageEcosystem, name PatchName) bool {
	for _, n := range PatchRuntimes[eco] {
		if n == name {
			return true
		}
	}
	return false
}

// SecurityPatch is one fix a build should apply: move Name from Version
// (what the service's live image runs) to Fixed or a newer release of the
// same line. Dependencies: npm and Composer packages. Runtimes: PatchRuntimes.
type SecurityPatch struct {
	Ecosystem PackageEcosystem `json:"ecosystem"`
	Name      PatchName        `json:"name"`
	Version   PatchVersion     `json:"version"`
	Fixed     PatchVersion     `json:"fixed"`
}

// Runtime says whether the patch is for a runtime.
func (p SecurityPatch) Runtime() bool { return IsRuntime(p.Ecosystem, p.Name) }

func (p SecurityPatch) validate(e *errs, path string) {
	e.check(path+".ecosystem", p.Ecosystem)
	e.check(path+".name", p.Name)
	e.check(path+".version", p.Version)
	e.check(path+".fixed", p.Fixed)
	switch {
	case p.Ecosystem == EcosystemNpm:
		if !reNpmName.MatchString(string(p.Name)) {
			e.addf(path+".name", "is not an npm package name")
		}
	case p.Ecosystem == EcosystemPackagist:
		if !reComposerPackage.MatchString(string(p.Name)) {
			e.addf(path+".name", "is not a Composer package name")
		}
	case p.Runtime():
	default:
		e.addf(path, "%s/%s is not a package or runtime launchroom patches", p.Ecosystem, p.Name)
	}
	if p.Version.Validate() != nil || p.Fixed.Validate() != nil {
		return
	}
	if p.Fixed.Compare(p.Version) <= 0 {
		e.addf(path+".fixed", "must be newer than version")
	}
	if p.Fixed.Line(p.Runtime()) != p.Version.Line(p.Runtime()) {
		e.addf(path+".fixed", "must be on the line of version %s", p.Version)
	}
}

func validateSecurityPatches(e *errs, path string, ps []SecurityPatch) {
	checkCount(e, path, len(ps), 0, MaxSecurityPatches)
	keys := make([]string, 0, len(ps))
	for i, p := range ps {
		p.validate(e, idx(path, i))
		keys = append(keys, string(p.Ecosystem)+" "+string(p.Name)+" "+string(p.Version))
	}
	unique(e, path, keys)
}

// PatchStatus says what a build did with a SecurityPatch.
type PatchStatus string

// Patch statuses.
const (
	// PatchApplied: the build installs To, checked after the install.
	PatchApplied PatchStatus = "applied"
	// PatchSkipped: the build runs without the patch (Reason says why).
	PatchSkipped PatchStatus = "skipped"
)

var patchStatuses = []string{string(PatchApplied), string(PatchSkipped)}

// ProtocolSchema implements SchemaDescriber.
func (PatchStatus) ProtocolSchema() ScalarSchema { return enumSchema(patchStatuses) }

// Validate checks the value.
func (v PatchStatus) Validate() error { return checkEnum("patch status", string(v), patchStatuses) }

// PatchSkipReason says why a patch was not applied.
type PatchSkipReason string

// Skip reasons.
const (
	// SkipDockerfile: the service builds with a Dockerfile, which launchroom doesn't change.
	SkipDockerfile PatchSkipReason = "dockerfile"
	// SkipNotFound: the build doesn't contain the package or runtime at that version.
	SkipNotFound PatchSkipReason = "not_found"
	// SkipAlreadyFixed: the lockfile or pin already asks for the fixed version or a newer one.
	SkipAlreadyFixed PatchSkipReason = "already_fixed"
	// SkipNoLockfile: there is no lockfile to update.
	SkipNoLockfile PatchSkipReason = "no_lockfile"
	// SkipUnsupported: the package manager or lockfile format isn't supported (bun, npm lockfile v1, …).
	SkipUnsupported PatchSkipReason = "unsupported"
	// SkipOwnOverride: the app already overrides or resolves this package itself.
	SkipOwnOverride PatchSkipReason = "own_override"
	// SkipOwnInstall: the service sets its own install command.
	SkipOwnInstall PatchSkipReason = "own_install_command"
	// SkipSeveralLines: yarn 1 resolutions can't tell the package's major versions apart.
	SkipSeveralLines PatchSkipReason = "several_lines"
	// SkipResolutionFailed: the package manager couldn't move to the fixed version (conflicts, version constraints).
	SkipResolutionFailed PatchSkipReason = "resolution_failed"
	// SkipInstallFailed: the install failed with the patch, so the build installed without it.
	SkipInstallFailed PatchSkipReason = "install_failed"
	// SkipNotVerified: after the install the lockfile still has an affected version.
	SkipNotVerified PatchSkipReason = "not_verified"
	// SkipNoRelease: no release of the runtime's line at or above the fixed version is available.
	SkipNoRelease PatchSkipReason = "no_release"
	// SkipSetInLaunchroom: the runtime version is set in the service's build settings.
	SkipSetInLaunchroom PatchSkipReason = "set_in_launchroom"
)

var patchSkipReasons = []string{
	string(SkipDockerfile), string(SkipNotFound), string(SkipAlreadyFixed), string(SkipNoLockfile), string(SkipUnsupported),
	string(SkipOwnOverride), string(SkipOwnInstall), string(SkipSeveralLines), string(SkipResolutionFailed),
	string(SkipInstallFailed), string(SkipNotVerified), string(SkipNoRelease), string(SkipSetInLaunchroom),
}

// ProtocolSchema implements SchemaDescriber.
func (PatchSkipReason) ProtocolSchema() ScalarSchema { return enumSchema(patchSkipReasons) }

// Validate checks the value.
func (v PatchSkipReason) Validate() error {
	return checkEnum("patch skip reason", string(v), patchSkipReasons)
}

// SecurityPatchResult is what a build did with one SecurityPatch (same
// ecosystem, name, version and fixed as sent).
type SecurityPatchResult struct {
	Ecosystem PackageEcosystem `json:"ecosystem"`
	Name      PatchName        `json:"name"`
	Version   PatchVersion     `json:"version"`
	Fixed     PatchVersion     `json:"fixed"`
	Status    PatchStatus      `json:"status"`
	// To is the version the build installs (applied only).
	To PatchVersion `json:"to,omitzero"`
	// Reason says why the patch was skipped (skipped only).
	Reason PatchSkipReason `json:"reason,omitzero"`
	// Source is the repository file that still asks for Version: the
	// lockfile (dependencies) or the file that pins the runtime (.nvmrc,
	// package.json, …); omitted when nothing in the repository pins it.
	Source RelPath `json:"source,omitzero"`
}

func validatePatchResults(e *errs, path string, rs []SecurityPatchResult) {
	checkCount(e, path, len(rs), 0, MaxSecurityPatches)
	for i, r := range rs {
		p := idx(path, i)
		SecurityPatch{Ecosystem: r.Ecosystem, Name: r.Name, Version: r.Version, Fixed: r.Fixed}.validate(e, p)
		e.check(p+".status", r.Status)
		switch r.Status {
		case PatchApplied:
			if r.Reason != "" {
				e.addf(p+".reason", "is only valid for skipped patches")
			}
			e.check(p+".to", r.To)
			if r.To.Validate() == nil && r.To.Compare(r.Fixed) < 0 {
				e.addf(p+".to", "must be at least fixed")
			}
		case PatchSkipped:
			e.check(p+".reason", r.Reason)
			if r.To != "" {
				e.addf(p+".to", "is only valid for applied patches")
			}
		}
		if r.Source != "" {
			e.check(p+".source", r.Source)
		}
	}
}

// InventoryPatch tells the inventory that the build replaced From by To
// for a package its lockfile names (an applied SecurityPatchResult), so the
// lockfile's From is not reported as a package of the image.
type InventoryPatch struct {
	Ecosystem PackageEcosystem `json:"ecosystem"`
	Name      PatchName        `json:"name"`
	From      PatchVersion     `json:"from"`
	To        PatchVersion     `json:"to"`
}

func validateInventoryPatches(e *errs, path string, ps []InventoryPatch) {
	checkCount(e, path, len(ps), 0, MaxSecurityPatches)
	for i, p := range ps {
		pp := idx(path, i)
		e.check(pp+".ecosystem", p.Ecosystem)
		e.check(pp+".name", p.Name)
		e.check(pp+".from", p.From)
		e.check(pp+".to", p.To)
		if p.Ecosystem != EcosystemNpm && p.Ecosystem != EcosystemPackagist {
			e.addf(pp+".ecosystem", "must be npm or packagist")
		}
	}
}

// String is a short description for logs.
func (p SecurityPatch) String() string {
	return fmt.Sprintf("%s %s %s→%s", p.Ecosystem, p.Name, p.Version, p.Fixed)
}
