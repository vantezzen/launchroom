package build

import (
	"encoding/json"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"testing/fstest"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/build/presets"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func staticCaddyfile(t *testing.T, raw []byte) string {
	t.Helper()
	var plan rpplan.BuildPlan
	if err := json.Unmarshal(raw, &plan); err != nil {
		t.Fatal(err)
	}
	for _, s := range plan.Steps {
		if s.Name == staticCaddyStep {
			return s.Assets[phpCaddyfileAsset]
		}
	}
	t.Fatal("the plan has no caddy step")
	return ""
}

// Railpack's static-site Caddyfile gets cache headers (and, for a site built
// under a base path, the prefix stripped). If a Railpack upgrade changes its
// shape, this test fails instead of sites silently losing them.
func TestRailpackStaticCaddyfileIsAdjusted(t *testing.T) {
	dir := copyRepo(t, "vite-spa")
	if err := os.WriteFile(filepath.Join(dir, "vite.config.js"), []byte("export default { base: '/app/' }\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	r, sink := resolveFor(t, dir, state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion})
	if i := slices.IndexFunc(r.summary.Warnings, func(w state.BuildWarning) bool { return w.Code == "static-server-not-adjusted" }); i >= 0 {
		t.Fatalf("Railpack's static Caddyfile changed shape: %s", r.summary.Warnings[i].Message)
	}
	cf := staticCaddyfile(t, r.plan)
	for _, want := range []string{
		"uri strip_prefix /app",
		`header @launchroom_hashed Cache-Control "public, max-age=31536000, immutable"`,
		"@launchroom_hashed path /assets/* /app/assets/*",
		`header @launchroom_revalidate Cache-Control "no-cache"`,
		"try_files {path} {path}.html {path}/index.html /index.html",
	} {
		if !strings.Contains(cf, want) {
			t.Errorf("Caddyfile lacks %q:\n%s", want, cf)
		}
	}
	if strings.Contains(cf, "handle_errors") {
		t.Errorf("a single-page app got 404 pages:\n%s", cf)
	}
	if !slices.Contains(sink.lines, "[plan] Adjusted the static site server: hashed assets cached for a year, HTML revalidated, served under /app") {
		t.Fatalf("log %q", sink.lines)
	}

	off := state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion, DisabledDecisions: []state.Slug{staticCacheDecision, staticBaseDecision}}
	r, _ = resolveFor(t, dir, off)
	if cf := staticCaddyfile(t, r.plan); strings.Contains(cf, "launchroom") || strings.Contains(cf, "strip_prefix") {
		t.Fatalf("disabled adjustments applied:\n%s", cf)
	}
}

func TestAdjustStaticServer(t *testing.T) {
	const railpack = "{\n}\n:{$PORT:80} {\n\trespond /health 200\n\troot * /app/dist\n\tfile_server\n\ttry_files {path} {path}.html {path}/index.html /index.html\n}\n"
	plan := func(cf string) *rpplan.BuildPlan {
		return &rpplan.BuildPlan{Steps: []rpplan.Step{{Name: staticCaddyStep, Assets: map[string]string{phpCaddyfileAsset: cf}}}}
	}
	p := plan(railpack)
	if err := adjustStaticServer(p, staticShims{MultiPage: true}); err != nil {
		t.Fatal(err)
	}
	want := "{\n}\n:{$PORT:80} {\n\trespond /health 200\n\n\thandle_errors 404 {\n\t\troot * /app/dist\n\t\trewrite * /404.html\n\t\tfile_server\n\t}\n" +
		"\troot * /app/dist\n\tfile_server\n\ttry_files {path} {path}.html {path}/index.html\n}\n"
	if got := p.Steps[0].Assets[phpCaddyfileAsset]; got != want {
		t.Fatalf("adjusted:\n%s\nwant:\n%s", got, want)
	}
	for name, cf := range map[string]string{
		"no health":    strings.Replace(railpack, "\trespond /health 200\n", "", 1),
		"own fallback": strings.Replace(railpack, " /index.html\n", " /200.html\n", 1),
		"two roots":    strings.Replace(railpack, "\tfile_server", "\troot * /x\n\tfile_server", 1),
	} {
		p := plan(cf)
		if err := adjustStaticServer(p, staticShims{Cache: true}); err == nil {
			t.Errorf("%s: adjusted an unexpected Caddyfile", name)
		}
		if p.Steps[0].Assets[phpCaddyfileAsset] != cf {
			t.Errorf("%s: a refused Caddyfile was changed", name)
		}
	}

	if multiPageSite(presetsFacts(`{"dependencies":{"astro":"5"}}`)) != true || multiPageSite(presetsFacts(`{"devDependencies":{"vite":"7"}}`)) {
		t.Fatal("multi-page detection")
	}
	for cfg, want := range map[string]string{
		"export default defineConfig({ base: '/docs/', plugins: [] })": "/docs",
		"export default { base: './' }":                                "",
		"export default { base: '/' }":                                 "",
		"export default { base: '/a b/' }":                             "",
	} {
		if got := viteBase(fstest.MapFS{"vite.config.ts": file(cfg)}); got != want {
			t.Errorf("viteBase(%q) = %q, want %q", cfg, got, want)
		}
	}
}

func presetsFacts(packageJSON string) presets.Facts {
	return presets.Gather(fstest.MapFS{"package.json": file(packageJSON)}, nil)
}

// The detection table (D149): which builds the edge serves without a
// container, and which keep it and why.
func TestStaticSiteDetection(t *testing.T) {
	write := func(t *testing.T, dir string, files map[string]string) {
		t.Helper()
		for name, body := range files {
			p := filepath.Join(dir, name)
			if err := os.MkdirAll(filepath.Dir(p), 0o750); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
				t.Fatal(err)
			}
		}
	}
	empty := func(t *testing.T) string { t.Helper(); return t.TempDir() }
	auto := state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion}
	cases := []struct {
		name   string
		dir    func(t *testing.T) string
		bs     state.BuilderSpec
		static *state.StaticOutput
		kept   state.StaticKept
	}{
		{"vite spa", func(t *testing.T) string { return copyRepo(t, "vite-spa") }, auto,
			&state.StaticOutput{Root: "/app/dist", SPA: true}, ""},
		{"vite under a base path", func(t *testing.T) string {
			d := copyRepo(t, "vite-spa")
			write(t, d, map[string]string{"vite.config.js": "export default { base: '/app/' }\n"})
			return d
		}, auto, &state.StaticOutput{Root: "/app/dist", SPA: true, Base: "/app"}, ""},
		{"vite with its own Caddyfile", func(t *testing.T) string {
			d := copyRepo(t, "vite-spa")
			write(t, d, map[string]string{"Caddyfile": ":{$PORT} {\n\troot * /app/dist\n\tfile_server\n}\n"})
			return d
		}, auto, nil, state.StaticKeptCaddyfile},
		{"run as a container", func(t *testing.T) string { return copyRepo(t, "vite-spa") },
			state.BuilderSpec{Kind: state.BuilderAuto, RailpackVersion: RailpackVersion, DisabledDecisions: []state.Slug{state.EdgeStaticDecision}},
			nil, state.StaticKeptTurnedOff},
		{"astro static (a page per route)", func(t *testing.T) string {
			d := empty(t)
			write(t, d, map[string]string{
				"package.json":     `{"name":"site","private":true,"scripts":{"build":"astro build"},"dependencies":{"astro":"5.0.0"}}`,
				"astro.config.mjs": "export default {}\n",
			})
			return d
		}, auto, &state.StaticOutput{Root: "/app/dist"}, ""},
		{"next export", func(t *testing.T) string {
			d := empty(t)
			write(t, d, map[string]string{
				"package.json":   `{"name":"site","private":true,"scripts":{"build":"next build"},"dependencies":{"next":"15.3.0","react":"19.0.0","react-dom":"19.0.0"}}`,
				"next.config.js": "module.exports = { output: 'export' }\n",
			})
			return d
		}, auto, &state.StaticOutput{Root: "/app/out"}, ""},
		{"plain html", func(t *testing.T) string {
			d := empty(t)
			write(t, d, map[string]string{"index.html": "<h1>hi</h1>\n"})
			return d
		}, auto, &state.StaticOutput{Root: "/app"}, ""},
		{"staticfile root", func(t *testing.T) string {
			d := empty(t)
			write(t, d, map[string]string{"Staticfile": "root: site\n", "site/index.html": "<h1>hi</h1>\n"})
			return d
		}, auto, &state.StaticOutput{Root: "/app/site"}, ""},
		{"astro server output needs its process", func(t *testing.T) string { return copyRepo(t, "astro-node") }, auto, nil, ""},
		{"express server", func(t *testing.T) string { return copyRepo(t, "express") }, auto, nil, ""},
		{"next standalone", func(t *testing.T) string { return copyRepo(t, "nextjs-standalone") }, auto, nil, ""},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			r, sink := resolveFor(t, c.dir(t), c.bs)
			s := r.summary
			if (s.Static == nil) != (c.static == nil) || s.Static != nil && *s.Static != *c.static || s.StaticKept != c.kept {
				t.Fatalf("static %+v kept %q, want %+v %q\n%s", s.Static, s.StaticKept, c.static, c.kept, strings.Join(sink.lines, "\n"))
			}
			if s.Static != nil {
				decided := false
				for _, p := range s.Presets {
					for _, d := range p.Decisions {
						decided = decided || d.ID == state.EdgeStaticDecision
					}
				}
				if !decided {
					t.Errorf("no %s decision in %+v", state.EdgeStaticDecision, s.Presets)
				}
				if !slices.ContainsFunc(sink.lines, func(l string) bool { return strings.HasPrefix(l, "[plan] Served by the edge without a container") }) {
					t.Errorf("plan line missing: %q", sink.lines)
				}
			}
			if c.kept != "" && !slices.ContainsFunc(sink.lines, func(l string) bool { return strings.HasPrefix(l, "[plan] Runs as a container because") }) {
				t.Errorf("plan line missing: %q", sink.lines)
			}
		})
	}
}

