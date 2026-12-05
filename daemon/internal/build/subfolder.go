package build

import (
	"io/fs"
	"path"
	"slices"
	"strings"
)

// appMarkers are files that say "an app starts here", in the order a hint
// names them.
var appMarkers = []string{
	"package.json", "requirements.txt", "pyproject.toml", "Pipfile", "composer.json", "Gemfile",
	"go.mod", "Cargo.toml", "mix.exs", "deno.json", "Dockerfile", "index.html",
}

// skipFolders never hold the app people mean to deploy.
var skipFolders = map[string]bool{
	"node_modules": true, "vendor": true, "docs": true, "doc": true, "test": true, "tests": true,
	"examples": true, "example": true, "fixtures": true, "dist": true, "build": true, "target": true,
}

// maxRootCandidates bounds BuildSummary.rootCandidates.
const maxRootCandidates = 8

// subfolderApp is a folder below the app directory that looks like an app.
type subfolderApp struct {
	Dir    string // slash-separated, relative to the app directory
	Marker string // the file that gave it away
}

// appSubfolders lists folders one or two levels below the root of fsys that
// hold an app marker, nearest first, at most maxRootCandidates. It reads
// directory listings only (fsys is the checkout's os.Root).
func appSubfolders(fsys fs.FS) []subfolderApp {
	var out []subfolderApp
	var walk func(dir string, depth int)
	walk = func(dir string, depth int) {
		entries, err := fs.ReadDir(fsys, dir)
		if err != nil {
			return
		}
		var next []string
		for _, e := range entries {
			name := e.Name()
			if !e.IsDir() || strings.HasPrefix(name, ".") || skipFolders[strings.ToLower(name)] {
				continue
			}
			sub := path.Join(dir, name)
			if marker := markerIn(fsys, sub); marker != "" {
				out = append(out, subfolderApp{Dir: sub, Marker: marker})
				continue
			}
			next = append(next, sub)
		}
		if depth < 2 {
			for _, sub := range next {
				walk(sub, depth+1)
			}
		}
	}
	walk(".", 1)
	slices.SortStableFunc(out, func(a, b subfolderApp) int {
		return strings.Count(a.Dir, "/") - strings.Count(b.Dir, "/")
	})
	if len(out) > maxRootCandidates {
		out = out[:maxRootCandidates]
	}
	return out
}

func markerIn(fsys fs.FS, dir string) string {
	for _, m := range appMarkers {
		if fi, err := fs.Stat(fsys, path.Join(dir, m)); err == nil && fi.Mode().IsRegular() {
			return m
		}
	}
	return ""
}
