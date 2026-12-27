package presets

import (
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Laravel Rust (the laravel-rust crate) and Laravel Go (go.laravel.com)
// compile to one binary that is the web server, the queue worker, the
// scheduler and the migration command (D174). Both are betas; everything
// here was checked against 0.7.

// FrontendDecision is the build of the assets with Node.js in a step of their
// own, which needs Node.js in the build image before Railpack plans.
const FrontendDecision = "frontend-build"

type laravelRust struct{}

func (laravelRust) Name() string { return "laravel-rust" }
func (laravelRust) Version() int { return 1 }

func (laravelRust) Match(f Facts, i Info) bool {
	return f.Rust.Deps["laravel-rust"] && (i.Provider == "rust" || i.Provider == "")
}

func (l laravelRust) PrePlan(f Facts) map[string]PrePlan {
	if !l.Match(f, Info{}) {
		return nil
	}
	return frontendPrePlan(f)
}

func (laravelRust) Propose(f Facts, i Info) Proposal {
	app := compiledLaravel{framework: "laravel-rust", facts: f.Rust.Laravel, bootstrap: "src/app.rs"}
	// Railpack copies the binary of src/main.rs to bin/<package>.
	if f.Rust.Package != "" && f.Files["src/main.rs"] {
		app.bin = "/app/bin/" + f.Rust.Package
	}
	p := app.propose(f, i)
	p.Decisions = append(p.Decisions, Decision{
		ID: "rust-build", Title: "Compile dependencies once",
		Detail: "Compiled crates are kept between builds, so only your own code is compiled again. The separate compile of the bare dependencies is left out, since its result was thrown away.",
		Effect: Effect{Plan: PlanPatch{
			SkipDependencyCompile: true,
			// Cargo decides by file dates. The compiled files outlive a build,
			// so sources with older dates (an earlier commit, a cached copy)
			// would get the binary of another version.
			PrependBuildCommands: []string{"find . -path ./target -prune -o -type f -exec touch {} +"},
		}},
	})
	if !i.Dockerfile && !f.Files["Cargo.lock"] {
		p.Warnings = append(p.Warnings, Warning{Code: "cargo-lock-missing",
			Message: "Cargo.lock isn't in the repository, so a build can pick newer versions of your dependencies than you tested. Run cargo build once and commit the file."})
	}
	return p
}

type laravelGo struct{}

func (laravelGo) Name() string { return "laravel-go" }
func (laravelGo) Version() int { return 1 }

func (laravelGo) Match(f Facts, i Info) bool {
	return f.Go.Requires["go.laravel.com"] && (i.Provider == "golang" || i.Provider == "go" || i.Provider == "")
}

func (l laravelGo) PrePlan(f Facts) map[string]PrePlan {
	if !l.Match(f, Info{}) {
		return nil
	}
	return frontendPrePlan(f)
}

func (laravelGo) Propose(f Facts, i Info) Proposal {
	// Railpack writes the binary to out.
	return compiledLaravel{framework: "laravel-go", facts: f.Go.Laravel, bootstrap: "bootstrap/app.go", bin: "/app/out"}.propose(f, i)
}

func frontendPrePlan(f Facts) map[string]PrePlan {
	_, packages := frontend(f, "public")
	if packages == nil {
		return map[string]PrePlan{}
	}
	return map[string]PrePlan{FrontendDecision: {RailpackEnv: map[string]string{RailpackPackages: strings.Join(packages, " ")}}}
}

// compiledLaravel is what the two frameworks have in common.
type compiledLaravel struct {
	framework string
	facts     CompiledLaravelFacts
	// bootstrap is the file with the app's routes and middleware.
	bootstrap string
	// bin is the binary in Railpack's image ("" when it isn't known).
	bin string
}

func (c compiledLaravel) propose(f Facts, i Info) Proposal {
	l := c.facts
	bin := c.bin
	if i.Dockerfile {
		// The user's image puts the binary wherever it likes.
		bin = ""
	}
	p := Proposal{Framework: c.framework, HealthPath: "/"}
	if i.Dockerfile {
		p.Port = 8000
	}
	if l.HealthPath != "" {
		p.HealthPath = l.HealthPath
	}
	if build, _ := frontend(f, "public"); build != nil {
		p.Decisions = append(p.Decisions, Decision{
			ID: FrontendDecision, Title: "Build the frontend with Node.js",
			Detail: build.Install + " and " + build.Build + " run before the app is compiled. The image gets the built files in public/, without Node.js or node_modules.",
			Effect: Effect{Plan: PlanPatch{Frontend: build}},
		})
	}
	if bin != "" && l.Database != "" && l.Migrations {
		p.Decisions = append(p.Decisions, Decision{
			ID: "release-migrations", Title: "Run migrations once per deploy",
			Detail: "migrate --force runs as the release command, before the new version starts.",
			Effect: Effect{ReleaseCommand: []string{bin, "migrate", "--force"}},
		})
	}
	p.Decisions = append(p.Decisions, Decision{
		ID: "server-address", Title: "Listen on the service's port",
		Detail: "SERVER_PORT follows the service's port and SERVER_HOST is 0.0.0.0, so the app answers where launchroom sends traffic.",
		Effect: Effect{
			RuntimeEnv: map[string]string{"SERVER_HOST": "0.0.0.0"},
			EnvAliases: []state.EnvAlias{{Name: "SERVER_PORT", From: state.AliasPort}},
		},
	})
	if bin != "" {
		if l.Database != "" {
			p.Decisions = append(p.Decisions, Decision{
				ID: "queue-worker", Title: "Queue worker process", Detail: "queue:work, with 60 seconds to finish the current job when stopped",
				Effect: Effect{Processes: []state.ProcessSuggestion{{Name: "queue", Args: []string{bin, "queue:work"}, StopTimeout: state.Duration("60s")}}},
			})
		}
		p.Decisions = append(p.Decisions, Decision{
			ID: "scheduler", Title: "Scheduler process", Detail: "schedule:work",
			Effect: Effect{Processes: []state.ProcessSuggestion{{Name: "scheduler", Args: []string{bin, "schedule:work"}}}},
		})
		p.Commands = compiledLaravelCommands(bin, l.Database != "")
	}
	if l.HealthPath != "" {
		p.Decisions = append(p.Decisions, Decision{ID: "health-up", Title: "Health check on " + l.HealthPath, Detail: "The health route from " + c.bootstrap + ".", Effect: Effect{HealthPath: l.HealthPath}})
	}
	p.Decisions = append(p.Decisions,
		Decision{
			ID: "app-key", Title: "Generate APP_KEY",
			Detail: "Laravel can't start without APP_KEY. When the service has none, launchroom creates one as a secret variable per environment, kept across deploys.",
			// Both frameworks take 32 raw bytes as well as base64:….
			Effect: Effect{GeneratedSecrets: []state.GeneratedSecret{{Name: "APP_KEY", Length: 32, Encoding: state.SecretAlnum}}},
		},
		Decision{
			ID: "app-url", Title: "Set APP_URL to the service's address",
			Detail: "APP_URL follows this environment's domain. Laravel builds links in mail and jobs from it, and answers only requests for this host and its subdomains. Your own APP_URL replaces it.",
			Effect: Effect{EnvAliases: []state.EnvAlias{{Name: "APP_URL", From: state.AliasPublicURL}}},
		},
		Decision{
			ID: "production-defaults", Title: "Production settings",
			Detail: "APP_ENV=production, APP_DEBUG=false, logs to the container's output at LOG_LEVEL=info, and SESSION_SECURE_COOKIE=true since every address is HTTPS. Your own variables replace them.",
			Effect: Effect{RuntimeEnv: map[string]string{
				"APP_ENV": "production", "APP_DEBUG": "false", "LOG_CHANNEL": "stderr", "LOG_LEVEL": "info", "SESSION_SECURE_COOKIE": "true",
			}},
		},
	)
	if l.Database != "" {
		p.Decisions = append(p.Decisions, Decision{
			ID: "database-drivers", Title: "Keep sessions, cache and jobs in the database",
			Detail: "SESSION_DRIVER, CACHE_STORE and QUEUE_CONNECTION are database, as in Laravel's .env.example, so replicas, queue workers and the scheduler share them. Set them to redis to use a connected Redis.",
			Effect: Effect{RuntimeEnv: map[string]string{"SESSION_DRIVER": "database", "CACHE_STORE": "database", "QUEUE_CONNECTION": "database"}},
		})
	}
	if l.Uploads {
		p.Decisions = append(p.Decisions, Decision{
			ID: "persist-uploads", Title: "Suggest a volume for uploaded files",
			Detail: "Your code stores uploads on a local disk, which is reset on every deploy.",
			Effect: Effect{VolumeSuggestions: []state.VolumeSuggestion{{
				Path:   state.ContainerPath(phpWorkdir(f, i) + "/storage/app"),
				Reason: "Uploaded files in storage/app are kept across deploys. The app then runs on one server.",
			}}},
		})
	}
	if l.Database == "sqlite" {
		p.Warnings = append(p.Warnings, Warning{Code: "sqlite-database", Runtime: true,
			Message: "This app uses SQLite. Its file is inside the container and is reset on every deploy, unless it is on a volume. Add the Postgres or MySQL driver and connect a database to keep your data."})
	}
	return p
}
