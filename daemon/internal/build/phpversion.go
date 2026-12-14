package build

import (
	"encoding/json"
	"fmt"
	"io"
	"io/fs"
	"os"
	"regexp"
	"strconv"
	"strings"
)

// frankenPHPMinors are the PHP versions launchroom builds PHP apps on: the
// minors with a dunglas/frankenphp:php<minor>-trixie image whose extensions
// install-php-extensions covers. Oldest first. A new minor joins once its
// images and extensions are ready (PHP .0 releases often lack PECL builds).
var frankenPHPMinors = []phpMinor{{8, 2}, {8, 3}, {8, 4}, {8, 5}}

type phpMinor struct{ Major, Minor int }

func (m phpMinor) String() string { return strconv.Itoa(m.Major) + "." + strconv.Itoa(m.Minor) }

// phpChoice is the PHP version a Railpack build of a PHP app uses: the
// newest of frankenPHPMinors that composer.json's require.php allows, and
// that every locked package allows too when one fits both (owner decision
// 2026-12-13: "^8.1" builds with the newest supported 8.x instead of failing
// on 8.1, which has no FrankenPHP image).
type phpChoice struct {
	Version    phpMinor
	Constraint string // composer.json's require.php
	// LimitedBy names the locked package whose PHP constraint kept the
	// choice below the newest require.php allows ("" when none did).
	LimitedBy string
}

// errNoSupportedPhp: require.php allows none of frankenPHPMinors.
type errNoSupportedPhp struct{ constraint string }

func (e errNoSupportedPhp) Error() string {
	return fmt.Sprintf("composer.json asks for PHP %s, and launchroom builds PHP apps on PHP %s to %s (the versions with a FrankenPHP image). Allow one of them in require.php in composer.json",
		e.constraint, frankenPHPMinors[0], frankenPHPMinors[len(frankenPHPMinors)-1])
}

// choosePhp reads composer.json (and composer.lock) and picks the PHP
// version. ok=false leaves the version to Railpack: no require.php, or a
// constraint launchroom can't read.
func choosePhp(fsys fs.FS) (c phpChoice, ok bool, err error) {
	var app composerManifest
	raw, rerr := readCapped(fsys, "composer.json", maxManifestBytes)
	if rerr != nil || json.Unmarshal(raw, &app) != nil {
		return phpChoice{}, false, nil
	}
	want := strings.TrimSpace(app.Require["php"])
	if want == "" {
		return phpChoice{}, false, nil
	}
	allowed, known := supportedWithin(want)
	if !known {
		return phpChoice{}, false, nil
	}
	if len(allowed) == 0 {
		return phpChoice{}, false, errNoSupportedPhp{constraint: want}
	}
	c = phpChoice{Version: allowed[len(allowed)-1], Constraint: want}

	// Locked packages: composer install refuses a PHP one of them excludes.
	// config.platform.php is the app's own decision (as for the floor).
	if _, pinned := app.Config.Platform["php"]; pinned {
		return c, true, nil
	}
	var lock composerLock
	if f, oerr := fsys.Open("composer.lock"); oerr == nil {
		defer func() { _ = f.Close() }()
		if st, serr := f.Stat(); serr == nil && st.Mode().IsRegular() {
			_ = json.NewDecoder(io.LimitReader(f, maxComposerLockBytes)).Decode(&lock)
		}
	}
	fits := allowed
	limitedBy := ""
	for _, p := range append(lock.Packages, lock.PackagesDev...) {
		pc := strings.TrimSpace(p.Require["php"])
		if pc == "" {
			continue
		}
		var keep []phpMinor
		for _, m := range fits {
			if ok, known := composerAllows(pc, m); !known || ok {
				keep = append(keep, m)
			}
		}
		if len(keep) == 0 {
			// The lock conflicts with every allowed version: composer
			// install says which package, so keep require.php's choice.
			return c, true, nil
		}
		if keep[len(keep)-1] != fits[len(fits)-1] {
			limitedBy = p.Name
		}
		fits = keep
	}
	if newest := fits[len(fits)-1]; newest != c.Version {
		c.Version, c.LimitedBy = newest, limitedBy
	}
	return c, true, nil
}

// describe is the plan log line.
func (c phpChoice) describe() string {
	line := "Uses PHP " + c.Version.String() + ", the newest version launchroom builds on that composer.json allows (" + c.Constraint + ")"
	if c.LimitedBy != "" {
		line = "Uses PHP " + c.Version.String() + ": composer.json allows " + c.Constraint + ", and " + c.LimitedBy + " in composer.lock needs PHP " + c.Version.String() + " or older"
	}
	return line
}

// supportedWithin lists the frankenPHPMinors a composer constraint allows.
func supportedWithin(constraint string) (allowed []phpMinor, known bool) {
	for _, m := range frankenPHPMinors {
		ok, known := composerAllows(constraint, m)
		if !known {
			return nil, false
		}
		if ok {
			allowed = append(allowed, m)
		}
	}
	return allowed, true
}

// semver is major.minor.patch; the fourth composer part is ignored.
type semver [3]int

func (a semver) less(b semver) bool {
	for i := range a {
		if a[i] != b[i] {
			return a[i] < b[i]
		}
	}
	return false
}

// span is the half-open range [lo, hi).
type span struct{ lo, hi semver }

var (
	unbounded    = span{semver{0, 0, 0}, semver{1 << 30, 0, 0}}
	reComposerOp = regexp.MustCompile(`^(\^|~|>=|<=|>|<|!=|==|=)?\s*v?(\d+|\*)(?:\.(\d+|\*))?(?:\.(\d+|\*))?(?:\.\d+)?(?:-[0-9A-Za-z.]+)?$`)
)

