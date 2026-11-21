package lrwake

import (
	"net/http"
	"strings"
)

// botKeywords are the user agent keywords of the access log reduction
// (traffic.Reductions in launchroomd): such clients always wait for the app.
var botKeywords = []string{
	"bot", "crawl", "spider", "slurp", "archiver", "externalhit", "headless", "lighthouse", "monitor", "preview",
	"curl", "wget", "python", "httpclient", "http-client", "okhttp", "java/", "libwww", "scrapy", "go-http",
}

// browserNavigation reports whether a request is a top-level browser
// navigation, the only kind that may see the wake screen (docs/24 §6.4).
func browserNavigation(r *http.Request) bool {
	if r.Method != http.MethodGet {
		return false
	}
	h := r.Header
	ua := h.Get("User-Agent")
	hasFetch := false
	for k := range h {
		if strings.HasPrefix(strings.ToLower(k), "sec-fetch-") {
			hasFetch = true
			break
		}
	}
	if hasFetch {
		if !strings.EqualFold(h.Get("Sec-Fetch-Mode"), "navigate") || !strings.EqualFold(h.Get("Sec-Fetch-Dest"), "document") {
			return false
		}
	} else if !strings.Contains(strings.ToLower(h.Get("Accept")), "text/html") || !strings.HasPrefix(ua, "Mozilla/") {
		return false
	}
	for _, name := range []string{"Sec-Purpose", "Purpose"} {
		for _, v := range h.Values(name) {
			v = strings.ToLower(v)
			if strings.Contains(v, "prefetch") || strings.Contains(v, "prerender") {
				return false
			}
		}
	}
	if h.Get("Upgrade") != "" || h.Get("Range") != "" {
		return false
	}
	lower := strings.ToLower(ua)
	for _, k := range botKeywords {
		if strings.Contains(lower, k) {
			return false
		}
	}
	return true
}
