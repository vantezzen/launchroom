package presets

import (
	"bufio"
	"io/fs"
	"path"
	"regexp"
	"strings"
)

// Composer packages that start Node.js in the running app.
var phpNodePackages = []string{
	"spatie/browsershot", "spatie/shiki-php", "spatie/mjml-php", "spatie/laravel-mjml", "spatie/laravel-pdf",
	"spatie/laravel-screenshot", "nesk/puphpeteer", "zoon/puphpeteer", "playwright-php/playwright", "notfloran/mjml-bundle",
}

var (
	// PHP code that starts Node.js or reads files of npm packages.
	rePHPNode = regexp.MustCompile(`(?i)node_modules|\bnpx\b|\bnpm\b|\bpnpm\b|\byarn\b|\bbun\b|\bnode\s|["'/]node["']|puppeteer|playwright|browsershot`)
	// A command that needs Node.js, or the build of a server-rendered frontend.
	reNodeCommand = regexp.MustCompile(`(?i)(^|[\s;&|/"'])(node|nodejs|npm|npx|pnpm|yarn|bun|bunx|tsx|laravel-echo-server|pm2)(\s|$|["';&|])|ssr`)
	reSSR         = regexp.MustCompile(`(?i)ssr`)
	// package.json scripts that only run while developing or building.
	reNodeDevScript = regexp.MustCompile(`(?i)^(pre|post)?(dev|build|watch|hot|prod|production|development|lint|format|fmt|types?|typecheck|check|test|prepare|install|pack|publish|clean|ci|storybook)`)
)

// phpNodeScan bounds the scan; a larger app keeps Node.js.
const phpNodeScan = 4000

// phpNeedsNode reports whether a PHP app may run Node.js, or read
// node_modules, after its frontend is built. In doubt it says yes: a
// missing Node.js breaks an app, an unused one only costs time.
func phpNeedsNode(fsys fs.FS, f Facts) bool {
	if f.PackageJSON == nil {
		return true
	}
	for name, command := range f.PackageJSON.Scripts {
		if name == "build" && reSSR.MatchString(command) {
			return true
		}
		if !reNodeDevScript.MatchString(name) && reNodeCommand.MatchString(command) {
			return true
		}
	}
	if s, ok := readSmall(fsys, "Procfile"); ok && reNodeCommand.MatchString(s) {
		return true
	}
	for _, name := range phpNodePackages {
		if f.ComposerRequire[name] {
			return true
		}
	}
	if composerLockHas(fsys, phpNodePackages) {
		return true
	}
	files, needs := 0, false
	for _, dir := range []string{"app", "src", "bootstrap", "config", "routes", "database", "resources/views", "templates", "packages", "modules", "Modules"} {
		_ = fs.WalkDir(fsys, dir, func(p string, d fs.DirEntry, err error) error {
			if err != nil {
				return nil //nolint:nilerr // a missing folder has no code
			}
			if d.IsDir() {
				if d.Name() == "node_modules" || d.Name() == "vendor" {
					return fs.SkipDir
				}
				return nil
			}
			// Inertia's own config names Node.js as its default runtime;
			// whether it renders on the server shows in the build script.
			if ext := path.Ext(p); !d.Type().IsRegular() || ext != ".php" && ext != ".twig" && ext != ".yaml" && ext != ".yml" || p == "config/inertia.php" {
				return nil
			}
			if files++; files > phpNodeScan {
				needs = true
				return fs.SkipAll
			}
			if s, ok := readSmall(fsys, p); ok && rePHPNode.MatchString(stripPHPComments(s)) {
				needs = true
				return fs.SkipAll
			}
			return nil
		})
		if needs {
			return true
		}
	}
	return false
}

// CommandsNeedNode reports whether the project's own commands ask for Node.js
// in the running app: a build for server-side rendering, or a start command
// that runs it.
func CommandsNeedNode(build, start string) bool {
	return reSSR.MatchString(build) || reNodeCommand.MatchString(start)
}

// composerLockHas reports whether composer.lock installs one of the packages.
func composerLockHas(fsys fs.FS, names []string) bool {
	file, err := fsys.Open("composer.lock")
	if err != nil {
		return false
	}
	defer func() { _ = file.Close() }()
	if st, err := file.Stat(); err != nil || !st.Mode().IsRegular() {
		return false
	}
	sc := bufio.NewScanner(file)
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	for sc.Scan() {
		name, ok := strings.CutPrefix(strings.TrimSpace(sc.Text()), `"name": "`)
		if !ok {
			continue
		}
		name, _, _ = strings.Cut(name, `"`)
		for _, want := range names {
			if name == want {
				return true
			}
		}
	}
	return sc.Err() != nil
}