func TestStaticSiteUnsure(t *testing.T) {
	const cf = "\troot * /app/dist\n\ttry_files {path} {path}.html {path}/index.html /index.html\n"
	plan := func(asset, start string) *rpplan.BuildPlan {
		p := &rpplan.BuildPlan{Steps: []rpplan.Step{{Name: staticCaddyStep, Assets: map[string]string{phpCaddyfileAsset: asset}}}}
		p.Deploy.StartCmd = start
		return p
	}
	const start = "caddy run --config /Caddyfile --adapter caddyfile 2>&1"
	if out, kept := staticSite(plan(cf, start), staticSiteInput{Provider: "node"}); out == nil || kept != "" || !out.SPA {
		t.Fatalf("plain: %+v %q", out, kept)
	}
	for name, c := range map[string]struct {
		p    *rpplan.BuildPlan
		in   staticSiteInput
		want state.StaticKept
	}{
		"workspace":     {plan(cf, start), staticSiteInput{Provider: "node", Workspace: true}, state.StaticKeptWorkspace},
		"start command": {plan(cf, start), staticSiteInput{Provider: "node", StartCommand: "node server.js"}, state.StaticKeptStartCommand},
		"other start":   {plan(cf, "node server.js"), staticSiteInput{Provider: "node"}, state.StaticKeptUnknownServer},
		"two roots":     {plan(cf+"\troot * /srv\n", start), staticSiteInput{Provider: "node"}, state.StaticKeptUnknownServer},
		"no try_files":  {plan("\troot * /app/dist\n", start), staticSiteInput{Provider: "node"}, state.StaticKeptUnknownServer},
		"no caddyfile":  {plan("", start), staticSiteInput{Provider: "node"}, state.StaticKeptUnknownServer},
		"bad root":      {plan(strings.Replace(cf, "/app/dist", "/app/../etc", 1), start), staticSiteInput{Provider: "node"}, state.StaticKeptUnknownServer},
		"bad base":      {plan(cf, start), staticSiteInput{Provider: "node", Base: "/a b"}, state.StaticKeptUnknownServer},
	} {
		if out, kept := staticSite(c.p, c.in); out != nil || kept != c.want {
			t.Errorf("%s: %+v %q, want %q", name, out, kept, c.want)
		}
	}
}
