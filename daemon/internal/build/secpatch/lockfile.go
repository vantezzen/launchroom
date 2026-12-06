package secpatch

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"strings"
)

// lockKind is a lockfile format launchroom can patch.
type lockKind string

const (
	lockNpm      lockKind = "npm"       // package-lock.json v2/v3
	lockPnpm     lockKind = "pnpm"      // pnpm-lock.yaml v6/v9
	lockYarn1    lockKind = "yarn1"     // yarn.lock of yarn 1
	lockBerry    lockKind = "yarnberry" // yarn.lock of yarn 2+
	lockComposer lockKind = "composer"  // composer.lock
)

// lockfileName is the file of each kind, relative to the install root.
var lockfileName = map[lockKind]string{
	lockNpm: "package-lock.json", lockPnpm: "pnpm-lock.yaml", lockYarn1: "yarn.lock", lockBerry: "yarn.lock", lockComposer: "composer.lock",
}

// errUnsupportedLock: a lockfile format launchroom doesn't patch (npm
// lockfile v1, pnpm lockfile v5).
var errUnsupportedLock = errors.New("unsupported lockfile version")

// locked is one entry of a package in a lockfile.
type locked struct {
	version string
	// descriptors are the yarn descriptors that resolve to this entry
	// ("nanoid@npm:^3.3.6").
	descriptors []string
	// root: npm's top-level node_modules/<name>.
	root bool
	// patched: a yarn patch: protocol entry (the app patches the package itself).
	patched bool
}

// readLock returns the entries of the asked names.
func readLock(kind lockKind, data []byte, names map[string]bool) (map[string][]locked, error) {
	out := map[string][]locked{}
	add := func(name string, l locked) {
		if names[name] {
			out[name] = append(out[name], l)
		}
	}
	switch kind {
	case lockNpm:
		var doc struct {
			LockfileVersion int `json:"lockfileVersion"`
			Packages        map[string]struct {
				Version string `json:"version"`
				Link    bool   `json:"link"`
			} `json:"packages"`
		}
		if err := json.Unmarshal(data, &doc); err != nil {
			return nil, err
		}
		if doc.LockfileVersion < 2 || doc.Packages == nil {
			return nil, errUnsupportedLock
		}
		for key, p := range doc.Packages {
			i := strings.LastIndex(key, "node_modules/")
			if i < 0 || p.Link || p.Version == "" {
				continue
			}
			name := key[i+len("node_modules/"):]
			add(name, locked{version: p.Version, root: key == "node_modules/"+name})
		}
	case lockPnpm:
		if err := readPnpm(data, add); err != nil {
			return nil, err
		}
	case lockYarn1, lockBerry:
		readYarn(data, kind == lockBerry, add)
	case lockComposer:
		var doc struct {
			Packages    []struct{ Name, Version string } `json:"packages"`
			PackagesDev []struct{ Name, Version string } `json:"packages-dev"`
		}
		if err := json.Unmarshal(data, &doc); err != nil {
			return nil, err
		}
		for _, p := range append(doc.Packages, doc.PackagesDev...) {
			add(strings.ToLower(p.Name), locked{version: p.Version})
		}
	}
	return out, nil
}

// readPnpm reads the keys of the packages: section ("  nanoid@3.3.8:",
// "  '@scope/name@1.0.0':", v6 "  /nanoid@3.3.8:", with peer suffixes).
func readPnpm(data []byte, add func(string, locked)) error {
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 64*1024), 4*1024*1024)
	inPackages, sawVersion := false, false
	for sc.Scan() {
		line := sc.Text()
		if v, ok := strings.CutPrefix(line, "lockfileVersion:"); ok {
			v = strings.Trim(strings.TrimSpace(v), `'"`)
			if !strings.HasPrefix(v, "6") && !strings.HasPrefix(v, "9") {
				return errUnsupportedLock
			}
			sawVersion = true
			continue
		}
		if line == "" {
			continue
		}
		if line[0] != ' ' {
			inPackages = strings.HasPrefix(line, "packages:")
			continue
		}
		if !inPackages || !strings.HasPrefix(line, "  ") || strings.HasPrefix(line, "   ") || !strings.HasSuffix(line, ":") {
			continue
		}
		key := strings.TrimSuffix(strings.TrimSpace(line), ":")
		key = strings.Trim(key, `'"`)
		key = strings.TrimPrefix(key, "/")
		if i := strings.IndexByte(key, '('); i >= 0 {
			key = key[:i]
		}
		at := strings.LastIndexByte(key, '@')
		if at <= 0 {
			continue
		}
		add(key[:at], locked{version: key[at+1:]})
	}
	if !sawVersion {
		return errUnsupportedLock
	}
	return sc.Err()
}

// readYarn reads yarn.lock entries: a header of descriptors, then a
// version line (yarn 1: `  version "3.3.8"`, berry: `  version: 3.3.8`).
func readYarn(data []byte, berry bool, add func(string, locked)) {
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 64*1024), 4*1024*1024)
	var descriptors []string
	for sc.Scan() {
		line := sc.Text()
		if line == "" || line[0] == '#' {
			continue
		}
		if line[0] != ' ' {
			descriptors = nil
			if !strings.HasSuffix(line, ":") {
				continue
			}
			for d := range strings.SplitSeq(strings.TrimSuffix(line, ":"), ",") {
				if d = strings.Trim(strings.TrimSpace(d), `"`); d != "" {
					descriptors = append(descriptors, d)
				}
			}
			continue
		}
		v, ok := strings.CutPrefix(line, "  version ")
		if berry {
			v, ok = strings.CutPrefix(line, "  version: ")
		}
		if !ok || len(descriptors) == 0 {
			continue
		}
		v = strings.Trim(strings.TrimSpace(v), `"`)
		byName := map[string][]string{}
		patched := map[string]bool{}
		for _, d := range descriptors {
			name, proto := yarnName(d, berry)
			if name == "" {
				continue
			}
			switch proto {
			case "npm", "":
				byName[name] = append(byName[name], d)
			case "patch":
				patched[name] = true
			}
		}
		for name, ds := range byName {
			add(name, locked{version: v, descriptors: ds})
		}
		for name := range patched {
			if _, ok := byName[name]; !ok {
				add(name, locked{version: v, patched: true})
			}
		}
		descriptors = nil
	}
}

// yarnName splits a descriptor: yarn 1 "nanoid@^3.3.6" → nanoid; berry
// "nanoid@npm:^3.3.6" → nanoid, npm; "nanoid@patch:…" → nanoid, patch.
func yarnName(d string, berry bool) (name, proto string) {
	at := strings.IndexByte(d[min(1, len(d)):], '@')
	if at < 0 {
		return "", ""
	}
	at++
	name, rest := d[:at], d[at+1:]
	if !berry {
		return name, ""
	}
	p, _, ok := strings.Cut(rest, ":")
	if !ok {
		return name, "npm"
	}
	return name, p
}
