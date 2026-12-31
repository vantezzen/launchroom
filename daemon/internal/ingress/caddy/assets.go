package caddy

import (
	"maps"
	"regexp"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// assetRoutes answer requests for an app's hashed files from the edge's
// copies (D171, docs/05 §4.5): the version named in ?dpl= first, then the
// newest that has the file. Everything else passes on to the app unchanged,
// also while no version's files are copied yet.
func assetRoutes(a *state.RouteAssets, roots map[state.StaticSiteID]string) []any {
	if a == nil {
		return nil
	}
	prefix := string(a.Path)
	headers := maps.Clone(a.Headers)
	if headers == nil {
		headers = map[state.HeaderName]string{}
	}
	headers["Cache-Control"] = cacheImmutable
	serve := func(root string, query obj) obj {
		// The path is only rewritten once the file is there, so a miss
		// reaches the app as it came.
		match := obj{"file": obj{"root": root, "try_files": []string{"/{http.regexp." + assetMatch + ".1}"}}}
		if query != nil {
			match["query"] = query
		}
		return obj{
			"match":    []any{match},
			"handle":   []any{headersHandler(headers), obj{"handler": "rewrite", "strip_path_prefix": prefix}, fileServer(root, 0)},
			"terminal": true,
		}
	}
	var named, newest []any
	for i, v := range a.Versions {
		root := staticRoot(roots, v.Site)
		if root == "" {
			continue
		}
		if v.Version != "" && i > 0 {
			named = append(named, serve(root, obj{"dpl": []string{string(v.Version)}}))
		}
		newest = append(newest, serve(root, nil))
	}
	if len(newest) == 0 {
		return nil
	}
	return []any{obj{
		"match": []any{obj{
			"method":      []string{"GET", "HEAD"},
			"path_regexp": obj{"name": assetMatch, "pattern": "^" + regexp.QuoteMeta(prefix) + "/(.+)$"},
		}},
		"handle": []any{obj{"handler": "subroute", "routes": append(named, newest...)}},
	}}
}

// hashedFilesFirst answer requests for hashed files the edge has before the
// firewall: they never reach an app, and the firewall's rules took two thirds
// of the CPU of such a request (D191). Only an exact file ends here; every
// other request goes on to the firewall as it came. Pages stay behind it,
// also those of static sites: their scripts can read the query. A protected
// route or one with path rules keeps the order of appRoutes.
func hashedFilesFirst(r Route) []any {
	if r.Spec.Protection != nil || len(r.Spec.Paths) > 0 {
		return nil
	}
	var files []any
	if s := r.Spec.Static; s == nil {
		files = assetRoutes(r.Spec.Assets, r.StaticRoots)
	} else if root := staticRoot(r.StaticRoots, s.Site); root != "" && s.Base == "" {
		files = []any{obj{
			"match": []any{obj{
				"method": []string{"GET", "HEAD"}, "path": state.HashedAssetDirs,
				"file": obj{"root": root, "try_files": []string{"{http.request.uri.path}"}},
			}},
			"handle":   []any{staticHeaders(cacheImmutable), fileServer(root, 0)},
			"terminal": true,
		}}
	}
	if len(files) == 0 {
		return nil
	}
	if hdr := headersHandler(r.Spec.Headers); hdr != nil {
		files = append([]any{obj{"match": files[0].(obj)["match"], "handle": []any{hdr}}}, files...) //nolint:forcetypeassert // built above
	}
	return files
}

// assetMatch names the path match whose first group is the file.
const assetMatch = "lr_asset"
