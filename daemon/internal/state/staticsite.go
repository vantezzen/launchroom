package state

import (
	"crypto/sha256"
	"encoding/hex"
	"regexp"
	"strings"
)

// ---- Static sites served by the edge (D149, daemon feature "edgeStatic") ----
//
// A static build (a Vite or Astro site, a Next.js export, plain HTML) runs
// no container: every edge copies the build output out of the image into a
// directory of its own and Caddy serves it with file_server (docs/04 §3.3,
// docs/05 §4.3).

// FeatureEdgeStatic announces NodeState.staticSites, RouteSpec.static,
// RoutePath.static and Report.staticSites. launchroomd announces it only
// while the static volume is mounted in Caddy and in its own container.
const FeatureEdgeStatic DaemonFeature = "edgeStatic"

// Limits of a static site.
const (
	// MaxStaticSiteBytes bounds the files of one site (before the
	// compressed copies launchroomd adds).
	MaxStaticSiteBytes int64 = 1 << 30
	// MaxStaticSiteFiles bounds the files of one site.
	MaxStaticSiteFiles = 100000
	// maxStaticMessage bounds StaticSiteStatus.message.
	maxStaticMessage = 1024
)

var reStaticSiteID = regexp.MustCompile(`^[0-9a-f]{64}$`)

// StaticSiteID names the files of one static build on an edge: the
// lowercase hex SHA-256 of "<image>\n<root>" (StaticSiteIDFor). It is
// content-addressed, so a promotion or a rollback of the same image reuses
// the files, and launchroomd checks it against the image and root it is
// given.
type StaticSiteID string

// ProtocolSchema implements SchemaDescriber.
func (StaticSiteID) ProtocolSchema() ScalarSchema { return strSchema(reStaticSiteID, 64) }

// Validate checks the grammar.
func (v StaticSiteID) Validate() error {
	return checkPattern("static site id", string(v), reStaticSiteID, 64)
}

// StaticSiteIDFor is the id of the site built from root inside image.
func StaticSiteIDFor(image ImageRef, root ContainerPath) StaticSiteID {
	sum := sha256.Sum256([]byte(string(image) + "\n" + string(root)))
	return StaticSiteID(hex.EncodeToString(sum[:]))
}

// StaticSiteSpec is one static site an edge keeps on disk: launchroomd
// pulls image (digest-pinned, from launchroom's registry), copies the
// directory root out of it through a container it never starts, and keeps
// the files until the site leaves NodeState.staticSites. The dashboard lists
// the sites routes serve plus the previous deployments' sites it keeps for
// instant rollbacks.
type StaticSiteSpec struct {
	ID StaticSiteID `json:"id"`
	// Image is the built image of the deployment.
	Image ImageRef `json:"image"`
	// Root is the folder inside the image that holds the site (the build's
	// summary.static.root).
	Root ContainerPath `json:"root"`
	// Service is the service the site belongs to (logs only).
	Service ServiceID `json:"service"`
}

func (s *StaticSiteSpec) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".image", s.Image)
	e.check(p+".root", s.Root)
	e.check(p+".service", s.Service)
	if s.ID.Validate() == nil && s.Image.Validate() == nil && s.Root.Validate() == nil && StaticSiteIDFor(s.Image, s.Root) != s.ID {
		e.addf(p+".id", "is not the id of this image and root")
	}
	if !strings.HasPrefix(string(s.Image), RegistryAddress+"/apps/") {
		e.addf(p+".image", "must be an app image in launchroom's registry (%s/apps/…)", RegistryAddress)
	}
}

// RouteStatic serves a route (or a path of one) from a static site's files
// instead of proxying it. Files are looked up as the path, the path plus
// ".html", then the path's index.html. A miss answers /index.html with 200
// when spa is set; otherwise the site's /404.html with 404 when the build has
// one, else the edge's own 404 page. Hashed assets are cached for a year,
// everything else revalidates.
type RouteStatic struct {
	Site StaticSiteID `json:"site"`
	// SPA falls back to /index.html for unknown paths (single-page apps).
	SPA bool `json:"spa,omitzero"`
	// Base is the path the site was built for (Vite's base); it is removed
	// before the lookup. Omitted: the root.
	Base RoutePathPrefix `json:"base,omitzero"`
	// Fallback are earlier sites of the same service (newest first) whose
	// files under the hashed asset folders are still served when site has
	// no such file: a visitor who loaded the previous version keeps getting
	// its chunks during and after a deploy. Each must be in staticSites.
	Fallback []StaticSiteID `json:"fallback,omitzero" jsonschema:"nullable,maxItems=3,uniqueItems=true"`
}

