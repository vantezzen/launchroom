package caddy

import (
	"archive/tar"
	"bytes"
	"io"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Static sites served by the edge (D149, docs/05 §4.3): a route (or a
// path) with static is answered by file_server from the site's folder in
// the static volume, which Caddy mounts read-only at names.CaddyStaticMount.

// Cache headers of static files: hashed assets never change under their
// name; everything else (HTML above all) is revalidated on every request,
// cheaply, with the ETag and Last-Modified file_server sends.
const (
	cacheImmutable  = "public, max-age=31536000, immutable"
	cacheRevalidate = "no-cache"
)

// staticRoutes are the subroute entries that serve a static site (root
// empty: its files aren't complete on this edge, 503). Lookup: the path,
// the path plus ".html", the path's index.html (Railpack's own static
// server does the same). A miss is /index.html with 200 for a single-page
// app (never for a hashed asset path: a missing chunk must not be cached
// for a year as HTML; the fallback sites' hashed files are tried first),
// else the build's /404.html with 404, else the edge's
// 404 page. Responses are pre-compressed copies when the client accepts
// them (zstd, then gzip), made when the files were copied.
func (o Options) staticRoutes(s *state.RouteStatic, roots map[state.StaticSiteID]string) []any {
	root := staticRoot(roots, s.Site)
	if root == "" {
		return []any{obj{"handle": o.withTraceVars([]any{o.page(pageUnavailable, 503)}, traceOriginVar, traceOriginUnavailable)}}
	}
	hashed := append([]string(nil), state.HashedAssetDirs...)
	var sub []any
	if s.Base != "" {
		sub = append(sub, obj{"handle": []any{obj{"handler": "rewrite", "strip_path_prefix": string(s.Base)}}})
	}
	sub = append(sub,
		obj{
			"match":  []any{obj{"path": hashed}},
			"handle": []any{staticHeaders(cacheImmutable)},
		},
		obj{
			"match":  []any{obj{"not": []any{obj{"path": hashed}}}},
			"handle": []any{staticHeaders(cacheRevalidate)},
		},
		obj{
			"match": []any{obj{"file": obj{"root": root, "try_files": []string{
				"{http.request.uri.path}", "{http.request.uri.path}.html", "{http.request.uri.path}/index.html",
			}}}},
			"handle":   []any{obj{"handler": "rewrite", "uri": "{http.matchers.file.relative}"}, fileServer(root, 0)},
			"terminal": true,
		},
	)
	// Hashed assets of the previous deployments (asset bridging): only the
	// exact file, only under the hashed folders.
	for _, id := range s.Fallback {
		prev := staticRoot(roots, id)
		if prev == "" {
			continue
		}
		sub = append(sub, obj{
			"match":    []any{obj{"path": hashed, "file": obj{"root": prev, "try_files": []string{"{http.request.uri.path}"}}}},
			"handle":   []any{fileServer(prev, 0)},
			"terminal": true,
		})
	}
	if s.SPA {
		sub = append(sub, obj{
			"match":    []any{obj{"not": []any{obj{"path": hashed}}}},
			"handle":   []any{obj{"handler": "rewrite", "uri": "/index.html"}, fileServer(root, 0)},
			"terminal": true,
		})
	} else {
		sub = append(sub, obj{
			"match":    []any{obj{"file": obj{"root": root, "try_files": []string{"/404.html"}}}},
			"handle":   []any{obj{"handler": "rewrite", "uri": "/404.html"}, fileServer(root, 404)},
			"terminal": true,
		})
	}
	sub = append(sub, obj{"handle": o.withTraceVars([]any{o.page(pageNotFound, 404)}, traceOriginVar, traceOriginEdge)})
	return []any{obj{"handle": []any{obj{"handler": "subroute", "routes": sub}}}}
}

// staticRoot is a site's folder when it is ready and inside the static
// mount (defence in depth: nothing else is ever served).
func staticRoot(roots map[state.StaticSiteID]string, id state.StaticSiteID) string {
	r := roots[id]
	if !strings.HasPrefix(r, names.CaddyStaticMount+"/") {
		return ""
	}
	return r
}

// staticHeaders are the response headers of a static file. nosniff like
// Railpack's own static server; the cache header is replaced by the
// edge's own pages (no-store) when a lookup fails.
func staticHeaders(cache string) obj {
	return obj{"handler": "headers", "response": obj{"set": obj{
		"Cache-Control":          []string{cache},
		"X-Content-Type-Options": []string{"nosniff"},
	}}}
}

// fileServer serves files from root with the pre-compressed copies;
// status 0 keeps file_server's own (200, 304, 206, …).
func fileServer(root string, status int) obj {
	fs := obj{
		"handler":             "file_server",
		"root":                root,
		"precompressed":       obj{"zstd": obj{}, "gzip": obj{}},
		"precompressed_order": []string{"zstd", "gzip"},
	}
	if status != 0 {
		fs["status_code"] = status
	}
	return fs
}

// tarFile returns the content of the first regular file of a small tar
// archive (Docker's archive of one file).
func tarFile(archive []byte) (string, error) {
	tr := tar.NewReader(bytes.NewReader(archive))
	for {
		h, err := tr.Next()
		if err != nil {
			return "", err
		}
		if h.Typeflag != tar.TypeReg {
			continue
		}
		raw, err := io.ReadAll(io.LimitReader(tr, 4096))
		return string(raw), err
	}
}
