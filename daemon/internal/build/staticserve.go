package build

import (
	"fmt"
	"io/fs"
	"path"
	"regexp"
	"slices"
	"strings"

	rpplan "github.com/railwayapp/railpack/core/plan"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// staticCaddyStep is the step of Railpack's Node static-site deploy that
// writes its Caddyfile.
const staticCaddyStep = "caddy"

// hashedAssetDirs hold content-hashed build output: one list for the
// container's Caddyfile and the edge's file_server (D149).
var hashedAssetDirs = state.HashedAssetDirs

var (
	caddyHealthRespond = regexp.MustCompile(`(?m)^([ \t]*)respond /health 200[ \t]*$`)
	caddyTryFiles      = regexp.MustCompile(`(?m)^([ \t]*)try_files \{path\} \{path\}\.html \{path\}/index\.html( /index\.html)?[ \t]*$`)
	caddyRoot          = regexp.MustCompile(`(?m)^[ \t]*root \* (\S+)[ \t]*$`)
	reViteBase         = regexp.MustCompile(`\bbase\s*:\s*['"\x60](/[^'"\x60]*)['"\x60]`)
	reBasePath         = regexp.MustCompile(`^(/[A-Za-z0-9._~-]+)+$`)
)

// Static-site adjustments are on by default. Each has a decision id, so a
// preset listing it as a chip (or a service's disabledDecisions) can turn
// it off.
const (
	staticCacheDecision = "static-cache-headers"
	static404Decision   = "static-404"
	staticBaseDecision  = "static-base-path"
)

// staticShims says which static-site shims to apply.
type staticShims struct {
	Cache bool
	// MultiPage: the site has a page per route (Astro, Next.js export,
	// Gatsby), so an unknown path is a 404, not the home page.
	MultiPage bool
	// Base is the path the site is built for ("/app"), "" for the root.
	Base string
}

// adjustStaticServer edits the Caddyfile of Railpack's static-site deploy.
// Each edit must match exactly once; otherwise nothing changes.
func adjustStaticServer(p *rpplan.BuildPlan, on staticShims) error {
	idx := -1
	for i := range p.Steps {
		if p.Steps[i].Name == staticCaddyStep {
			idx = i
		}
	}
	if idx < 0 {
		return fmt.Errorf("the plan has no %s step", staticCaddyStep)
	}
	assets := p.Steps[idx].Assets
	cf, ok := assets[phpCaddyfileAsset]
	if !ok {
		return fmt.Errorf("the %s step has no Caddyfile", staticCaddyStep)
	}
	for _, e := range []struct {
		re   *regexp.Regexp
		what string
	}{{caddyHealthRespond, "respond /health 200"}, {caddyTryFiles, "try_files"}, {caddyRoot, "root *"}} {
		if n := len(e.re.FindAllStringIndex(cf, -1)); n != 1 {
			return fmt.Errorf("expected one %q line in Railpack's static Caddyfile, found %d", e.what, n)
		}
	}
	var add strings.Builder
	if on.Base != "" {
		add.WriteString("\n${1}uri strip_prefix " + on.Base)
	}
	if on.Cache {
		paths := make([]string, 0, 2*len(hashedAssetDirs))
		for _, d := range hashedAssetDirs {
			paths = append(paths, d)
			if on.Base != "" {
				paths = append(paths, on.Base+d)
			}
		}
		list := strings.Join(paths, " ")
		add.WriteString("\n${1}@launchroom_hashed path " + list +
			"\n${1}header @launchroom_hashed Cache-Control \"public, max-age=31536000, immutable\"" +
			"\n${1}@launchroom_revalidate not path " + list +
			"\n${1}header @launchroom_revalidate Cache-Control \"no-cache\"")
	}
	if on.MultiPage {
		root := caddyRoot.FindStringSubmatch(cf)[1]
		cf = caddyTryFiles.ReplaceAllString(cf, "${1}try_files {path} {path}.html {path}/index.html")
		add.WriteString("\n\n${1}handle_errors 404 {\n${1}\troot * " + root + "\n${1}\trewrite * /404.html\n${1}\tfile_server\n${1}}")
	}
	if add.Len() > 0 {
		cf = caddyHealthRespond.ReplaceAllString(cf, "${1}respond /health 200"+add.String())
	}
	assets[phpCaddyfileAsset] = cf
	return nil
}

// viteBase reads a non-root `base` from the app's vite.config.
func viteBase(fsys fs.FS) string {
	for _, name := range []string{"vite.config.ts", "vite.config.js", "vite.config.mjs", "vite.config.mts"} {
		raw, err := readCapped(fsys, name, maxManifestBytes)
		if err != nil {
			continue
		}
		if m := reViteBase.FindSubmatch(raw); m != nil {
			base := strings.TrimRight(string(m[1]), "/")
			if reBasePath.MatchString(base) {
				return base
			}
		}
		return ""
	}
	return ""
}

// adjustStaticPlan applies the static-site shims to a Railpack Node
// static-site plan unless the repository brings its own Caddyfile.
func adjustStaticPlan(p *rpplan.BuildPlan, ownCaddyfile, multiPage bool, base string, bs state.BuilderSpec, s *state.BuildSummary, sink LogSink) {
	if ownCaddyfile {
		sink.Line("plan", state.StreamStdout, "Using the app's Caddyfile as is, so caching and 404 pages are up to it")
		return
	}
	off := func(id string) bool { return slices.Contains(bs.DisabledDecisions, state.Slug(id)) }
	on := staticShims{Cache: !off(staticCacheDecision), MultiPage: multiPage && !off(static404Decision)}
	if base != "" && !off(staticBaseDecision) {
		on.Base = base
	}
	if !on.Cache && !on.MultiPage && on.Base == "" {
		return
	}
	if err := adjustStaticServer(p, on); err != nil {
		s.Warnings = append(s.Warnings, state.BuildWarning{Code: "static-server-not-adjusted", Message: state.Clip("launchroom could not adjust the static site server, so browsers may keep old pages after a deploy: "+err.Error(), 1024)})
		return
	}
	var done []string
	if on.Cache {
		done = append(done, "hashed assets cached for a year, HTML revalidated")
	}
	if on.MultiPage {
		done = append(done, "unknown paths return 404")
	}
	if on.Base != "" {
		done = append(done, "served under "+on.Base)
	}
	sink.Line("plan", state.StreamStdout, "Adjusted the static site server: "+strings.Join(done, ", "))
}

// staticSiteInput is what decides whether the edge can serve a static site
// without its container (D149, docs/04 §3.3).
type staticSiteInput struct {
	// Provider is Railpack's provider: "node" (an SPA) or "staticfile".
	Provider string
	// OwnCaddyfile: the repository has a Caddyfile or Caddyfile.template.
	OwnCaddyfile bool
	// Workspace: a monorepo workspace build.
	Workspace bool
	// StartCommand is the service's start command, if any.
	StartCommand string
	// Off: decision edge-static is turned off ("Run as a container").
	Off bool
	// Base is the path the site was built for, "" for the root.
	Base string
}

// staticStartCommand is how Railpack's static deploys start Caddy.
const staticStartCommand = "caddy run --config "

// staticSite decides whether the image is a static site the edge serves
// from its files (summary.static) or one that keeps its container, and why
// (summary.staticKept). It reads the Caddyfile Railpack wrote (after the
// container's own adjustments, so the 404 and fallback behaviour match):
// exactly one `root *` line and Railpack's try_files, or the container stays.
// When unsure, the container stays.
func staticSite(p *rpplan.BuildPlan, in staticSiteInput) (*state.StaticOutput, state.StaticKept) {
	switch {
	case in.Off:
		return nil, state.StaticKeptTurnedOff
	case in.OwnCaddyfile:
		return nil, state.StaticKeptCaddyfile
	case in.Workspace:
		return nil, state.StaticKeptWorkspace
	case strings.TrimSpace(in.StartCommand) != "":
		return nil, state.StaticKeptStartCommand
	}
	step := staticCaddyStep
	if in.Provider == "staticfile" {
		step = "build"
	}
	cf := ""
	for i := range p.Steps {
		if p.Steps[i].Name == step {
			cf = p.Steps[i].Assets[phpCaddyfileAsset]
		}
	}
	if cf == "" || !strings.HasPrefix(p.Deploy.StartCmd, staticStartCommand) {
		return nil, state.StaticKeptUnknownServer
	}
	// One root: the 404 block adjustStaticServer adds repeats it.
	var roots []string
	for _, m := range caddyRoot.FindAllStringSubmatch(cf, -1) {
		if !slices.Contains(roots, m[1]) {
			roots = append(roots, m[1])
		}
	}
	tries := caddyTryFiles.FindAllStringSubmatch(cf, -1)
	if len(roots) != 1 || len(tries) != 1 {
		return nil, state.StaticKeptUnknownServer
	}
	root := roots[0]
	if !strings.HasPrefix(root, "/") {
		// Railpack's deploy runs in /app.
		root = path.Join("/app", root)
	}
	out := &state.StaticOutput{Root: state.ContainerPath(root), SPA: tries[0][2] != ""}
	if out.Root.Validate() != nil {
		return nil, state.StaticKeptUnknownServer
	}
	if in.Base != "" {
		b := state.RoutePathPrefix(in.Base)
		if b.Validate() != nil {
			return nil, state.StaticKeptUnknownServer
		}
		out.Base = b
	}
	return out, ""
}

// describeStatic is the plan line for the decision.
func describeStatic(out *state.StaticOutput, kept state.StaticKept) string {
	if out != nil {
		line := "Served by the edge without a container: files from " + string(out.Root)
		if out.SPA {
			line += ", unknown paths get index.html"
		}
		return line
	}
	why := map[state.StaticKept]string{
		state.StaticKeptTurnedOff:     "Run as a container is on",
		state.StaticKeptCaddyfile:     "the repository has its own Caddyfile",
		state.StaticKeptWorkspace:     "it builds in a monorepo workspace",
		state.StaticKeptStartCommand:  "it has a start command",
		state.StaticKeptUnknownServer: "launchroom couldn't read its static server's setup",
	}[kept]
	return "Runs as a container because " + why
}
