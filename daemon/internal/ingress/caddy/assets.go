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

// assetMatch names the path match whose first group is the file.
const assetMatch = "lr_asset"
