package presets

import (
	"bufio"
	"encoding/json"
	"io/fs"
	"path"
	"regexp"
	"slices"
	"strconv"
	"strings"
)

// DjangoFacts are found in the project's settings module.
type DjangoFacts struct {
	// Project is the package containing settings.py ("mysite").
	Project string
	// WSGI and ASGI are WSGI_APPLICATION / ASGI_APPLICATION ("mysite.wsgi.application").
	WSGI       string
	ASGI       string
	StaticRoot bool
	// SecretKeyEnv is the variable SECRET_KEY is read from ("DJANGO_SECRET_KEY"), if the settings read it from the environment.
	SecretKeyEnv string
	// SettingsModule is the default DJANGO_SETTINGS_MODULE of the WSGI/ASGI
	// module (the production entry point), else of manage.py.
	SettingsModule string
	// AllowedHostsEnv and CSRFOriginsEnv are the variables ALLOWED_HOSTS and
	// CSRF_TRUSTED_ORIGINS are read from, if the settings read them from the environment.
	AllowedHostsEnv string
	CSRFOriginsEnv  string
	// AllowedHostsAny is set when ALLOWED_HOSTS is ["*"].
	AllowedHostsAny bool
	// WhiteNoise is set when the settings already mention whitenoise.
	WhiteNoise bool
	// RemoteStatic is set when static files go to a storage backend (django-storages).
	RemoteStatic bool
	// DatabaseURLEnv is the variable a database URL is read from without a
	// default (django-environ's env.db("DATABASE_URL")), which a build
	// doesn't have.
	DatabaseURLEnv string
	// SQLite is set when a database uses the sqlite3 engine; SQLiteDir is
	// the folder of its file relative to BASE_DIR ("" for BASE_DIR itself).
	SQLite    bool
	SQLiteDir string
}

// PythonApp is an app object like `app = FastAPI()` in a module.
type PythonApp struct {
	File      string // "app/main.py"
	Variable  string // "app"
	Framework string // "fastapi", "flask", "litestar"
}

var (
	reReqLine    = regexp.MustCompile(`^\s*([A-Za-z0-9][A-Za-z0-9._-]*)\s*(?:\[([A-Za-z0-9_,\s-]+)\])?\s*([<>=!~][^;#\\]*)?`)
	rePyprojDeps = regexp.MustCompile(`["']([A-Za-z0-9][A-Za-z0-9._-]*)(?:\[([A-Za-z0-9_,\s-]+)\])?\s*([<>=!~][^;"']*)?(?:;[^"']*)?["']`)
	rePipfileDep = regexp.MustCompile(`^\s*["']?([A-Za-z0-9][A-Za-z0-9._-]*)["']?\s*=`)
	// The version of a poetry or Pipfile entry: `= "^23.0"` or `= {version = "==23.0.0", …}`.
	reTOMLVersion = regexp.MustCompile(`=\s*(?:"([^"]*)"|'([^']*)'|\{[^}]*\bversion\s*=\s*["']([^"']*)["'])`)
	// A package of uv.lock or poetry.lock: name and version are its first two keys.
	reLockPackage = regexp.MustCompile(`(?m)^\[\[package\]\]\s*\nname\s*=\s*"([^"]+)"\s*\nversion\s*=\s*"([^"]+)"`)
)

var rePEP503 = regexp.MustCompile(`[-_.]+`)

// PythonName normalises a Python package name (PEP 503: runs of "-", "_"
// and "." become one "-", lower case), so "Django_Rest.Framework" and
// "django-rest-framework" are the same package.
func PythonName(n string) string {
	return strings.ToLower(rePEP503.ReplaceAllString(strings.TrimSpace(n), "-"))
}

// addPyDep records a dependency with its extras and version specifier. The
// first manifest that gives a specifier for a package wins.
func addPyDep(f *Facts, name, extras, spec string) {
	n := PythonName(name)
	f.PythonDeps[n] = true
	if spec = strings.Join(strings.Fields(spec), ""); spec != "" && spec != "*" && f.PythonSpecs[n] == "" {
		f.PythonSpecs[n] = spec
	}
	for _, e := range strings.Split(extras, ",") {
		if e = strings.TrimSpace(strings.ToLower(e)); e != "" && !slices.Contains(f.PythonExtras[n], e) {
			f.PythonExtras[n] = append(f.PythonExtras[n], e)
		}
	}
}

