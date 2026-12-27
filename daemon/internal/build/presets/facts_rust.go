package presets

import (
	"bufio"
	"io/fs"
	"regexp"
	"strings"
)

// RustFacts are read from Cargo.toml.
type RustFacts struct {
	// Deps are the [dependencies] crate names.
	Deps map[string]bool
	// Package is the [package] name, which names the binary of src/main.rs.
	Package string
	// Laravel are the facts of a Laravel Rust app.
	Laravel CompiledLaravelFacts
}

var (
	// `rocket = "0.5"`, `laravel-rust.workspace = true`.
	reCargoDep         = regexp.MustCompile(`^([A-Za-z0-9_-]+)\s*(?:\.\s*[A-Za-z-]+\s*)?=`)
	reCargoPackageName = regexp.MustCompile(`^name\s*=\s*["']([A-Za-z0-9_-]+)["']`)
	reLaravelRustDB    = regexp.MustCompile(`["']database-(postgres|mysql|sqlite)["']`)
	reLaravelRustUp    = regexp.MustCompile(`\.health\(\s*"(/?[A-Za-z0-9/_.-]+)"\s*\)`)
)

func gatherRust(fsys fs.FS, f *Facts) {
	s, ok := readSmall(fsys, "Cargo.toml")
	if !ok {
		return
	}
	f.Rust.Deps = map[string]bool{}
	section := ""
	sc := bufio.NewScanner(strings.NewReader(s))
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if strings.HasPrefix(line, "[") {
			section = line
			if strings.HasPrefix(line, "[dependencies.") {
				f.Rust.Deps[strings.TrimSuffix(strings.TrimPrefix(line, "[dependencies."), "]")] = true
			}
			continue
		}
		switch section {
		case "[dependencies]":
			if m := reCargoDep.FindStringSubmatch(line); m != nil {
				f.Rust.Deps[m[1]] = true
			}
		case "[package]":
			if m := reCargoPackageName.FindStringSubmatch(line); m != nil {
				f.Rust.Package = m[1]
			}
		}
	}
	if !f.Rust.Deps["laravel-rust"] {
		return
	}
	var drivers []string
	for _, m := range reLaravelRustDB.FindAllStringSubmatch(s, -1) {
		drivers = append(drivers, m[1])
	}
	f.Rust.Laravel = gatherCompiledLaravel(fsys, "src/app.rs", reLaravelRustUp, drivers)
}
