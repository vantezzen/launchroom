package lrbotcheck

import (
	"embed"
	"encoding/json"
	"fmt"
	"net/netip"
	"strings"
)

// Search engines that pass the bot check (D158): a request whose user agent
// names one of them passes only from that engine's published address
// ranges, pinned here with each release (like the Cloudflare ranges in
// launchroomd). A user agent alone is trivially forged, so a request that
// claims to be a search engine from anywhere else is checked like any
// browser. No reverse DNS: a lookup per request would put the resolver in
// the request path (latency, a lever for floods) for engines whose ranges
// are published anyway.
//
// crawlers/*.json are the engines' own files, unchanged:
//
//	googlebot.json   https://developers.google.com/static/search/apis/ipranges/googlebot.json
//	bingbot.json     https://www.bing.com/toolbox/bingbot.json
//	applebot.json    https://search.developer.apple.com/applebot.json
//	duckduckbot.json https://duckduckgo.com/duckduckbot.json
//
// `make update-crawler-ranges` downloads them again; the tests check that
// each still parses and holds ranges.

//go:embed crawlers/*.json
var crawlerFiles embed.FS

// CrawlerInfo is one search engine.
type CrawlerInfo struct {
	Name string
	// Tokens are the user agent product tokens (case-insensitive).
	Tokens []string
	file   string
	ranges []netip.Prefix
}

// Has reports whether addr is in the engine's published ranges.
func (c *CrawlerInfo) Has(addr netip.Addr) bool {
	for _, p := range c.ranges {
		if p.Contains(addr) {
			return true
		}
	}
	return false
}

// Ranges are the engine's published ranges.
func (c *CrawlerInfo) Ranges() []netip.Prefix { return c.ranges }

// Crawlers are the verified search engines.
var Crawlers = []*CrawlerInfo{
	{Name: "Google", Tokens: []string{"googlebot", "google-inspectiontool", "googleother", "storebot-google"}, file: "googlebot.json"},
	{Name: "Bing", Tokens: []string{"bingbot"}, file: "bingbot.json"},
	{Name: "Apple", Tokens: []string{"applebot"}, file: "applebot.json"},
	{Name: "DuckDuckGo", Tokens: []string{"duckduckbot"}, file: "duckduckbot.json"},
}

func init() {
	for _, c := range Crawlers {
		ranges, err := loadRanges(c.file)
		if err != nil {
			panic(err)
		}
		c.ranges = ranges
	}
}

// loadRanges reads one engine's file ({"prefixes": [{"ipv4Prefix"} or {"ipv6Prefix"}]}).
func loadRanges(name string) ([]netip.Prefix, error) {
	data, err := crawlerFiles.ReadFile("crawlers/" + name)
	if err != nil {
		return nil, err
	}
	var f struct {
		Prefixes []struct {
			V4 string `json:"ipv4Prefix"`
			V6 string `json:"ipv6Prefix"`
		} `json:"prefixes"`
	}
	if err := json.Unmarshal(data, &f); err != nil {
		return nil, fmt.Errorf("lr_bot_check: %s: %w", name, err)
	}
	out := make([]netip.Prefix, 0, len(f.Prefixes))
	for _, p := range f.Prefixes {
		s := p.V4 + p.V6
		pr, err := netip.ParsePrefix(s)
		if err != nil {
			return nil, fmt.Errorf("lr_bot_check: %s: %w", name, err)
		}
		// Never trust a range wider than an IPv4 /8 or an IPv6 /16.
		if (pr.Addr().Is4() && pr.Bits() < 8) || (pr.Addr().Is6() && pr.Bits() < 16) {
			return nil, fmt.Errorf("lr_bot_check: %s: range %s is too wide", name, s)
		}
		out = append(out, pr.Masked())
	}
	if len(out) == 0 {
		return nil, fmt.Errorf("lr_bot_check: %s has no ranges", name)
	}
	return out, nil
}

// ClaimedCrawler is the search engine a user agent names, or nil.
func ClaimedCrawler(ua string) *CrawlerInfo {
	if ua == "" {
		return nil
	}
	lower := strings.ToLower(ua)
	for _, c := range Crawlers {
		for _, t := range c.Tokens {
			if strings.Contains(lower, t) {
				return c
			}
		}
	}
	return nil
}
