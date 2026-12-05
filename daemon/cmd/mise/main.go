// Command launchroom-mise stands in for the mise binary Railpack runs while
// launchroomd plans a build (internal/build/miseshim). launchroomd links it
// at Railpack's mise path; it adds launchroom's mise settings and execs the
// real mise of the same name from miseshim.RealDir. argv only, no shell.
package main

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"

	"github.com/vantezzen/launchroom/daemon/internal/build/miseshim"
)

func main() {
	name := filepath.Base(os.Args[0])
	if !miseshim.ValidName(name) {
		fmt.Fprintf(os.Stderr, "launchroom-mise: run as %q, want mise-<version>\n", name)
		os.Exit(2)
	}
	real := filepath.Join(miseshim.RealDir, name)
	err := syscall.Exec(real, append([]string{real}, os.Args[1:]...), miseshim.Env(os.Environ())) //nolint:gosec,forbidigo // reviewed (D132): real is miseshim.RealDir plus a name checked by ValidName; argv, no shell
	fmt.Fprintf(os.Stderr, "launchroom-mise: %v\n", err)
	os.Exit(127)
}
