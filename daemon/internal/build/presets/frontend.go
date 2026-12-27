package presets

import (
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// RailpackPackages is Railpack's list of extra mise packages ("node@24 jq").
const RailpackPackages = "RAILPACK_PACKAGES"

// MergePackages adds the packages of a preset to the user's own list, whose
// versions win.
func MergePackages(own, preset string) string {
	name := func(pkg string) string {
		n, _, _ := strings.Cut(pkg, "@")
		return n
	}
	out := strings.Fields(own)
	for _, pkg := range strings.Fields(preset) {
		if !slices.ContainsFunc(out, func(have string) bool { return name(have) == name(pkg) }) {
			out = append(out, pkg)
		}
	}
	return strings.Join(out, " ")
}

// defaultFrontendNode builds the assets of apps that name no Node.js version.
const defaultFrontendNode = "24"

// frontendManager is how one package manager installs the asset build's packages.
type frontendManager struct {
	lockfiles []string
	// tool is the mise package besides Node.js ("" for npm, which comes with it).
	tool           string
	defaultVersion string
	install        string
	run            string
	cacheName      string
	cacheDir       string
}

// Development dependencies are asked for by name: a NODE_ENV=production build
// variable would leave out Vite.
var (
	npmManager      = frontendManager{install: "npm ci --include=dev", run: "npm run build", cacheName: "npm-install", cacheDir: "/root/.npm"}
	npmNoLock       = frontendManager{install: "npm install --include=dev", run: "npm run build", cacheName: "npm-install", cacheDir: "/root/.npm"}
	frontendOthers  = []frontendManager{pnpmManager, yarnManager, bunManager}
	pnpmManager     = frontendManager{lockfiles: []string{"pnpm-lock.yaml"}, tool: "pnpm", defaultVersion: "10", install: "pnpm install --frozen-lockfile --prod=false --store-dir /root/.pnpm-store", run: "pnpm run build", cacheName: "frontend-pnpm", cacheDir: "/root/.pnpm-store"}
	yarnManager     = frontendManager{lockfiles: []string{"yarn.lock"}, tool: "yarn", defaultVersion: "1", install: "yarn install --frozen-lockfile --production=false", run: "yarn run build"}
	bunManager      = frontendManager{lockfiles: []string{"bun.lock", "bun.lockb"}, tool: "bun", defaultVersion: "latest", install: "bun install --frozen-lockfile", run: "bun run build", cacheName: "bun-install", cacheDir: "/root/.bun/install/cache"}
	reManagerField  = regexp.MustCompile(`^(npm|pnpm|yarn|bun)@(\d+(?:\.\d+){0,2})(?:\+.*)?$`)
	reFirstVersion  = regexp.MustCompile(`\d+`)
	frontendScripts = []string{"preinstall", "install", "postinstall", "prepare"}
)

// frontend returns the asset build of a server app with a package.json and a
// "build" script, and the mise packages it needs; nil when it has none.
func frontend(f Facts, output string) (*FrontendBuild, []string) {
	pkg := f.PackageJSON
	if pkg == nil || pkg.Scripts["build"] == "" {
		return nil, nil
	}
	m := npmNoLock
	if f.Files["package-lock.json"] || f.Files["npm-shrinkwrap.json"] {
		m = npmManager
	} else {
	find:
		for _, other := range frontendOthers {
			for _, lock := range other.lockfiles {
				if f.Files[lock] {
					m = other
					break find
				}
			}
		}
	}
	packages := []string{"node@" + frontendNode(pkg.NodeEngine)}
	if m.tool != "" {
		version := m.defaultVersion
		if field := reManagerField.FindStringSubmatch(pkg.PackageManager); field != nil && field[1] == m.tool {
			version = field[2]
			// Yarn 2 and later renamed the flag and always install everything.
			if m.tool == "yarn" && !strings.HasPrefix(version, "1") {
				m.install = "yarn install --immutable"
			}
		}
		packages = append(packages, m.tool+"@"+version)
	}
	b := &FrontendBuild{Install: m.install, Build: m.run, CacheName: m.cacheName, CacheDir: m.cacheDir, Output: output}
	for _, script := range frontendScripts {
		if pkg.Scripts[script] != "" {
			return b, packages
		}
	}
	b.Manifests = []string{"package.json"}
	for _, file := range []string{"package-lock.json", "npm-shrinkwrap.json", "pnpm-lock.yaml", "pnpm-workspace.yaml", "yarn.lock", "bun.lock", "bun.lockb", ".npmrc"} {
		if f.Files[file] {
			b.Manifests = append(b.Manifests, file)
		}
	}
	return b, packages
}

// frontendNode picks the Node.js major for an engines.node range: the
// default when the range admits it, else the first major it names. The
// range's exact lower bounds don't matter, since a major resolves to its
// newest release.
func frontendNode(engines string) string {
	want, _ := strconv.Atoi(defaultFrontendNode)
	first := ""
	for alternative := range strings.SplitSeq(engines, "||") {
		alternative = strings.TrimSpace(alternative)
		major := reFirstVersion.FindString(alternative)
		if major == "" {
			continue
		}
		n, err := strconv.Atoi(major)
		if err != nil || n > 999 {
			continue
		}
		if n == want && !strings.HasPrefix(alternative, "<") || strings.HasPrefix(alternative, ">") && n < want && !strings.Contains(alternative, "<") {
			return defaultFrontendNode
		}
		if first == "" && !strings.HasPrefix(alternative, "<") {
			first = strconv.Itoa(n)
		}
	}
	if first == "" {
		return defaultFrontendNode
	}
	return first
}
