package presets

import (
	"slices"
	"strings"
	"testing"
	"testing/fstest"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestCompiledLaravelSkeletons(t *testing.T) {
	for _, tc := range []struct{ name, provider, bin string }{
		{"laravel-rust", "rust", "/app/bin/guestbook"},
		{"laravel-go", "golang", "/app/out"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			f := repo(t, tc.name)
			r := mustResolve(t, f, Info{Provider: tc.provider}, tc.name)
			if r.Framework != tc.name || r.HealthPath != "/up" || r.Port != 0 {
				t.Fatalf("framework %q health %q port %d", r.Framework, r.HealthPath, r.Port)
			}
			if !slices.Equal(r.ReleaseCommand, []string{tc.bin, "migrate", "--force"}) {
				t.Fatalf("release command %v", r.ReleaseCommand)
			}
			if q := process(r, "queue"); q == nil || !slices.Equal(q.Args, []string{tc.bin, "queue:work"}) || q.StopTimeout != "60s" {
				t.Fatalf("queue %+v", q)
			}
			if s := process(r, "scheduler"); s == nil || !slices.Equal(s.Args, []string{tc.bin, "schedule:work"}) {
				t.Fatalf("scheduler %+v", s)
			}
			if process(r, "reverb") != nil {
				t.Fatal("reverb:start is for development only")
			}
			for name, want := range map[string]string{
				"SERVER_HOST": "0.0.0.0", "APP_ENV": "production", "APP_DEBUG": "false", "LOG_CHANNEL": "stderr", "SESSION_SECURE_COOKIE": "true",
				"SESSION_DRIVER": "database", "CACHE_STORE": "database", "QUEUE_CONNECTION": "database",
			} {
				if r.RuntimeEnv[name] != want {
					t.Errorf("%s = %q, want %q", name, r.RuntimeEnv[name], want)
				}
			}
			// Laravel Cloud's switch also changes logs and queues, and
			// Laravel Go takes DB_CONNECTION for a second connection's name.
			for _, name := range []string{"LARAVEL_CLOUD", "DB_CONNECTION"} {
				if _, set := r.RuntimeEnv[name]; set {
					t.Errorf("%s must stay unset", name)
				}
			}
			if alias(r, "SERVER_PORT") != state.AliasPort || alias(r, "APP_URL") != state.AliasPublicURL {
				t.Fatalf("aliases %+v", r.EnvAliases)
			}
			if len(r.GeneratedSecrets) != 1 || r.GeneratedSecrets[0].Name != "APP_KEY" || r.GeneratedSecrets[0].Length != 32 {
				t.Fatalf("secrets %+v", r.GeneratedSecrets)
			}
			if len(r.VolumeSuggestions) != 0 {
				t.Fatalf("a skeleton stores no uploads: %+v", r.VolumeSuggestions)
			}
			b := r.Plan.Frontend
			if b == nil || b.Install != "npm ci --include=dev" || b.Output != "public" || !slices.Equal(b.Manifests, []string{"package.json", "package-lock.json", ".npmrc"}) {
				t.Fatalf("frontend %+v", b)
			}
			if got := ResolvePrePlan(f, "", nil).RailpackEnv[RailpackPackages]; got != "node@24" {
				t.Fatalf("packages %q", got)
			}
			if r.Plan.SkipDependencyCompile != (tc.name == "laravel-rust") {
				t.Fatalf("skip dependency compile = %v", r.Plan.SkipDependencyCompile)
			}
			if got := slices.Contains(warningCodes(r), "cargo-lock-missing"); got != (tc.name == "laravel-rust") {
				t.Fatalf("warnings %v", warningCodes(r))
			}

			r, _ = Resolve(f, Info{Provider: tc.provider}, "", []string{FrontendDecision})
			if r.Plan.Frontend != nil || len(ResolvePrePlan(f, "", []string{FrontendDecision}).RailpackEnv) != 0 {
				t.Fatal("removing the decision must drop the step and Node.js")
			}

			// The user's own image: nothing is known about the binary's path.
			r, ok := ResolveRuntime(f, "", nil)
			if !ok || r == nil || r.Port != 8000 || r.ReleaseCommand != nil || len(r.Processes) != 0 || len(r.Commands) != 0 {
				t.Fatalf("Dockerfile build: %+v", r)
			}
			validSummary(t, r)
		})
	}
}

