// Package miseshim holds what launchroomd and its launchroom-mise shim share
// (docs/04 §2, D129 note). Railpack runs mise on the host side to resolve
// toolchain versions, with an environment it builds itself (only PATH and its
// own MISE_* settings) and MISE_NO_CONFIG=1, so no config file reaches it.
// launchroomd puts the shim where Railpack expects its mise binary; the shim
// adds launchroom's settings and execs the real mise.
package miseshim

import (
	"regexp"
	"slices"
	"strings"
)

// BinaryName is the shim binary shipped next to launchroomd (build.sh).
const BinaryName = "launchroom-mise"

// RealDir holds the real mise binary, under the name Railpack gives it
// ("mise-<version>"). It sits beside Railpack's own install dir.
const RealDir = "/tmp/railpack/mise-bin"

// Settings are added to every mise call that doesn't set them already.
//
// MISE_PYTHON_COMPILE=0: resolve Python against the precompiled builds
// (python-build-standalone). Unset, mise lists versions with pyenv's
// python-build, a bash script, and launchroomd's image (distroless) and the
// dev servers have no bash, so every Python app failed to plan. The build
// container installs precompiled Python too (Railpack sets python.compile =
// false in its mise.toml), so the version planned is the version installed.
var Settings = []string{"MISE_PYTHON_COMPILE=0"}

var binaryName = regexp.MustCompile(`^mise-[0-9]+\.[0-9]+\.[0-9]+$`)

// ValidName reports whether name is a mise binary name Railpack uses.
func ValidName(name string) bool { return binaryName.MatchString(name) }

// Env returns environ with Settings added; a variable already set wins.
func Env(environ []string) []string {
	out := slices.Clone(environ)
	for _, kv := range Settings {
		key := kv[:strings.IndexByte(kv, '=')+1]
		if !slices.ContainsFunc(environ, func(e string) bool { return strings.HasPrefix(e, key) }) {
			out = append(out, kv)
		}
	}
	return out
}
