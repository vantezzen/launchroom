package build

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	rpmise "github.com/railwayapp/railpack/core/mise"

	"github.com/vantezzen/launchroom/daemon/internal/build/miseshim"
)

// errNoMiseShim: launchroom-mise isn't next to this executable (unit tests).
var errNoMiseShim = errors.New("launchroom-mise not found next to launchroomd")

// miseSetup is where Railpack looks for mise and where the real binary goes.
type miseSetup struct {
	railpackDir string // rpmise.InstallDir
	realDir     string // miseshim.RealDir
	name        string // mise-<version>, Railpack's binary name
	shim        string // the launchroom-mise binary
	// download installs the real mise into dir (Railpack's own installer).
	download func(dir string) error
}

func defaultMiseSetup() miseSetup {
	s := miseSetup{
		railpackDir: rpmise.InstallDir,
		realDir:     miseshim.RealDir,
		name:        "mise-" + strings.TrimSpace(rpmise.Version),
		download: func(dir string) error {
			_, err := rpmise.New(dir)
			return err
		},
	}
	if exe, err := os.Executable(); err == nil {
		s.shim = filepath.Join(filepath.Dir(exe), miseshim.BinaryName)
	}
	return s
}

// prepare links Railpack's mise path to the shim, so Railpack's host-side
// mise calls get launchroom's settings (miseshim.Settings). A mise binary
// Railpack downloaded before becomes the real one; otherwise Railpack's
// installer fetches it into realDir. Cheap when everything is in place.
// Callers hold railpackMu.
func (s miseSetup) prepare() error {
	if fi, err := os.Stat(s.shim); s.shim == "" || err != nil || !fi.Mode().IsRegular() {
		return errNoMiseShim
	}
	link := filepath.Join(s.railpackDir, s.name)
	real := filepath.Join(s.realDir, s.name)
	if err := os.MkdirAll(s.realDir, 0o750); err != nil {
		return err
	}
	if fi, err := os.Lstat(link); err == nil && fi.Mode().IsRegular() {
		if _, err := os.Stat(real); err != nil {
			if err := os.Rename(link, real); err != nil {
				return fmt.Errorf("keep the downloaded mise: %w", err)
			}
		}
	}
	if fi, err := os.Stat(real); err != nil || !fi.Mode().IsRegular() {
		if err := s.download(s.realDir); err != nil {
			return fmt.Errorf("install mise: %w", err)
		}
	}
	if target, err := os.Readlink(link); err == nil && target == s.shim {
		return nil
	}
	if err := os.MkdirAll(s.railpackDir, 0o750); err != nil {
		return err
	}
	tmp := link + ".launchroom"
	_ = os.Remove(tmp)
	if err := os.Symlink(s.shim, tmp); err != nil {
		return err
	}
	return os.Rename(tmp, link)
}