func gatherPythonDeps(fsys fs.FS, f *Facts) {
	for _, n := range []string{"requirements.txt", "requirements/base.txt", "requirements/prod.txt", "requirements/production.txt"} {
		s, ok := readSmall(fsys, n)
		if !ok {
			continue
		}
		sc := bufio.NewScanner(strings.NewReader(s))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, "-") {
				continue
			}
			if m := reReqLine.FindStringSubmatch(line); m != nil {
				addPyDep(f, m[1], m[2], m[3])
			}
		}
	}
	if s, ok := readSmall(fsys, "pyproject.toml"); ok {
		// Dependencies appear as quoted PEP 508 strings (PEP 621, uv) or as
		// `name = "…"` keys (poetry); both are matched loosely.
		inDeps := false
		sc := bufio.NewScanner(strings.NewReader(s))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if strings.HasPrefix(line, "[") {
				inDeps = strings.Contains(line, "dependencies")
				continue
			}
			if strings.HasPrefix(line, "dependencies") {
				inDeps = true
			}
			for _, m := range rePyprojDeps.FindAllStringSubmatch(line, -1) {
				if inDeps {
					addPyDep(f, m[1], m[2], m[3])
				}
			}
			if inDeps {
				if m := rePipfileDep.FindStringSubmatch(line); m != nil && m[1] != "python" && m[1] != "dependencies" {
					addPyDep(f, m[1], "", tomlVersion(line))
				}
			}
		}
	}
	if s, ok := readSmall(fsys, "Pipfile"); ok {
		inPkgs := false
		sc := bufio.NewScanner(strings.NewReader(s))
		for sc.Scan() {
			line := strings.TrimSpace(sc.Text())
			if strings.HasPrefix(line, "[") {
				inPkgs = line == "[packages]" || line == "[dev-packages]"
				continue
			}
			if m := rePipfileDep.FindStringSubmatch(line); inPkgs && m != nil {
				addPyDep(f, m[1], "", tomlVersion(line))
			}
		}
	}
	gatherPythonLocks(fsys, f)
}

// tomlVersion is the version of a poetry or Pipfile dependency line.
func tomlVersion(line string) string {
	m := reTOMLVersion.FindStringSubmatch(line)
	if m == nil {
		return ""
	}
	return m[1] + m[2] + m[3]
}

// gatherPythonLocks reads the exact versions a lockfile resolved.
func gatherPythonLocks(fsys fs.FS, f *Facts) {
	for _, n := range []string{"uv.lock", "poetry.lock"} {
		if s, ok := readSmall(fsys, n); ok {
			for _, m := range reLockPackage.FindAllStringSubmatch(s, -1) {
				if name := PythonName(m[1]); f.PythonLocked[name] == "" {
					f.PythonLocked[name] = m[2]
				}
			}
		}
	}
	if s, ok := readSmall(fsys, "Pipfile.lock"); ok {
		var lock struct {
			Default map[string]struct {
				Version string `json:"version"`
			} `json:"default"`
		}
		if json.Unmarshal([]byte(s), &lock) == nil {
			for name, p := range lock.Default {
				if v := strings.TrimLeft(p.Version, "="); v != "" && f.PythonLocked[PythonName(name)] == "" {
					f.PythonLocked[PythonName(name)] = v
				}
			}
		}
	}
}

// PythonBelow reports whether every version of the package the app can
// install is below major.minor: the locked version when a lockfile has
// one, else the manifest's specifier ("==23.0.0", "<25", "~=24.1", poetry's
// "^23.0"). A package with no version or only lower bounds is not below.
func (f Facts) PythonBelow(pkg string, major, minor int) bool {
	bound := pyVersion{major, minor, 0}
	if v, ok := parsePyVersion(f.PythonLocked[pkg]); ok {
		return v.less(bound)
	}
	for _, clause := range strings.Split(f.PythonSpecs[pkg], ",") {
		if pyClauseBelow(clause, bound) {
			return true
		}
	}
	return false
}

type pyVersion [3]int

func (a pyVersion) less(b pyVersion) bool {
	for i := range a {
		if a[i] != b[i] {
			return a[i] < b[i]
		}
	}
	return false
}

// parsePyVersion reads the leading release numbers of a version ("23.0.0",
// "24.1", "23.*", "25.0.0rc1"); parts after the third are ignored.
func parsePyVersion(s string) (pyVersion, bool) {
	var v pyVersion
	s = strings.TrimPrefix(strings.TrimSpace(s), "v")
	if s == "" {
		return v, false
	}
	for i, part := range strings.SplitN(s, ".", 4) {
		if i == 3 {
			break
		}
		digits := part[:len(part)-len(strings.TrimLeft(part, "0123456789"))]
		if digits == "" {
			if i == 0 {
				return v, false
			}
			break
		}
		n, err := strconv.Atoi(digits)
		if err != nil {
			return v, false
		}
		v[i] = n
		if len(digits) != len(part) {
			break
		}
	}
	return v, true
}