func TestCompiledLaravelWithoutDatabase(t *testing.T) {
	rust := fstest.MapFS{
		"Cargo.toml":  {Data: []byte("[package]\nname = \"api\"\n[dependencies]\nlaravel-rust.workspace = true\n")},
		"src/main.rs": {Data: []byte("fn main() {}")},
		"Cargo.lock":  {Data: []byte("version = 4")},
	}
	r := mustResolve(t, Gather(rust, nil), Info{Provider: "rust"}, "laravel-rust")
	if r.ReleaseCommand != nil || process(r, "queue") != nil || r.RuntimeEnv["SESSION_DRIVER"] != "" || r.Plan.Frontend != nil || len(r.Warnings) != 0 || r.HealthPath != "/" {
		t.Fatalf("no database, assets or health route: %+v", r)
	}
	if process(r, "scheduler") == nil {
		t.Fatal("the scheduler needs no database")
	}

	sqlite := fstest.MapFS{
		"go.mod":                          {Data: []byte("module x\n\nrequire (\n\tgo.laravel.com v0.7.0 // pinned\n)\n")},
		"bootstrap/app.go":                {Data: []byte("package bootstrap\n\nimport \"go.laravel.com/db/sqlite\"\n")},
		"database/migrations/users.go":    {Data: []byte("package migrations")},
		"handlers/avatar.go":              {Data: []byte("path, err := avatar.Store(r, storage.Use(\"public\"), \"avatars\")")},
		"storage/app/private/.gitkeep":    {},
		"node_modules/x/storage/thing.go": {Data: []byte("storage.Put(")},
	}
	r = mustResolve(t, Gather(sqlite, nil), Info{Provider: "golang"}, "laravel-go")
	if !slices.Contains(warningCodes(r), "sqlite-database") || len(r.VolumeSuggestions) != 1 || r.VolumeSuggestions[0].Path != "/app/storage/app" {
		t.Fatalf("warnings %v volumes %+v", warningCodes(r), r.VolumeSuggestions)
	}
}

func TestCompiledLaravelDoesNotClaimOthers(t *testing.T) {
	indirect := fstest.MapFS{"go.mod": {Data: []byte("module x\n\nrequire go.laravel.com v0.7.0 // indirect\n")}}
	if r, _ := Resolve(Gather(indirect, nil), Info{Provider: "golang"}, "", nil); r != nil {
		t.Fatalf("an indirect dependency is not a Laravel app: %s", r.Applied.Name)
	}
	// A PHP app stays a PHP app, whatever lies next to it.
	f := repo(t, "laravel")
	f.Go.Requires = map[string]bool{"go.laravel.com": true}
	f.Rust.Deps = map[string]bool{"laravel-rust": true}
	mustResolve(t, f, Info{Provider: "php", Metadata: map[string]string{"phpFramework": "laravel"}}, "laravel")
}

func TestCompiledUploads(t *testing.T) {
	for source, want := range map[string]bool{
		`storage.Put(r, "a.csv", data)`:                   true,
		`storage.Use("s3").Put(r, "a.csv", data)`:         false,
		`storage::put("a.csv", data).await?;`:             true,
		`form.avatar.store("avatars").await?;`:            true,
		`storage::disk("s3")?.put("a", data).await?;`:     false,
		`pub async fn store(request: Request) -> Reply {`: false,
	} {
		if got := reCompiledUpload.MatchString(source); got != want {
			t.Errorf("%s = %v", source, got)
		}
	}
}

func TestFrontend(t *testing.T) {
	for _, tc := range []struct{ name, pkg, lock, install, packages string }{
		{"no lockfile", `{"scripts":{"build":"vite build"}}`, "", "npm install --include=dev", "node@24"},
		{"pnpm", `{"scripts":{"build":"vite build"},"packageManager":"pnpm@11.2.0+sha512.abc"}`, "pnpm-lock.yaml", "pnpm install", "node@24 pnpm@11.2.0"},
		{"yarn classic", `{"scripts":{"build":"vite build"}}`, "yarn.lock", "yarn install --frozen-lockfile", "node@24 yarn@1"},
		{"yarn berry", `{"scripts":{"build":"vite build"},"packageManager":"yarn@4.9.1"}`, "yarn.lock", "yarn install --immutable", "node@24 yarn@4.9.1"},
		{"bun", `{"scripts":{"build":"vite build"}}`, "bun.lock", "bun install --frozen-lockfile", "node@24 bun@latest"},
		{"engines as a list", `{"scripts":{"build":"vite build"},"engines":["node >= 0.6"]}`, "package-lock.json", "npm ci --include=dev", "node@24"},
	} {
		fsys := fstest.MapFS{"package.json": {Data: []byte(tc.pkg)}}
		if tc.lock != "" {
			fsys[tc.lock] = &fstest.MapFile{Data: []byte("x")}
		}
		b, packages := frontend(Gather(fsys, nil), "public")
		if b == nil || !strings.HasPrefix(b.Install, tc.install) || strings.Join(packages, " ") != tc.packages {
			t.Errorf("%s: %+v %v", tc.name, b, packages)
		}
	}
	scripts := fstest.MapFS{"package.json": {Data: []byte(`{"scripts":{"build":"vite build","postinstall":"patch-package"}}`)}}
	if b, _ := frontend(Gather(scripts, nil), "public"); b == nil || len(b.Manifests) != 0 {
		t.Fatalf("install scripts may read any file: %+v", b)
	}
	if b, _ := frontend(Gather(fstest.MapFS{"package.json": {Data: []byte(`{}`)}}, nil), "public"); b != nil {
		t.Fatal("nothing to build without a build script")
	}
	for engines, want := range map[string]string{
		"": "24", "*": "24", "^22.18.0 || ^24.11.0 || >=26.0.0": "24", ">=20": "24", "22.x": "22", "^20 || ^22": "20", ">=26": "26", ">=20 <23": "20", "<=24": "24",
	} {
		if got := frontendNode(engines); got != want {
			t.Errorf("node for %q = %s, want %s", engines, got, want)
		}
	}
}

func TestMergePackages(t *testing.T) {
	if got := MergePackages("jq node@22.19.0", "node@24 pnpm@10"); got != "jq node@22.19.0 pnpm@10" {
		t.Fatalf("the user's versions win: %q", got)
	}
}
