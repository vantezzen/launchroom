package presets

import (
	"bufio"
	"io/fs"
	"path"
	"regexp"
	"slices"
	"strings"
)

// GoFacts are read from go.mod.
type GoFacts struct {
	// Requires are the module paths of the require directives, without the
	// ones marked "// indirect".
	Requires map[string]bool
	// Laravel are the facts of a Laravel Go app.
	Laravel CompiledLaravelFacts
}

// CompiledLaravelFacts are what Laravel Rust and Laravel Go share: both
// compile to one binary with the framework's commands in it.
type CompiledLaravelFacts struct {
	// HealthPath is the health route from the bootstrap file ("" when it sets none).
	HealthPath string
	// Database is the app's database driver: postgres, mysql, sqlite, or ""
	// when it has none.
	Database string
	// Migrations says database/migrations exists.
	Migrations bool
	// Uploads says the source stores files on a local disk.
	Uploads bool
}

var (
	reLaravelGoDB = regexp.MustCompile(`"go\.laravel\.com/db/(postgres|mysql|sqlite)"`)
	reLaravelGoUp = regexp.MustCompile(`\bHealth:\s*"(/?[A-Za-z0-9/_.-]+)"`)
)

func gatherGo(fsys fs.FS, f *Facts) {
	s, ok := readSmall(fsys, "go.mod")
	if !ok {
		return
	}
	f.Go.Requires = map[string]bool{}
	in := false
	sc := bufio.NewScanner(strings.NewReader(s))
	for sc.Scan() {
		line, comment, _ := strings.Cut(sc.Text(), "//")
		line = strings.TrimSpace(line)
		if in && line == ")" {
			in = false
			continue
		}
		if rest, ok := strings.CutPrefix(line, "require"); ok {
			if line = strings.TrimSpace(rest); line == "(" {
				in = true
				continue
			}
		} else if !in {
			continue
		}
		if fields := strings.Fields(line); len(fields) == 2 && strings.TrimSpace(comment) != "indirect" {
			f.Go.Requires[strings.Trim(fields[0], `"`)] = true
		}
	}
	if !f.Go.Requires["go.laravel.com"] {
		return
	}
	var drivers []string
	if s, ok := readSmall(fsys, "bootstrap/app.go"); ok {
		for _, m := range reLaravelGoDB.FindAllStringSubmatch(s, -1) {
			drivers = append(drivers, m[1])
		}
	}
	f.Go.Laravel = gatherCompiledLaravel(fsys, "bootstrap/app.go", reLaravelGoUp, drivers)
}

func gatherCompiledLaravel(fsys fs.FS, bootstrap string, health *regexp.Regexp, drivers []string) CompiledLaravelFacts {
	var l CompiledLaravelFacts
	if s, ok := readSmall(fsys, bootstrap); ok {
		if m := health.FindStringSubmatch(s); m != nil {
			l.HealthPath = "/" + strings.Trim(m[1], "/")
		}
	}
	// SQLite only counts when it is the only driver: apps often add it for tests.
	for _, driver := range []string{"postgres", "mysql", "sqlite"} {
		if slices.Contains(drivers, driver) {
			l.Database = driver
			break
		}
	}
	if st, err := fs.Stat(fsys, "database/migrations"); err == nil && st.IsDir() {
		l.Migrations = true
	}
	l.Uploads = storesUploads(fsys)
	return l
}

// reCompiledUpload matches the calls that write to a local disk: Go's
// storage.Put(…) and storage.Use("public"), Rust's storage::put(…),
// disk("public") and file.store("avatars"). Another disk is a bucket.
var reCompiledUpload = regexp.MustCompile(`\bstorage(?:\.|::)[Pp]ut[A-Za-z_]*\(|\bstorage\.Use\(\s*"(?:public|local)"|\bdisk\(\s*"(?:public|local)"|\.store(?:_as)?\(\s*"`)

func storesUploads(fsys fs.FS) bool {
	found, files := false, 0
	_ = fs.WalkDir(fsys, ".", func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil //nolint:nilerr // best effort: skip unreadable entries
		}
		if d.IsDir() {
			if p != "." && (slices.Contains(skippedDirs, d.Name()) || d.Name() == "target" || d.Name() == "tests" || strings.HasPrefix(d.Name(), ".") || strings.Count(p, "/") >= maxScanDepth) {
				return fs.SkipDir
			}
			return nil
		}
		ext := path.Ext(p)
		if !d.Type().IsRegular() || (ext != ".go" && ext != ".rs") || strings.HasSuffix(p, "_test.go") {
			return nil
		}
		if files++; files > maxSourceFiles {
			return fs.SkipAll
		}
		if s, ok := readSmall(fsys, p); ok && reCompiledUpload.MatchString(s) {
			found = true
			return fs.SkipAll
		}
		return nil
	})
	return found
}
