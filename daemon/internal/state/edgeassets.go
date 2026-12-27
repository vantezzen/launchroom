package state

import (
	"fmt"
	"regexp"
	"strings"
)

// ---- Hashed assets served by the edge (D171, daemon feature "edgeAssets") ----
//
// An app that runs in a container (Next.js) has a folder of files that never
// change under their name. Every edge copies it out of the image like a
// static site (NodeState.staticSites) and answers requests for it before
// they reach the app, also from the versions before the current one: a page
// loaded before a deployment still finds its chunks (docs/05 §4.5).

// FeatureEdgeAssets announces RouteSpec.assets.
const FeatureEdgeAssets DaemonFeature = "edgeAssets"

const (
	// MaxAssetVersions bounds RouteAssets.versions.
	MaxAssetVersions = 6
	// MaxAssetHeaders bounds the headers of a build's assets.
	MaxAssetHeaders = 16
)

var reAssetVersion = regexp.MustCompile(`^[A-Za-z0-9_-]{1,128}$`)

// AssetVersion is the id a build puts into its asset URLs (Next.js:
// deploymentId, ?dpl=<id>).
type AssetVersion string

// ProtocolSchema implements SchemaDescriber.
func (AssetVersion) ProtocolSchema() ScalarSchema { return strSchema(reAssetVersion, 128) }

// Validate checks the grammar.
func (v AssetVersion) Validate() error {
	return checkPattern("asset version", string(v), reAssetVersion, 128)
}

// AssetOutput is a build's folder of hashed files (BuildSummary.assets). Set
// only when the edge can answer exactly as the app would.
type AssetOutput struct {
	// Root is the folder inside the image.
	Root ContainerPath `json:"root"`
	// Path is the URL path the app serves the folder at, with its base path.
	Path RoutePathPrefix `json:"path"`
	// Version is the id in the build's asset URLs (?dpl=).
	Version AssetVersion `json:"version,omitzero"`
	// Headers are response headers the app sets on every file there.
	Headers map[HeaderName]string `json:"headers,omitzero" jsonschema:"nullable"`
}

func (a *AssetOutput) validate(e *errs, p string) {
	e.check(p+".root", a.Root)
	e.check(p+".path", a.Path)
	if a.Version != "" {
		e.check(p+".version", a.Version)
	}
	validateAssetHeaders(e, p, a.Headers)
}

// Validate checks the build's report.
func (a *AssetOutput) Validate() error {
	e := &errs{}
	a.validate(e, "assets")
	return e.err()
}

func validateAssetHeaders(e *errs, p string, headers map[HeaderName]string) {
	if len(headers) > MaxAssetHeaders {
		e.addf(p+".headers", "at most %d headers", MaxAssetHeaders)
	}
	validateResponseHeaders(e, p, headers)
}

// validateResponseHeaders checks headers the edge sets on responses.
func validateResponseHeaders(e *errs, p string, headers map[HeaderName]string) {
	for name, v := range headers {
		hp := fmt.Sprintf("%s.headers[%q]", p, truncate(string(name)))
		e.check(hp, name)
		if DeniedResponseHeader(string(name)) {
			e.addf(hp, "launchroom sets or protects this header itself")
		}
		checkText(e, hp, v, maxHeaderValue)
		for _, c := range v {
			if c < 0x20 && c != '\t' || c == 0x7f {
				e.addf(hp, "contains control characters")
				break
			}
		}
		if strings.ContainsAny(v, "{}") {
			// Caddy would expand {placeholders} such as {env.*} in header values.
			e.addf(hp, "must not contain { or }")
		}
	}
}

// RouteAssets answers GET and HEAD requests under path from the files of
// these versions, newest first; a request that names a version (?dpl=) looks
// there first. A file none of them has goes to the app, so a version whose
// files aren't copied yet changes nothing. Protection, the firewall, rate
// limits and the allow-list apply as on any request of the route.
type RouteAssets struct {
	Path     RoutePathPrefix     `json:"path"`
	Versions []RouteAssetVersion `json:"versions" jsonschema:"minItems=1,maxItems=6"`
	// Headers are response headers to set on the files.
	Headers map[HeaderName]string `json:"headers,omitzero" jsonschema:"nullable"`
}

// RouteAssetVersion is one version's files.
type RouteAssetVersion struct {
	// Site is in NodeState.staticSites.
	Site    StaticSiteID `json:"site"`
	Version AssetVersion `json:"version,omitzero"`
}

// validateAssets checks a route's assets (sites: the document's staticSites).
func (r RouteSpec) validateAssets(e *errs, p string, sites map[StaticSiteID]bool) {
	a := r.Assets
	if a == nil {
		return
	}
	p += ".assets"
	if r.Stopped || r.Maintenance || r.Redirect != nil || r.Static != nil || r.ClientAuth != nil {
		e.addf(p, "only a route that proxies to an app has assets")
	}
	e.check(p+".path", a.Path)
	checkCount(e, p+".versions", len(a.Versions), 1, MaxAssetVersions)
	ids := make([]StaticSiteID, 0, len(a.Versions))
	for i, v := range a.Versions {
		vp := idx(p+".versions", i)
		e.check(vp+".site", v.Site)
		if sites != nil && !sites[v.Site] {
			e.addf(vp+".site", "references unknown static site %s", v.Site)
		}
		if v.Version != "" {
			e.check(vp+".version", v.Version)
		}
		ids = append(ids, v.Site)
	}
	unique(e, p+".versions", ids)
	validateAssetHeaders(e, p, a.Headers)
}
