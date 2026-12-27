package build

import (
	"encoding/json"
	"path"
	"strings"
	"sync"

	"github.com/vantezzen/launchroom/daemon/internal/build/nextadapter"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// nextCapture forwards build log lines and picks up the one-line summary the
// launchroom Next.js adapter prints after `next build`
// ("#12 launchroom-next-summary {…}"). The line is build output, i.e. app
// controlled: it only ever describes the app's own build and is validated
// like any other summary field.
type nextCapture struct {
	sink LogSink
	// appDir is the app's folder in the image.
	appDir string
	mu     sync.Mutex
	info   *state.NextBuildInfo
	assets *state.AssetOutput
}

func (c *nextCapture) Line(step string, stream state.LogStream, text string) {
	if i := strings.Index(text, nextadapter.SummaryMarker+"{"); i >= 0 && stream == state.StreamStdout {
		if info, assets := parseNextSummary(text[i+len(nextadapter.SummaryMarker):], c.appDir); info != nil {
			c.mu.Lock()
			c.info, c.assets = info, assets
			c.mu.Unlock()
		}
	}
	c.sink.Line(step, stream, text)
}

func (c *nextCapture) result() (*state.NextBuildInfo, *state.AssetOutput) {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.info, c.assets
}

// nextSummary is the adapter's LaunchroomNextSummary (packages/next-adapter/src/manifest.ts).
type nextSummary struct {
	V                 int     `json:"v"`
	AdapterVersion    string  `json:"adapterVersion"`
	NextVersion       string  `json:"nextVersion"`
	DeploymentID      *string `json:"deploymentId"`
	ServerEntry       *string `json:"serverEntry"`
	Middleware        bool    `json:"middleware"`
	MiddlewareRuntime *string `json:"middlewareRuntime"`
	ImageOptimization bool    `json:"imageOptimization"`
	Sharp             bool    `json:"sharp"`
	CacheHandler      bool    `json:"cacheHandler"`
	// CacheHandlerSource is "launchroom", "own" or null (adapter 0.3.0 on).
	CacheHandlerSource *string `json:"cacheHandlerSource"`
	Routes             struct {
		AppPages    int `json:"appPages"`
		AppRoutes   int `json:"appRoutes"`
		Pages       int `json:"pages"`
		PagesAPI    int `json:"pagesApi"`
		StaticFiles int `json:"staticFiles"`
		Prerendered int `json:"prerendered"`
		ISR         int `json:"isr"`
		Edge        int `json:"edge"`
	} `json:"routes"`
	ISRRoutes []string `json:"isrRoutes"`
	// Assets are the hashed files (adapter 0.4.0 on); null when only the app can serve them.
	Assets *struct {
		Dir     string            `json:"dir"`
		Path    string            `json:"path"`
		Headers map[string]string `json:"headers"`
	} `json:"assets"`
}

// parseNextSummary turns the adapter's summary JSON into a valid
// NextBuildInfo and, for a build with hashed files the edge can serve, where
// they are in the image (appDir: the app's folder there). Unusable values are
// dropped, an unusable summary is nil.
func parseNextSummary(raw, appDir string) (*state.NextBuildInfo, *state.AssetOutput) {
	if len(raw) > 16<<10 {
		return nil, nil
	}
	var s nextSummary
	if err := json.Unmarshal([]byte(strings.TrimSpace(raw)), &s); err != nil || s.V != 1 {
		return nil, nil
	}
	r := s.Routes
	info := &state.NextBuildInfo{
		AdapterVersion: state.Semver(s.AdapterVersion), NextVersion: state.Semver(s.NextVersion),
		Middleware: s.Middleware, ImageOptimization: s.ImageOptimization, Sharp: s.Sharp, CacheHandler: s.CacheHandler,
		Routes: state.NextRouteCounts{
			AppPages: r.AppPages, AppRoutes: r.AppRoutes, Pages: r.Pages, PagesAPI: r.PagesAPI,
			StaticFiles: r.StaticFiles, Prerendered: r.Prerendered, ISR: r.ISR, Edge: r.Edge,
		},
	}
	if s.DeploymentID != nil && len(*s.DeploymentID) <= 128 {
		info.DeploymentID = *s.DeploymentID
	}
	if s.ServerEntry != nil && state.RelPath(*s.ServerEntry).Validate() == nil {
		info.ServerEntry = state.RelPath(*s.ServerEntry)
	}
	if s.CacheHandlerSource != nil && s.CacheHandler {
		if src := state.NextCacheHandler(*s.CacheHandlerSource); src.Validate() == nil {
			info.CacheHandlerSource = src
		}
	}
	if s.MiddlewareRuntime != nil {
		info.MiddlewareRuntime = ident(*s.MiddlewareRuntime)
	}
	for _, p := range s.ISRRoutes {
		if hp := state.HTTPPath(p); hp.Validate() == nil && len(info.ISRRoutes) < 32 {
			info.ISRRoutes = append(info.ISRRoutes, hp)
		}
	}
	if info.Validate() != nil {
		return nil, nil
	}
	return info, s.assets(appDir)
}

// assets is where the hashed files are in the image, or nil when the report
// names anything but the standalone output's static folder.
func (s *nextSummary) assets(appDir string) *state.AssetOutput {
	a := s.Assets
	if a == nil || state.RelPath(a.Dir).Validate() != nil || !strings.HasPrefix(a.Dir, ".next/standalone/") || !strings.HasSuffix(a.Path, "/_next/static") {
		return nil
	}
	out := &state.AssetOutput{Root: state.ContainerPath(path.Join(appDir, a.Dir)), Path: state.RoutePathPrefix(a.Path)}
	if s.DeploymentID != nil {
		out.Version = state.AssetVersion(*s.DeploymentID)
	}
	for name, v := range a.Headers {
		if out.Headers == nil {
			out.Headers = map[state.HeaderName]string{}
		}
		out.Headers[state.HeaderName(name)] = v
	}
	if out.Validate() != nil {
		return nil
	}
	return out
}
