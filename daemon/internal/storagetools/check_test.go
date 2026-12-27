//go:build linux

package storagetools

import (
	"os"
	"path/filepath"
	"slices"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestCheckShare(t *testing.T) {
	dir := t.TempDir()
	must(t, os.WriteFile(filepath.Join(dir, checkFile), []byte("left behind"), 0o600))
	c := CheckShare(dir)
	if !c.Lock {
		t.Errorf("no locks on a local disk: %+v", c)
	}
	// Only root may give files away.
	if want := os.Getuid() == 0; want != !slices.Contains(c.Failed, state.SetupOwner) || slices.Contains(c.Failed, state.SetupNotWritable) || slices.Contains(c.Failed, state.SetupSync) {
		t.Errorf("%+v", c)
	}
	if list, _ := os.ReadDir(dir); len(list) != 0 {
		t.Errorf("left: %v", list)
	}
	if c = CheckShare(filepath.Join(dir, "gone")); !slices.Equal(c.Failed, []state.StorageSetupRefusal{state.SetupNotWritable}) || c.Message == "" {
		t.Errorf("no folder: %+v", c)
	}
	if os.Getuid() == 0 {
		return
	}
	must(t, os.Chmod(dir, 0o500)) //nolint:gosec // a folder that can't be written
	if c = CheckShare(dir); !slices.Equal(c.Failed, []state.StorageSetupRefusal{state.SetupNotWritable}) {
		t.Errorf("read-only folder: %+v", c)
	}
}