// composerAllows says whether some m.x release satisfies a composer version
// constraint ("^8.1", "~8.2.0 || ~8.3.0", ">=8.1 <8.4", "8.2.*", "8.1 - 8.3").
// known=false for syntax it doesn't read.
func composerAllows(constraint string, m phpMinor) (ok, known bool) {
	minor := span{semver{m.Major, m.Minor, 0}, semver{m.Major, m.Minor + 1, 0}}
	constraint = strings.ReplaceAll(constraint, "||", "|")
	for alt := range strings.SplitSeq(constraint, "|") {
		s, known := altSpan(strings.TrimSpace(alt))
		if !known {
			return false, false
		}
		if s.lo.less(minor.hi) && minor.lo.less(s.hi) && s.lo.less(s.hi) {
			ok = true
		}
	}
	return ok, true
}

// altSpan intersects the AND terms of one alternative.
func altSpan(alt string) (span, bool) {
	if alt == "" {
		return span{}, false
	}
	if lo, hi, isRange := strings.Cut(alt, " - "); isRange {
		a, ok1 := termSpan(strings.TrimSpace(lo))
		b, ok2 := termSpan(strings.TrimSpace(hi))
		if !ok1 || !ok2 {
			return span{}, false
		}
		return span{a.lo, b.hi}, true
	}
	out := unbounded
	terms := strings.FieldsFunc(alt, func(r rune) bool { return r == ' ' || r == ',' })
	for i := 0; i < len(terms); i++ {
		t := terms[i]
		// ">= 8.1": an operator written apart from its version.
		if strings.Trim(t, "^~<>=!") == "" && i+1 < len(terms) {
			t += terms[i+1]
			i++
		}
		s, ok := termSpan(t)
		if !ok {
			return span{}, false
		}
		if out.lo.less(s.lo) {
			out.lo = s.lo
		}
		if s.hi.less(out.hi) {
			out.hi = s.hi
		}
	}
	return out, true
}

// termSpan is one constraint term as a range.
func termSpan(t string) (span, bool) {
	t, _, _ = strings.Cut(t, "@") // stability flags
	if t == "*" {
		return unbounded, true
	}
	g := reComposerOp.FindStringSubmatch(t)
	if g == nil {
		return span{}, false
	}
	op := g[1]
	var v semver
	parts := 0
	wild := false
	for i, p := range g[2:5] {
		if p == "" {
			break
		}
		if p == "*" {
			wild = true
			break
		}
		v[i], _ = strconv.Atoi(p)
		parts++
	}
	// next is the first version past what v names ("8.1" → 8.2.0, "8" → 9.0.0).
	next := func() semver {
		switch parts {
		case 1:
			return semver{v[0] + 1, 0, 0}
		case 2:
			return semver{v[0], v[1] + 1, 0}
		}
		return semver{v[0], v[1], v[2] + 1}
	}
	if parts == 0 {
		return unbounded, wild && op == ""
	}
	if wild && op != "" {
		return span{}, false
	}
	switch op {
	case "^":
		switch {
		case v[0] > 0 || parts == 1:
			return span{v, semver{v[0] + 1, 0, 0}}, true
		case v[1] > 0 || parts == 2:
			return span{v, semver{0, v[1] + 1, 0}}, true
		}
		return span{v, semver{0, 0, v[2] + 1}}, true
	case "~":
		if parts == 3 {
			return span{v, semver{v[0], v[1] + 1, 0}}, true
		}
		return span{v, semver{v[0] + 1, 0, 0}}, true
	case ">=":
		return span{v, unbounded.hi}, true
	case ">": // composer pads the version with zeros: ">8.1" allows 8.1.1
		return span{semver{v[0], v[1], v[2] + 1}, unbounded.hi}, true
	case "<=":
		return span{unbounded.lo, semver{v[0], v[1], v[2] + 1}}, true
	case "<":
		return span{unbounded.lo, v}, true
	case "!=":
		return unbounded, true
	}
	// Bare or "=": a partial version names its whole minor or major (the
	// way Railpack reads require.php), a full one is exact.
	return span{v, next()}, true
}

// presentComposerPhp writes require.php = version into dir's composer.json
// for Railpack's planner, which reads the PHP version only from there, and
// returns the function that puts the original file back. The build itself
// copies the original.
func presentComposerPhp(dir string, version phpMinor) (restore func() error, err error) {
	root, err := os.OpenRoot(dir)
	if err != nil {
		return nil, err
	}
	defer func() { _ = root.Close() }()
	st, err := root.Lstat("composer.json")
	if err != nil {
		return nil, err
	}
	if !st.Mode().IsRegular() || st.Size() > maxManifestBytes {
		return nil, fmt.Errorf("composer.json is not a regular file of at most %d bytes", maxManifestBytes)
	}
	original, err := root.ReadFile("composer.json")
	if err != nil {
		return nil, err
	}
	var doc map[string]any
	if err := json.Unmarshal(original, &doc); err != nil {
		return nil, err
	}
	require, _ := doc["require"].(map[string]any)
	if require == nil {
		return nil, fmt.Errorf("composer.json has no require")
	}
	require["php"] = version.String()
	changed, err := json.Marshal(doc)
	if err != nil {
		return nil, err
	}
	if err := root.WriteFile("composer.json", changed, st.Mode().Perm()); err != nil {
		return nil, err
	}
	return func() error {
		r, err := os.OpenRoot(dir)
		if err != nil {
			return err
		}
		defer func() { _ = r.Close() }()
		return r.WriteFile("composer.json", original, st.Mode().Perm())
	}, nil
}
