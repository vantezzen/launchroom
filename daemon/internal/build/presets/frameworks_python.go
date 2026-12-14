package presets

import (
	"fmt"
	"path"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type django struct{}

func (django) Name() string { return "django" }

// Version 5: SQLite apps migrate at start, STATIC_ROOT and WhiteNoise come
// through the settings shim, and gunicorn below 25 gets proxy addresses
// without CIDRs. Version 4: gunicorn is installed when the app doesn't list it. Version 3:
// proxy trust, allowed hosts (alias or settings shim, OD11), WhiteNoise,
// SQLite hints and the Celery stop timeout. Version 2: SECRET_KEY is
// generated when the settings read it from the environment.
func (django) Version() int { return 5 }

func (django) Match(f Facts, _ Info) bool {
	return f.Files["manage.py"] && f.PythonDeps["django"]
}

func moduleOf(dotted string) (module, attr string) {
	i := strings.LastIndex(dotted, ".")
	if i <= 0 {
		return dotted, "application"
	}
	return dotted[:i], dotted[i+1:]
}

func (django) Propose(f Facts, i Info) Proposal {
	// manage.py is at the app's root (Match), the image's working directory.
	p := Proposal{Framework: "django", Port: 8000, HealthPath: "/", Commands: djangoCommands()}
	d := f.Django
	project := d.Project
	var start string
	switch {
	case d.ASGI != "" && (f.PythonDeps["channels"] || f.PythonDeps["daphne"] || f.PythonDeps["uvicorn"]):
		mod, attr := moduleOf(d.ASGI)
		if f.PythonDeps["uvicorn"] {
			start = fmt.Sprintf("uvicorn %s:%s --host 0.0.0.0 --port ${PORT:-8000}", mod, attr)
		} else {
			start = fmt.Sprintf("daphne -b 0.0.0.0 -p ${PORT:-8000} %s:%s", mod, attr)
		}
	case d.WSGI != "":
		mod, attr := moduleOf(d.WSGI)
		start = fmt.Sprintf("gunicorn --bind 0.0.0.0:${PORT:-8000} %s:%s", mod, attr)
	case project != "":
		start = fmt.Sprintf("gunicorn --bind 0.0.0.0:${PORT:-8000} %s.wsgi:application", project)
	}
	if start != "" {
		p.Decisions = append(p.Decisions, Decision{
			ID: "release-migrations", Title: "Run migrations once per deploy",
			Detail: "python manage.py migrate runs as the release command; the container only starts the app server.",
			Effect: Effect{Plan: PlanPatch{StartCommand: start}, ReleaseCommand: []string{"python", "manage.py", "migrate", "--noinput"}},
		})
		if d.SQLite {
			// The release runs in its own container: without a volume the
			// app's SQLite file never sees its migrations (D154).
			p.Decisions = append(p.Decisions, Decision{
				ID: "start-migrations", Title: "Migrate the SQLite database at start",
				Detail: "python manage.py migrate runs in the container before the server starts, so the SQLite file the app opens has its tables. With a volume the release command migrated it already and this finds nothing to do.",
				Effect: Effect{Plan: PlanPatch{StartCommand: "python manage.py migrate --noinput && exec " + start}},
			})
		}
		if strings.HasPrefix(start, "gunicorn") {
			addGunicorn(&p, f)
		}
	} else {
		p.Warnings = append(p.Warnings, Warning{Code: "wsgi-not-found", Message: "Could not find WSGI_APPLICATION; keeping Railpack's start command."})
	}
	static, staticWarnings := djangoStatic(f, i)
	p.Decisions = append(p.Decisions, static...)
	p.Warnings = append(p.Warnings, staticWarnings...)
	if d.SecretKeyEnv != "" {
		p.Decisions = append(p.Decisions, Decision{
			ID: "secret-key", Title: "Generate " + d.SecretKeyEnv,
			Detail: "Your settings read SECRET_KEY from " + d.SecretKeyEnv + ". When the service has none, launchroom creates one as a secret variable per environment, kept across deploys.",
			Effect: Effect{GeneratedSecrets: []state.GeneratedSecret{{Name: state.EnvName(d.SecretKeyEnv), Length: 50, Encoding: state.SecretAlnum}}},
		})
	}
	if f.PythonDeps["celery"] && project != "" {
		p.Decisions = append(p.Decisions,
			Decision{ID: "celery-worker", Title: "Celery worker process", Detail: "celery -A " + project + " worker",
				Effect: Effect{Processes: []state.ProcessSuggestion{{Name: "worker", Args: []string{"celery", "-A", project, "worker", "--loglevel=info"}, StopTimeout: "60s"}}}},
			Decision{ID: "celery-beat", Title: "Celery beat process", Detail: "celery -A " + project + " beat",
				Effect: Effect{Processes: []state.ProcessSuggestion{{Name: "beat", Args: []string{"celery", "-A", project, "beat", "--loglevel=info"}}}}},
		)
	}
	p.Decisions = append(p.Decisions, trustProxy(f))
	p.Decisions = append(p.Decisions, djangoHosts(f, i)...)
	if d.SQLite {
		p.Warnings = append(p.Warnings, Warning{Code: "sqlite-database", Runtime: true,
			Message: "Your settings use SQLite. Its file is inside the container and is reset on every deploy. Connect a database to keep your data."})
		if dir := d.SQLiteDir; dir != "" && !strings.HasPrefix(dir, "..") && !strings.HasPrefix(dir, "/") && !i.Dockerfile {
			p.Decisions = append(p.Decisions, Decision{
				ID: "sqlite-volume", Title: "Suggest a volume for the SQLite database",
				Effect: Effect{VolumeSuggestions: []state.VolumeSuggestion{{
					Path:   state.ContainerPath("/app/" + dir),
					Reason: "The SQLite database in " + dir + "/ is kept across deploys. The app then runs on one server.",
				}}},
			})
		}
	}
	return p
}

// GunicornVersion is the gunicorn launchroom installs for a Django or Flask
// app that doesn't list one (25+ reads CIDRs in FORWARDED_ALLOW_IPS).
const GunicornVersion = "27.0.1"

// WhiteNoiseVersion is the whitenoise launchroom installs for a Django app
// that doesn't list one, to serve its static files.
const WhiteNoiseVersion = "6.12.0"

// installPinned adds a package to the app's virtual environment after its
// own dependencies. uv's environments have no pip, so uv installs it there.
func installPinned(pkg, version string) string {
	return "if command -v uv >/dev/null 2>&1; then uv pip install " + pkg + "==" + version +
		"; else python -m pip install --no-cache-dir " + pkg + "==" + version + "; fi"
}

var (
	installGunicorn   = installPinned("gunicorn", GunicornVersion)
	installWhiteNoise = installPinned("whitenoise", WhiteNoiseVersion)
)

// addGunicorn makes a gunicorn start command work when the app doesn't list
// gunicorn. A Dockerfile build drops it with the other plan changes.
func addGunicorn(p *Proposal, f Facts) {
	if f.PythonDeps["gunicorn"] {
		return
	}
	p.Decisions = append(p.Decisions, Decision{
		ID: "install-gunicorn", Title: "Install gunicorn",
		Detail: "gunicorn " + GunicornVersion + " is installed as the production server, since your dependencies don't list one. Add gunicorn to them to choose the version.",
		Effect: Effect{Plan: PlanPatch{AppendBuildCommands: []string{installGunicorn}}},
	})
}

// trustProxy lets gunicorn and uvicorn take the scheme and client address
// from launchroom's proxy headers. Both read FORWARDED_ALLOW_IPS; gunicorn
// 25+ and uvicorn 0.30+ accept CIDRs there. Older gunicorn refuses to start
// on a CIDR and older uvicorn never matches one, so an app whose files pin
// either below that gets the proxy's plain addresses (D154).
func trustProxy(f Facts) Decision {
	d := Decision{
		ID: "trust-proxy", Title: "Trust launchroom's proxy",
		Detail: "FORWARDED_ALLOW_IPS names the addresses requests arrive from, so the app knows the request was HTTPS and who sent it.",
		Effect: Effect{EnvAliases: []state.EnvAlias{{Name: "FORWARDED_ALLOW_IPS", From: state.AliasTrustedProxyCIDRs}}},
	}
	for _, old := range []struct {
		pkg          string
		major, minor int
	}{{"gunicorn", 25, 0}, {"uvicorn", 0, 30}} {
		if f.PythonDeps[old.pkg] && f.PythonBelow(old.pkg, old.major, old.minor) {
			d.Detail = "FORWARDED_ALLOW_IPS names the addresses requests arrive from, so the app knows the request was HTTPS and who sent it. The " +
				old.pkg + " version your app pins reads only single addresses there, so launchroom lists the proxy's addresses instead of address ranges."
			d.Effect.EnvAliases[0].From = state.AliasTrustedProxyAddresses
			break
		}
	}
	return d
}

// DjangoShimPath is where the Django settings shim is added to the image (OD11).
const DjangoShimPath = "/opt/launchroom/python/launchroom_django.py"

// djangoShim imports the app's own settings module and adds this
// environment's domains. It's a constant: everything variable comes from the
// environment at runtime.
const djangoShim = `# Added by launchroom: loads your settings, then adds this environment's
# domains to ALLOWED_HOSTS and CSRF_TRUSTED_ORIGINS, a STATIC_ROOT when
# yours has none and WhiteNoise's middleware. Remove the decisions in the
# service's build settings to stop using it.
import os as _os
from importlib import import_module as _import_module

_settings = _import_module(_os.environ["LAUNCHROOM_DJANGO_SETTINGS"])
for _name in dir(_settings):
    if _name.isupper():
        globals()[_name] = getattr(_settings, _name)


def _launchroom_list(name):
    return [v.strip() for v in _os.environ.get(name, "").split(",") if v.strip()]


_hosts = _launchroom_list("LAUNCHROOM_ALLOWED_HOSTS")
if _hosts:
    _have = list(globals().get("ALLOWED_HOSTS") or [])
    if "*" not in _have:
        ALLOWED_HOSTS = _have + [h for h in _hosts if h not in _have]
_origins = _launchroom_list("LAUNCHROOM_CSRF_TRUSTED_ORIGINS")
if _origins:
    _have = list(globals().get("CSRF_TRUSTED_ORIGINS") or [])
    CSRF_TRUSTED_ORIGINS = _have + [o for o in _origins if o not in _have]
if _hosts and "SECURE_PROXY_SSL_HEADER" not in globals():
    SECURE_PROXY_SSL_HEADER = ("HTTP_X_FORWARDED_PROTO", "https")
_static_root = _os.environ.get("LAUNCHROOM_STATIC_ROOT")
if _static_root and not globals().get("STATIC_ROOT"):
    STATIC_ROOT = _static_root
if _os.environ.get("LAUNCHROOM_WHITENOISE") == "1":
    _middleware = list(globals().get("MIDDLEWARE") or [])
    if "whitenoise.middleware.WhiteNoiseMiddleware" not in _middleware:
        _security = "django.middleware.security.SecurityMiddleware"
        _at = _middleware.index(_security) + 1 if _security in _middleware else 0
        _middleware.insert(_at, "whitenoise.middleware.WhiteNoiseMiddleware")
        MIDDLEWARE = _middleware
`

// djangoShimEffect switches the app to the settings shim. A
// DJANGO_SETTINGS_MODULE the user set wins, and the shim is then unused.
func djangoShimEffect(settings string) Effect {
	return Effect{
		Plan: PlanPatch{DeployFiles: map[string]string{DjangoShimPath: djangoShim}},
		RuntimeEnv: map[string]string{
			"DJANGO_SETTINGS_MODULE":     "launchroom_django",
			"LAUNCHROOM_DJANGO_SETTINGS": settings,
			"PYTHONPATH":                 path.Dir(DjangoShimPath),
		},
	}
}

// djangoHosts makes Django accept the environment's domains: through the
// variables the settings already read, else through the settings shim. The
// shim needs a file in the image, so Dockerfile builds only get the aliases.
func djangoHosts(f Facts, i Info) []Decision {
	d := f.Django
	var out []Decision
	shim := d.SettingsModule != "" && !i.Dockerfile
	switch {
	case d.AllowedHostsEnv != "":
		aliases := []state.EnvAlias{{Name: state.EnvName(d.AllowedHostsEnv), From: state.AliasAllowedHostsList}}
		detail := "Your settings read ALLOWED_HOSTS from " + d.AllowedHostsEnv + ". launchroom sets it to this environment's domains. Your own value replaces it."
		if d.CSRFOriginsEnv != "" {
			aliases = append(aliases, state.EnvAlias{Name: state.EnvName(d.CSRFOriginsEnv), From: state.AliasPublicURLs})
			detail = "Your settings read ALLOWED_HOSTS from " + d.AllowedHostsEnv + " and CSRF_TRUSTED_ORIGINS from " + d.CSRFOriginsEnv + ". launchroom sets them to this environment's domains. Your own values replace them."
		}
		out = append(out, Decision{ID: "allowed-hosts", Title: "Allow this environment's domains", Detail: detail, Effect: Effect{EnvAliases: aliases}})
	case d.AllowedHostsAny:
	case shim:
		e := djangoShimEffect(d.SettingsModule)
		e.EnvAliases = []state.EnvAlias{
			{Name: "LAUNCHROOM_ALLOWED_HOSTS", From: state.AliasAllowedHostsList},
			{Name: "LAUNCHROOM_CSRF_TRUSTED_ORIGINS", From: state.AliasPublicURLs},
		}
		out = append(out, Decision{
			ID: "allowed-hosts", Title: "Allow this environment's domains",
			Detail: "ALLOWED_HOSTS is fixed in your settings, so launchroom loads " + d.SettingsModule + " through a small settings module that adds this environment's domains to ALLOWED_HOSTS and CSRF_TRUSTED_ORIGINS. Your code is unchanged.",
			Effect: e,
		})
	}
	return out
}

// DjangoStaticRoot is where static files are collected when the settings
// have no STATIC_ROOT (inside the app directory, so the image keeps them).
const DjangoStaticRoot = "/app/.launchroom/static"

// buildPlaceholders gives collectstatic the runtime values the settings
// can't import without and that it never uses: the secret key and a
// database URL read with no default, which the build doesn't have (they are
// runtime variables). A value the build has wins. They live only on the
// command line, never in the image (D154).
func buildPlaceholders(d DjangoFacts) string {
	var out string
	if d.SecretKeyEnv != "" {
		out += d.SecretKeyEnv + "=${" + d.SecretKeyEnv + ":-launchroom-build-placeholder} "
	}
	if d.DatabaseURLEnv != "" {
		out += d.DatabaseURLEnv + "=${" + d.DatabaseURLEnv + ":-sqlite://:memory:} "
	}
	return out
}

// djangoStatic collects static files at build and serves them with
// WhiteNoise. Settings without STATIC_ROOT (a stock startproject) get one
// through the settings shim, at build and at runtime; whitenoise is
// installed when the dependencies don't list it, and its middleware is
// added when the settings don't mention it. A Dockerfile build or an
// unknown settings module only gets warnings.
func djangoStatic(f Facts, i Info) ([]Decision, []Warning) {
	d := f.Django
	shim := d.SettingsModule != "" && !i.Dockerfile
	var out []Decision
	var warnings []Warning
	collect := d.StaticRoot || (shim && !d.RemoteStatic)
	if collect && shim && !d.WhiteNoise && !d.RemoteStatic {
		e := djangoShimEffect(d.SettingsModule)
		e.RuntimeEnv["LAUNCHROOM_WHITENOISE"] = "1"
		detail := "whitenoise is installed but not in MIDDLEWARE, so launchroom adds its middleware after SecurityMiddleware through the settings module."
		if !f.PythonDeps["whitenoise"] {
			e.Plan.AppendBuildCommands = []string{installWhiteNoise}
			detail = "Django doesn't serve static files itself, so launchroom installs whitenoise " + WhiteNoiseVersion +
				" and adds its middleware after SecurityMiddleware through the settings module. Add whitenoise to your dependencies to choose the version."
		}
		out = append(out, Decision{ID: "whitenoise", Title: "Serve static files with WhiteNoise", Detail: detail, Effect: e})
	}
	switch {
	case d.StaticRoot:
		out = append(out, Decision{
			ID: "collectstatic", Title: "Collect static files at build", Detail: "python manage.py collectstatic --noinput",
			Effect: Effect{Plan: PlanPatch{AppendBuildCommands: []string{buildPlaceholders(d) + "python manage.py collectstatic --noinput"}}},
		})
	case collect:
		e := djangoShimEffect(d.SettingsModule)
		e.RuntimeEnv["LAUNCHROOM_STATIC_ROOT"] = DjangoStaticRoot
		// The build loads the settings through the same shim, which BuildFiles
		// puts outside the app directory for the build step only.
		e.Plan.BuildFiles = map[string]string{DjangoShimPath: djangoShim}
		e.Plan.AppendBuildCommands = []string{buildPlaceholders(d) + "DJANGO_SETTINGS_MODULE=launchroom_django LAUNCHROOM_DJANGO_SETTINGS=" + d.SettingsModule +
			" LAUNCHROOM_STATIC_ROOT=" + DjangoStaticRoot + " PYTHONPATH=" + path.Dir(DjangoShimPath) + "${PYTHONPATH:+:$PYTHONPATH}" +
			" python manage.py collectstatic --noinput"}
		out = append(out, Decision{
			ID: "static-root", Title: "Collect static files at build",
			Detail: "Your settings have no STATIC_ROOT, so launchroom sets it to " + DjangoStaticRoot + " through the settings module and runs collectstatic at build. Your code is unchanged.",
			Effect: e,
		})
	default:
		warnings = append(warnings, Warning{Code: "static-root-missing", Message: "STATIC_ROOT is not set, so static files are not collected. Set STATIC_ROOT and serve them with whitenoise."})
	}
	if d.StaticRoot && !shim && !d.WhiteNoise && !d.RemoteStatic {
		warnings = append(warnings, Warning{Code: "static-files-unserved", Runtime: true,
			Message: "With DEBUG off, Django doesn't serve static files itself. Add whitenoise to your dependencies and its middleware to your settings."})
	}
	return out, warnings
}

// pythonASGI covers FastAPI, Flask and Litestar.
type pythonASGI struct{}

func (pythonASGI) Name() string { return "python-web" }

// Version 4: gunicorn and uvicorn pinned below their CIDR support get plain
// proxy addresses. Version 3: gunicorn is installed for Flask when the app
// doesn't list it. Version 2: FORWARDED_ALLOW_IPS.
func (pythonASGI) Version() int { return 4 }

func (pythonASGI) Match(f Facts, _ Info) bool {
	if f.Files["manage.py"] {
		return false
	}
	return f.PythonDeps["fastapi"] || f.PythonDeps["flask"] || f.PythonDeps["litestar"]
}

func pyModule(file string) (module, appDir string) {
	m := strings.TrimSuffix(file, ".py")
	if strings.HasPrefix(m, "src/") {
		appDir, m = "src", strings.TrimPrefix(m, "src/")
	}
	m = strings.TrimSuffix(m, "/__init__")
	return strings.ReplaceAll(m, "/", "."), appDir
}

func (pythonASGI) Propose(f Facts, _ Info) Proposal {
	framework := "fastapi"
	switch {
	case f.PythonDeps["fastapi"]:
	case f.PythonDeps["litestar"]:
		framework = "litestar"
	default:
		framework = "flask"
	}
	p := Proposal{Framework: framework, Port: 8000, HealthPath: "/"}
	var app *PythonApp
	for i := range f.PythonApps {
		if f.PythonApps[i].Framework == framework {
			app = &f.PythonApps[i]
			break
		}
	}
	if app == nil {
		p.Warnings = append(p.Warnings, Warning{Code: "app-not-found", Message: "Could not find the " + framework + " app object (main.py, app.py, app/main.py, src/*/main.py). Set the start command explicitly."})
		return p
	}
	mod, appDir := pyModule(app.File)
	dirFlag := ""
	if appDir != "" {
		dirFlag = " --app-dir " + appDir
	}
	var start string
	switch {
	case framework == "fastapi" && containsStr(f.PythonExtras["fastapi"], "standard"):
		start = fmt.Sprintf("fastapi run %s --host 0.0.0.0 --port ${PORT:-8000}", app.File)
	case framework == "flask":
		if appDir != "" {
			dirFlag = " --chdir " + appDir
		}
		start = fmt.Sprintf("gunicorn%s --bind 0.0.0.0:${PORT:-8000} %s:%s", dirFlag, mod, app.Variable)
		addGunicorn(&p, f)
	default:
		start = fmt.Sprintf("uvicorn%s %s:%s --host 0.0.0.0 --port ${PORT:-8000}", dirFlag, mod, app.Variable)
		if !f.PythonDeps["uvicorn"] {
			p.Warnings = append(p.Warnings, Warning{Code: "uvicorn-missing", Message: "uvicorn is not in your dependencies; add it (or fastapi[standard]) so the server can start."})
		}
	}
	p.Decisions = append(p.Decisions, Decision{
		ID: "start-command", Title: "Start " + app.File + ":" + app.Variable, Detail: start,
		Effect: Effect{Plan: PlanPatch{StartCommand: start}},
	}, trustProxy(f))
	return p
}

func containsStr(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}