// MaxStaticFallback bounds RouteStatic.fallback.
const MaxStaticFallback = 3

func (s *RouteStatic) validate(e *errs, p string, sites map[StaticSiteID]bool) {
	e.check(p+".site", s.Site)
	if sites != nil && !sites[s.Site] {
		e.addf(p+".site", "references unknown static site %s", s.Site)
	}
	if s.Base != "" {
		e.check(p+".base", s.Base)
	}
	checkCount(e, p+".fallback", len(s.Fallback), 0, MaxStaticFallback)
	for i, f := range s.Fallback {
		fp := idx(p+".fallback", i)
		e.check(fp, f)
		if f == s.Site {
			e.addf(fp, "is the route's own site")
		}
		if sites != nil && !sites[f] {
			e.addf(fp, "references unknown static site %s", f)
		}
	}
	unique(e, p+".fallback", s.Fallback)
}

// Sites are the route's site and its fallbacks.
func (s *RouteStatic) Sites() []StaticSiteID {
	return append([]StaticSiteID{s.Site}, s.Fallback...)
}

// StaticSiteState is how far an edge got with a site's files.
type StaticSiteState string

// Static site states.
const (
	// StaticSitePending: the image is being pulled or the files copied.
	StaticSitePending StaticSiteState = "pending"
	// StaticSiteReady: the files are complete and served.
	StaticSiteReady StaticSiteState = "ready"
	// StaticSiteFailed: the copy failed (failure says why); retried with
	// backoff while the site stays listed.
	StaticSiteFailed StaticSiteState = "failed"
)

var staticSiteStates = []string{string(StaticSitePending), string(StaticSiteReady), string(StaticSiteFailed)}

// ProtocolSchema implements SchemaDescriber.
func (StaticSiteState) ProtocolSchema() ScalarSchema { return enumSchema(staticSiteStates) }

// Validate checks the value.
func (v StaticSiteState) Validate() error {
	return checkEnum("static site state", string(v), staticSiteStates)
}

// StaticSiteFailure says why a site's files could not be copied.
type StaticSiteFailure string

// Static site failures.
const (
	// StaticFailureImage: the image could not be pulled or read.
	StaticFailureImage StaticSiteFailure = "image"
	// StaticFailureNoRoot: the image has no folder at root.
	StaticFailureNoRoot StaticSiteFailure = "no_root"
	// StaticFailureTooLarge: more than MaxStaticSiteBytes.
	StaticFailureTooLarge StaticSiteFailure = "too_large"
	// StaticFailureTooManyFiles: more than MaxStaticSiteFiles.
	StaticFailureTooManyFiles StaticSiteFailure = "too_many_files"
	// StaticFailureDisk: not enough free disk for the files.
	StaticFailureDisk StaticSiteFailure = "disk"
	// StaticFailureInternal: anything else (the message says what).
	StaticFailureInternal StaticSiteFailure = "internal"
)

var staticSiteFailures = []string{
	string(StaticFailureImage), string(StaticFailureNoRoot), string(StaticFailureTooLarge),
	string(StaticFailureTooManyFiles), string(StaticFailureDisk), string(StaticFailureInternal),
}

// ProtocolSchema implements SchemaDescriber.
func (StaticSiteFailure) ProtocolSchema() ScalarSchema { return enumSchema(staticSiteFailures) }

// Validate checks the value.
func (v StaticSiteFailure) Validate() error {
	return checkEnum("static site failure", string(v), staticSiteFailures)
}

// StaticSiteStatus is an edge's view of one site of NodeState.staticSites
// (Report.staticSites).
type StaticSiteStatus struct {
	ID    StaticSiteID    `json:"id"`
	State StaticSiteState `json:"state"`
	// Files and Bytes count the site's files (not the compressed copies);
	// set once ready.
	Files int   `json:"files,omitzero" jsonschema:"minimum=0"`
	Bytes int64 `json:"bytes,omitzero" jsonschema:"minimum=0"`
	// Failure and Message say why a failed copy failed.
	Failure StaticSiteFailure `json:"failure,omitzero"`
	Message string            `json:"message,omitzero" jsonschema:"maxLength=1024"`
}

