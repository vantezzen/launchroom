//go:build integration

package integration

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"html"
	"io"
	"math/bits"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	bcLogHost   = "botlog.localhost"
	bcBrowser   = "Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0"
	bcGooglebot = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
	bcHTML      = "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"
	bcVisitor   = "198.51.100.7"
	bcGoogleIP  = "66.249.66.1" // Googlebot's published 66.249.66.0/27
)

var bcChallenge = regexp.MustCompile(`data-c="([^"]+)" data-d="(\d+)" data-r="([^"]*)"`)

// TestBotCheck (D158) runs launchroom's Caddy with the bot check module and
// the team's key: a browser-like GET gets the challenge page, solving it
// sets the pass cookie and the app answers, curl, API calls, robots.txt and
// excluded paths go straight through, a search engine passes from its
// published range and is challenged from anywhere else, Log only never
// blocks, and everything is counted in the request metrics. Loopback plays
// Cloudflare's range, so CF-Connecting-IP picks the visitor's address.
func TestBotCheck(t *testing.T) {
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	insp, err := api.ImageInspect(t.Context(), localCaddyImage)
	_ = api.Close()
	if err != nil {
		t.Skipf("%s is not loaded (run `make caddy-image`): %v", localCaddyImage, err)
	}
	if insp.Config == nil || !caddy.BotCheckSupported(insp.Config.Labels) {
		t.Skipf("%s has no bot check module (label %s)", localCaddyImage, caddy.LabelBotCheck)
	}

	w := setupWafEdgeWith(t, func(e *env) func(state.Sealed, state.IngressSecretPurpose) (map[string]secret.Secret, error) {
		return func(s state.Sealed, p state.IngressSecretPurpose) (map[string]secret.Secret, error) {
			return sealed.OpenIngressSecret(s, e.key, e.serverID, p)
		}
	}, caddy.Options{CloudflareRanges: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")}})
	key := make([]byte, 32)
	if _, err := io.ReadFull(rand.Reader, key); err != nil {
		t.Fatal(err)
	}
	sealedKey, err := sealed.SealJSON(state.IngressSecret{ServerID: w.serverID, Purpose: state.IngressSecretBotCheck, Values: map[string]secret.Secret{
		"key": secret.Secret(base64.StdEncoding.EncodeToString(key)), "keyId": "77",
	}}, w.key.PublicKey(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	ns, wl := w.nodeState(t, 1, true, true)
	ns.System.Caddy.Image = w.image
	ns.Ingress = &state.IngressSpec{BotCheck: &sealedKey}
	w.spec.Store(ns.Ingress)
	up := []state.RouteUpstream{{Workload: wl, Port: 8080}}
	ns.Routes[0].BotCheck = &state.RouteBotCheck{Mode: state.BotCheckOn, Except: []state.RoutePathPrefix{"/webhooks"}}
	ns.Routes[0].RateLimit = &state.RouteRateLimit{Mode: state.RateLimitLog, Rules: []state.RateLimitRule{{Requests: 1000, WindowSeconds: 60}}}
	ns.Routes = append(ns.Routes, state.RouteSpec{ID: "rt_01J9Z8X7W6V5T4S3R2Q1P0N9B2", Hosts: []state.Hostname{bcLogHost}, TLS: state.TLSInternal, Upstreams: up,
		BotCheck: &state.RouteBotCheck{Mode: state.BotCheckLog}})
	if err := ns.Validate(); err != nil {
		t.Fatal(err)
	}
	w.col.SetRoutes(ns.Routes)
	w.access.SetRoutes(ns.Routes)
	converge(t, w.env, ns, func() bool {
		_, _, ing := w.rec.Snapshot()
		return status(w.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	if !slices.Contains(w.ingress.Features(), state.FeatureBotCheck) {
		t.Fatalf("features = %v, want botCheck", w.ingress.Features())
	}
	cf := clientVia("127.0.0.1")
	w.waitServing(t, edgeClient(false), testHost, bcLogHost)

	visit := func(target string, hdr map[string]string) (int, http.Header, string) {
		t.Helper()
		code, h, body, err := do(t, cf, http.MethodGet, target, "", hdr)
		if err != nil {
			t.Fatalf("GET %s: %v", target, err)
		}
		return code, h, body
	}
	browser := func(ip string) map[string]string {
		return map[string]string{caddy.CloudflareClientIPHeader: ip, "User-Agent": bcBrowser, "Accept": bcHTML}
	}
	isApp := func(body string) bool { return strings.Contains(body, "Hostname:") }

	// A browser that hasn't passed gets the challenge page from the edge.
	code, hdr, body := visit("https://"+testHost+"/products?page=2", browser(bcVisitor))
	if code != 200 || isApp(body) || !strings.Contains(body, "Checking your browser") || hdr.Get("Cache-Control") != "no-store" || !strings.Contains(hdr.Get("X-Robots-Tag"), "noindex") {
		t.Fatalf("challenge: %d %v\n%s", code, hdr, body)
	}
	// Solving it (as the page's worker does) sets the pass and goes back.
	m := bcChallenge.FindStringSubmatch(body)
	if m == nil {
		t.Fatalf("no challenge on the page:\n%s", body)
	}
	challenge, back := m[1], html.UnescapeString(m[3])
	diff, _ := strconv.Atoi(m[2])
	counter := solvePoW(challenge, diff)
	solve := "https://" + testHost + caddy.BotCheckSolvePath + "?c=" + url.QueryEscape(challenge) + "&n=" + counter + "&r=" + url.QueryEscape(back)
	code, hdr, _ = visit(solve, browser(bcVisitor))
	if code != http.StatusSeeOther || hdr.Get("Location") != "/products?page=2" {
		t.Fatalf("solve: %d %v", code, hdr)
	}
	var pass string
	for _, c := range (&http.Response{Header: hdr}).Cookies() {
		if c.Name == "__Host-lr_pass" && c.Secure && c.HttpOnly {
			pass = c.Value
		}
	}
	if pass == "" {
		t.Fatalf("no pass cookie: %v", hdr)
	}
	withPass := browser(bcVisitor)
	withPass["Cookie"] = "__Host-lr_pass=" + pass
	if code, _, body := visit("https://"+testHost+"/products?page=2", withPass); code != 200 || !isApp(body) {
		t.Fatalf("with the pass: %d\n%s", code, body)
	}
	// A wrong answer is refused.
	if code, _, _ := visit(strings.Replace(solve, "&n="+counter, "&n="+counter+"9", 1), browser(bcVisitor)); code != http.StatusForbidden {
		t.Fatalf("wrong answer: %d", code)
	}
	// The pass is the visitor's network's: from elsewhere it's challenged.
	other := withPass
	other[caddy.CloudflareClientIPHeader] = "203.0.113.50"
	if code, _, body := visit("https://"+testHost+"/", other); isApp(body) {
		t.Fatalf("pass from another network: %d", code)
	}

	// curl, API calls, robots.txt, sitemaps and excluded paths go through.
	for name, c := range map[string]struct {
		path string
		hdr  map[string]string
	}{
		"curl":       {"/", map[string]string{caddy.CloudflareClientIPHeader: bcVisitor, "User-Agent": "curl/8.11.1", "Accept": "*/*"}},
		"API":        {"/v1/orders", map[string]string{caddy.CloudflareClientIPHeader: bcVisitor, "User-Agent": bcBrowser, "Accept": "application/json"}},
		"robots.txt": {"/robots.txt", browser(bcVisitor)},
		"sitemap":    {"/sitemap.xml", browser(bcVisitor)},
		"excluded":   {"/webhooks/stripe", browser(bcVisitor)},
	} {
		if code, _, body := visit("https://"+testHost+c.path, c.hdr); code != 200 || !isApp(body) {
			t.Errorf("%s: %d, want the app", name, code)
		}
	}
	// A verified search engine passes; the same user agent from elsewhere is challenged.
	google := map[string]string{caddy.CloudflareClientIPHeader: bcGoogleIP, "User-Agent": bcGooglebot, "Accept": bcHTML}
	if code, _, body := visit("https://"+testHost+"/", google); code != 200 || !isApp(body) {
		t.Fatalf("verified Googlebot: %d", code)
	}
	google[caddy.CloudflareClientIPHeader] = "198.51.100.9"
	if _, _, body := visit("https://"+testHost+"/", google); isApp(body) || !strings.Contains(body, "Checking your browser") {
		t.Fatal("a forged Googlebot reached the app")
	}
	// Log only never blocks.
	for i := range 3 {
		if code, _, body := visit("https://"+bcLogHost+"/", browser(bcVisitor)); code != 200 || !isApp(body) {
			t.Fatalf("log only %d: %d", i+1, code)
		}
	}

	// Request metrics count every outcome per route.
	var challenged, passed, failed, crawler, detected int64
	for deadline := time.Now().Add(20 * time.Second); (challenged < 3 || passed < 1 || failed < 1 || crawler < 1 || detected < 3) && time.Now().Before(deadline); {
		time.Sleep(500 * time.Millisecond)
		w.offset.Add(int64(time.Minute))
		w.access.Roll()
		pending := w.access.Pending()
		for _, r := range pending {
			challenged += r.BotChallenged
			passed += r.BotPassed
			failed += r.BotFailed
			crawler += r.BotCrawler
			if r.Route == ns.Routes[1].ID {
				detected += r.BotDetected
			}
		}
		w.access.Ack(pending)
	}
	if challenged != 3 || passed != 1 || failed != 1 || crawler != 1 || detected != 3 {
		t.Errorf("request metrics: %d challenged, %d passed, %d failed, %d crawler, %d detected; want 3, 1, 1, 1, 3", challenged, passed, failed, crawler, detected)
	}
}

// solvePoW finds the counter whose SHA-256("<challenge>.<counter>") starts
// with diff zero bits, like the challenge page's worker.
func solvePoW(challenge string, diff int) string {
	for n := 0; ; n++ {
		s := strconv.Itoa(n)
		sum := sha256.Sum256([]byte(challenge + "." + s))
		z := 0
		for _, b := range sum {
			if b != 0 {
				z += bits.LeadingZeros8(b)
				break
			}
			z += 8
		}
		if z >= diff {
			return s
		}
	}
}
