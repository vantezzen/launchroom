package build

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"testing/fstest"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestAppSubfolders(t *testing.T) {
	fsys := fstest.MapFS{
		"README.md":                   {Data: []byte("hi")},
		"web/package.json":            {Data: []byte("{}")},
		"apps/api/requirements.txt":   {Data: []byte("flask")},
		"node_modules/x/package.json": {Data: []byte("{}")},
		".github/workflows/ci.yml":    {Data: []byte("")},
		"docs/index.html":             {Data: []byte("")},
		"a/b/c/package.json":          {Data: []byte("{}")},
	}
	got := appSubfolders(fsys)
	want := []subfolderApp{{Dir: "web", Marker: "package.json"}, {Dir: "apps/api", Marker: "requirements.txt"}}
	if len(got) != len(want) {
		t.Fatalf("appSubfolders = %+v", got)
	}
	for i := range want {
		if got[i] != want[i] {
			t.Fatalf("appSubfolders[%d] = %+v, want %+v", i, got[i], want[i])
		}
	}
}

func TestBeginnerSubfolderFixture(t *testing.T) {
	dir := filepath.Join("..", "..", "..", "dev", "fixtures", "beginner-subfolder")
	if _, err := os.Stat(dir); err != nil {
		t.Skip("fixture not available")
	}
	got := appSubfolders(os.DirFS(dir))
	if len(got) != 1 || got[0] != (subfolderApp{Dir: "web", Marker: "package.json"}) {
		t.Fatalf("appSubfolders = %+v", got)
	}
}

func TestCannotPlan(t *testing.T) {
	e := cannotPlan("Detected Python\nfailed to get latest version for package `python` after trying versions: 3.13: failed to run mise command", nil)
	if e.Class != state.FailureTransient || !e.Retryable() || e.Hints[0].Code != state.HintToolchainVersion || !strings.Contains(e.Hints[0].Message, "python") {
		t.Fatalf("toolchain: %+v", e)
	}
	e = cannotPlan("Railpack could not determine how to build the app.", []subfolderApp{{Dir: "web", Marker: "package.json"}})
	if e.Class != state.FailurePlan || len(e.Hints) != 2 || e.Hints[0].Code != state.HintRailpackCannotPlan || e.Hints[1].Code != state.HintAppInSubfolder {
		t.Fatalf("subfolder: %+v", e)
	}
	if e := cannotPlan("Railpack could not determine how to build the app.", nil); len(e.Hints) != 1 {
		t.Fatalf("plain: %+v", e.Hints)
	}
}