func (s *StaticSiteStatus) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".state", s.State)
	if s.Files < 0 || s.Files > MaxStaticSiteFiles {
		e.addf(p+".files", "must be 0-%d", MaxStaticSiteFiles)
	}
	if s.Bytes < 0 {
		e.addf(p+".bytes", "must be >= 0")
	}
	if s.Failure != "" {
		e.check(p+".failure", s.Failure)
	}
	checkText(e, p+".message", s.Message, maxStaticMessage)
}

// StaticOutput is what a static build hands the edge (BuildSummary.static):
// where the files are in the image and how to serve them. Only builds
// launchroom planned itself have it, and only when nothing needs a process
// (docs/04 §3.3).
type StaticOutput struct {
	// Root is the folder inside the image with the site's files.
	Root ContainerPath `json:"root"`
	// SPA: unknown paths get /index.html (a single-page app).
	SPA bool `json:"spa,omitzero"`
	// Base is the path the site was built for (Vite's base), "" for the root.
	Base RoutePathPrefix `json:"base,omitzero"`
}

func (s *StaticOutput) validate(e *errs, p string) {
	e.check(p+".root", s.Root)
	if s.Base != "" {
		e.check(p+".base", s.Base)
	}
}

// StaticKept says why a static site build keeps its container
// (BuildSummary.staticKept): the edge can't do what it needs.
type StaticKept string

// Reasons a static site keeps its container.
const (
	// StaticKeptCaddyfile: the repository brings its own Caddyfile.
	StaticKeptCaddyfile StaticKept = "own-caddyfile"
	// StaticKeptWorkspace: a monorepo workspace build.
	StaticKeptWorkspace StaticKept = "workspace"
	// StaticKeptStartCommand: a start command is set.
	StaticKeptStartCommand StaticKept = "start-command"
	// StaticKeptTurnedOff: "Run as a container" (decision edge-static off).
	StaticKeptTurnedOff StaticKept = "turned-off"
	// StaticKeptUnknownServer: the static server isn't Railpack's usual one.
	StaticKeptUnknownServer StaticKept = "unknown-server"
)

var staticKeptReasons = []string{
	string(StaticKeptCaddyfile), string(StaticKeptWorkspace), string(StaticKeptStartCommand),
	string(StaticKeptTurnedOff), string(StaticKeptUnknownServer),
}

// ProtocolSchema implements SchemaDescriber.
func (StaticKept) ProtocolSchema() ScalarSchema { return enumSchema(staticKeptReasons) }

// Validate checks the value.
func (v StaticKept) Validate() error {
	return checkEnum("static kept reason", string(v), staticKeptReasons)
}

// EdgeStaticDecision is the build decision "Served by the edge"; listing it
// in BuilderSpec.disabledDecisions keeps the container ("Run as a
// container").
const EdgeStaticDecision = "edge-static"

// HashedAssetDirs hold content-hashed build output (Vite, Astro, Next.js
// export, Create React App): a changed file gets a new name, so a year of
// caching is safe. Both the edge (file_server) and a static site's own
// container use this list.
var HashedAssetDirs = []string{"/assets/*", "/_astro/*", "/_next/static/*", "/static/js/*", "/static/css/*", "/static/media/*"}

// validateStatic checks a route's static serving and its paths' (sites:
// the document's staticSites).
func (r RouteSpec) validateStatic(e *errs, p string, sites map[StaticSiteID]bool) {
	if r.Static != nil {
		r.Static.validate(e, p+".static", sites)
		switch {
		case r.Stopped:
			e.addf(p+".static", "a stopped route serves no files")
		case r.Maintenance:
			e.addf(p+".static", "a route in maintenance serves no files")
		case r.Redirect != nil:
			e.addf(p+".static", "a redirect route serves no files")
		case r.ClientAuth != nil:
			e.addf(p+".static", "a route with client certificates serves no files")
		}
	}
	for i, rp := range r.Paths {
		if rp.Static == nil {
			continue
		}
		pp := idx(p+".paths", i)
		rp.Static.validate(e, pp+".static", sites)
		if len(rp.Upstreams) > 0 {
			e.addf(pp+".upstreams", "a static path has no upstreams")
		}
	}
}