// pyClauseBelow reports whether one specifier clause allows only versions
// below the bound.
func pyClauseBelow(clause string, bound pyVersion) bool {
	op := strings.TrimRight(clause[:len(clause)-len(strings.TrimLeft(clause, "<>=!~^"))], " ")
	rest := strings.TrimSpace(clause[len(op):])
	v, ok := parsePyVersion(rest)
	if !ok {
		return false
	}
	parts := len(strings.Split(strings.TrimSuffix(rest, ".*"), "."))
	switch op {
	case "==", "===", "":
		// A bare version is exact in poetry and Pipfile; "==23.*" is below 24.
		if strings.HasSuffix(rest, ".*") {
			return !bound.less(upperOfPrefix(v, parts-1))
		}
		return v.less(bound)
	case "<":
		return !bound.less(v)
	case "<=":
		return v.less(bound)
	case "~=":
		// ~=X.Y allows X.*; ~=X.Y.Z allows X.Y.*.
		if parts < 2 {
			return false
		}
		u := upperOfPrefix(v, parts-2)
		return !bound.less(u)
	case "~":
		// poetry: ~X.Y allows X.Y.*, ~X allows X.*.
		u := upperOfPrefix(v, min(parts-1, 1))
		return !bound.less(u)
	case "^":
		// poetry: the leftmost non-zero part stays.
		i := 0
		for i < parts-1 && v[i] == 0 {
			i++
		}
		return !bound.less(upperOfPrefix(v, i))
	}
	return false
}

// upperOfPrefix is the first version after every version that starts with
// v's parts 0..i ("23.1.4", 0 → "24.0.0"; 1 → "23.2.0").
func upperOfPrefix(v pyVersion, i int) pyVersion {
	var u pyVersion
	copy(u[:i+1], v[:i+1])
	u[i]++
	return u
}

var (
	reWSGI       = regexp.MustCompile(`(?m)^\s*WSGI_APPLICATION\s*=\s*['"]([A-Za-z0-9_.]+)['"]`)
	reASGI       = regexp.MustCompile(`(?m)^\s*ASGI_APPLICATION\s*=\s*['"]([A-Za-z0-9_.]+)['"]`)
	reStaticRoot = regexp.MustCompile(`(?m)^\s*STATIC_ROOT\s*=`)
	// SECRET_KEY = os.environ["X"], os.environ.get("X", …), os.getenv("X"), env("X") (django-environ), config("X") (python-decouple).
	reSecretKeyEnv = regexp.MustCompile(`(?m)^\s*SECRET_KEY\s*=\s*(?:os\.environ(?:\.get)?|os\.getenv|env(?:\.str)?|config)\s*[\[(]\s*['"]([A-Z_][A-Z0-9_]*)['"]`)
	reSettingsEn   = regexp.MustCompile(`DJANGO_SETTINGS_MODULE['"]?\s*,\s*['"]([A-Za-z0-9_]+)\.settings`)
	reSettingsMod  = regexp.MustCompile(`DJANGO_SETTINGS_MODULE['"]?\s*,\s*['"]([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)['"]`)
	// ALLOWED_HOSTS = os.environ.get("X", "").split(","), env.list("X"), config("X", cast=Csv()), …
	reHostsEnv   = regexp.MustCompile(`(?m)^\s*ALLOWED_HOSTS\s*=\s*(?:os\.environ(?:\.get)?|os\.getenv|env(?:\.list)?|config)\s*[\[(]\s*['"]([A-Z_][A-Z0-9_]*)['"]`)
	reCSRFEnv    = regexp.MustCompile(`(?m)^\s*CSRF_TRUSTED_ORIGINS\s*=\s*(?:os\.environ(?:\.get)?|os\.getenv|env(?:\.list)?|config)\s*[\[(]\s*['"]([A-Z_][A-Z0-9_]*)['"]`)
	reHostsAny   = regexp.MustCompile(`(?m)^\s*ALLOWED_HOSTS\s*=\s*\[\s*['"]\*['"]\s*,?\s*\]`)
	reRemoteStat = regexp.MustCompile(`storages\.backends|STATICFILES_STORAGE\s*=`)
	reSQLite     = regexp.MustCompile(`['"]ENGINE['"]\s*:\s*['"]django\.db\.backends\.sqlite3['"]`)
	reSQLiteName = regexp.MustCompile(`['"]NAME['"]\s*:\s*(?:BASE_DIR((?:\s*/\s*['"][^'"]+['"])+)|os\.path\.join\(\s*BASE_DIR((?:\s*,\s*['"][^'"]+['"])+)\s*\))`)
	reQuoted     = regexp.MustCompile(`['"]([^'"]+)['"]`)
	reDBURLEnv   = regexp.MustCompile(`\benv\.db(?:_url)?\(\s*['"]([A-Z_][A-Z0-9_]*)['"]\s*\)`)
)

