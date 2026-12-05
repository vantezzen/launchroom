package build

import (
	"errors"
	"os"
	"path/filepath"
	"testing"
)

func newMiseSetup(t *testing.T) (miseSetup, *int) {
	t.Helper()
	root := t.TempDir()
	shim := filepath.Join(root, "bin", "launchroom-mise")
	if err := os.MkdirAll(filepath.Dir(shim), 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(shim, []byte("shim"), 0o755); err != nil {
		t.Fatal(err)
	}
	downloads := 0
	s := miseSetup{
		railpackDir: filepath.Join(root, "mise"),
		realDir:     filepath.Join(root, "mise-bin"),
		name:        "mise-2026.10.8",
		shim:        shim,
	}
	s.download = func(dir string) error {
		downloads++
		return os.WriteFile(filepath.Join(dir, s.name), []byte("real"), 0o755)
	}
	return s, &downloads
}

func TestMiseSetupLinksShimAndDownloadsOnce(t *testing.T) {
	s, downloads := newMiseSetup(t)
	for range 2 {
		if err := s.prepare(); err != nil {
			t.Fatal(err)
		}
	}
	if *downloads != 1 {
		t.Fatalf("downloads = %d, want 1", *downloads)
	}
	if target, err := os.Readlink(filepath.Join(s.railpackDir, s.name)); err != nil || target != s.shim {
		t.Fatalf("link = %q, %v", target, err)
	}
}

func TestMiseSetupKeepsRailpacksDownload(t *testing.T) {
	s, downloads := newMiseSetup(t)
	if err := os.MkdirAll(s.railpackDir, 0o750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(s.railpackDir, s.name), []byte("downloaded"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := s.prepare(); err != nil {
		t.Fatal(err)
	}
	if *downloads != 0 {
		t.Fatal("re-downloaded a mise Railpack already had")
	}
	if b, _ := os.ReadFile(filepath.Join(s.realDir, s.name)); string(b) != "downloaded" {
		t.Fatalf("real mise = %q", b)
	}
}

func TestMiseSetupWithoutShim(t *testing.T) {
	s, _ := newMiseSetup(t)
	s.shim = filepath.Join(t.TempDir(), "missing")
	if err := s.prepare(); !errors.Is(err, errNoMiseShim) {
		t.Fatalf("prepare = %v", err)
	}
}