func gatherDjango(fsys fs.FS) DjangoFacts {
	var d DjangoFacts
	if s, ok := readSmall(fsys, "manage.py"); ok {
		if m := reSettingsEn.FindStringSubmatch(s); m != nil {
			d.Project = m[1]
		}
		if m := reSettingsMod.FindStringSubmatch(s); m != nil {
			d.SettingsModule = m[1]
		}
	}
	var candidates []string
	if d.Project != "" {
		candidates = append(candidates, d.Project+"/settings.py", d.Project+"/settings/__init__.py", d.Project+"/settings/base.py", d.Project+"/settings/production.py")
	}
	entries, _ := fs.ReadDir(fsys, ".")
	for _, e := range entries {
		if e.IsDir() && !strings.HasPrefix(e.Name(), ".") {
			candidates = append(candidates, e.Name()+"/settings.py")
		}
	}
	for _, c := range candidates {
		s, ok := readSmall(fsys, c)
		if !ok {
			continue
		}
		if d.Project == "" {
			d.Project = strings.Split(c, "/")[0]
		}
		if m := reWSGI.FindStringSubmatch(s); m != nil && d.WSGI == "" {
			d.WSGI = m[1]
		}
		if m := reASGI.FindStringSubmatch(s); m != nil && d.ASGI == "" {
			d.ASGI = m[1]
		}
		if reStaticRoot.MatchString(s) {
			d.StaticRoot = true
		}
		if m := reSecretKeyEnv.FindStringSubmatch(s); m != nil && d.SecretKeyEnv == "" {
			d.SecretKeyEnv = m[1]
		}
		if m := reHostsEnv.FindStringSubmatch(s); m != nil && d.AllowedHostsEnv == "" {
			d.AllowedHostsEnv = m[1]
		}
		if m := reDBURLEnv.FindStringSubmatch(s); m != nil && d.DatabaseURLEnv == "" {
			d.DatabaseURLEnv = m[1]
		}
		if m := reCSRFEnv.FindStringSubmatch(s); m != nil && d.CSRFOriginsEnv == "" {
			d.CSRFOriginsEnv = m[1]
		}
		d.AllowedHostsAny = d.AllowedHostsAny || reHostsAny.MatchString(s)
		d.WhiteNoise = d.WhiteNoise || strings.Contains(s, "whitenoise")
		d.RemoteStatic = d.RemoteStatic || reRemoteStat.MatchString(s)
		if reSQLite.MatchString(s) && !d.SQLite {
			d.SQLite = true
			if m := reSQLiteName.FindStringSubmatch(s); m != nil {
				var segs []string
				for _, q := range reQuoted.FindAllStringSubmatch(m[1]+m[2], -1) {
					segs = append(segs, q[1])
				}
				if len(segs) > 1 {
					d.SQLiteDir = path.Clean(strings.Join(segs[:len(segs)-1], "/"))
				}
			}
		}
	}
	// The WSGI/ASGI module's default is what production runs with.
	for _, entry := range []string{d.WSGI, d.ASGI} {
		if mod, _ := moduleOf(entry); entry != "" {
			if s, ok := readSmall(fsys, strings.ReplaceAll(mod, ".", "/")+".py"); ok {
				if m := reSettingsMod.FindStringSubmatch(s); m != nil {
					d.SettingsModule = m[1]
					break
				}
			}
		}
	}
	return d
}

var rePyApp = regexp.MustCompile(`(?m)^([A-Za-z_][A-Za-z0-9_]*)\s*(?::\s*[A-Za-z_.]+\s*)?=\s*(FastAPI|Flask|Litestar)\(`)

func findPythonApps(fsys fs.FS) []PythonApp {
	candidates := []string{"main.py", "app.py", "server.py", "app/main.py", "api/main.py", "src/main.py", "app/__init__.py"}
	if entries, err := fs.ReadDir(fsys, "src"); err == nil {
		for _, e := range entries {
			if e.IsDir() {
				candidates = append(candidates, "src/"+e.Name()+"/main.py", "src/"+e.Name()+"/app.py")
			}
		}
	}
	var out []PythonApp
	for _, c := range candidates {
		s, ok := readSmall(fsys, c)
		if !ok {
			continue
		}
		if m := rePyApp.FindStringSubmatch(s); m != nil {
			out = append(out, PythonApp{File: c, Variable: m[1], Framework: strings.ToLower(m[2])})
		}
	}
	return out
}
