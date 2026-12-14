package lrbotcheck

import (
	"context"
	"encoding/base64"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

const (
	browserUA   = "Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0"
	googlebotUA = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
	htmlAccept  = "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"
	visitorIP   = "203.0.113.7"
	googleIP    = "66.249.66.1" // in googlebot.json's 66.249.66.0/27
)

var t0 = time.Date(2026, 12, 13, 10, 0, 0, 0, time.UTC)

func at(t *testing.T, d time.Duration) {
	t.Helper()
	prev := now
	now = func() time.Time { return t0.Add(d) }
	t.Cleanup(func() { now = prev })
}

// keys writes key files into a temporary secrets directory.
func keys(t *testing.T, ids ...uint32) []KeyFile {
	t.Helper()
	dir := t.TempDir()
	prev := secretsDir
	secretsDir = dir
	t.Cleanup(func() { secretsDir = prev })
	var out []KeyFile
	for _, id := range ids {
		f := filepath.Join(dir, "key-"+strconv.Itoa(int(id)))
		raw := []byte(strings.Repeat(string(rune('a'+id%26)), 32))
		if err := os.WriteFile(f, []byte(base64.StdEncoding.EncodeToString(raw)+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		out = append(out, KeyFile{ID: id, File: f})
	}
	return out
}

func handler(t *testing.T, mode string, k []KeyFile) *Handler {
	t.Helper()
	h := &Handler{Mode: mode, Keys: k}
	if err := h.Provision(caddy.Context{}); err != nil {
		t.Fatalf("provision: %v", err)
	}
	return h
}

type req struct {
	method, target, ua, accept, ip string
	header                         map[string]string
	cookie                         string
}

func (q req) build() (*http.Request, map[string]any) {
	if q.method == "" {
		q.method = http.MethodGet
	}
	if q.target == "" {
		q.target = "/products?page=2"
	}
	if q.ip == "" {
		q.ip = visitorIP
	}
	r := httptest.NewRequestWithContext(context.Background(), q.method, "https://shop.example.com"+q.target, nil)
	r.Header.Set("User-Agent", q.ua)
	if q.accept != "" {
		r.Header.Set("Accept", q.accept)
	}
	for k, v := range q.header {
		r.Header.Set(k, v)
	}
	if q.cookie != "" {
		r.AddCookie(&http.Cookie{Name: CookieName, Value: q.cookie, Secure: true, HttpOnly: true, SameSite: http.SameSiteLaxMode})
	}
	r.RemoteAddr = "192.0.2.1:4000"
	vars := map[string]any{caddyhttp.ClientIPVarKey: q.ip}
	return r.WithContext(context.WithValue(r.Context(), caddyhttp.VarsCtxKey, vars)), vars
}

type result struct {
	code   int
	body   string
	header http.Header
	mark   any
	origin any
	next   bool
}

func serve(t *testing.T, h *Handler, q req) result {
	t.Helper()
	r, vars := q.build()
	w := httptest.NewRecorder()
	var reached bool
	err := h.ServeHTTP(w, r, caddyhttp.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) error {
		reached = true
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("app"))
		return nil
	}))
	if err != nil {
		t.Fatalf("serve: %v", err)
	}
	return result{code: w.Code, body: w.Body.String(), header: w.Header(), mark: vars[Var], origin: vars[originVar], next: reached}
}

var reChallenge = regexp.MustCompile(`data-c="([^"]+)" data-d="(\d+)" data-r="([^"]*)"`)

// solveChallenge finds the counter like the page's worker does.
func solveChallenge(t *testing.T, body string) (challenge, counter, back string) {
	t.Helper()
	m := reChallenge.FindStringSubmatch(body)
	if m == nil {
		t.Fatalf("no challenge in the page")
	}
	d, _ := strconv.Atoi(m[2])
	for n := 0; ; n++ {
		if LeadingZeroBits(m[1], strconv.Itoa(n)) >= d {
			return m[1], strconv.Itoa(n), strings.ReplaceAll(m[3], "&amp;", "&")
		}
	}
}

func solveTarget(c, n, back string) string {
	return SolvePath + "?c=" + url.QueryEscape(c) + "&n=" + n + "&r=" + url.QueryEscape(back)
}

func passCookie(t *testing.T, res result) string {
	t.Helper()
	for _, c := range (&http.Response{Header: res.header}).Cookies() {
		if c.Name == CookieName {
			if !c.Secure || !c.HttpOnly || c.SameSite != http.SameSiteLaxMode || c.Path != "/" || c.MaxAge != int(PassTTL.Seconds()) {
				t.Fatalf("cookie attributes: %+v", c)
			}
			return c.Value
		}
	}
	t.Fatalf("no pass cookie in %v", res.header)
	return ""
}

func TestBrowserIsChallengedThenPasses(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	res := serve(t, h, req{ua: browserUA, accept: htmlAccept})
	if res.code != 200 || res.next || res.mark != Challenged || res.origin != "edge" {
		t.Fatalf("challenge: %+v", res)
	}
	for k, want := range map[string]string{"Cache-Control": "no-store", "X-Robots-Tag": "noindex, nofollow"} {
		if got := res.header.Get(k); got != want {
			t.Fatalf("%s = %q", k, got)
		}
	}
	csp := res.header.Get("Content-Security-Policy")
	if !strings.Contains(csp, "default-src 'none'") || strings.Contains(csp, "unsafe-eval") || strings.Contains(res.body, "http://") || strings.Contains(res.body, "https://") {
		t.Fatalf("the page loads nothing from elsewhere: csp %q", csp)
	}
	for _, want := range []string{`role="status"`, `aria-live="polite"`, "<noscript>", "prefers-reduced-motion", "shop.example.com", "about a second"} {
		if !strings.Contains(res.body, want) {
			t.Fatalf("page lacks %q", want)
		}
	}
	nonce := regexp.MustCompile(`'nonce-([^']+)'`).FindStringSubmatch(csp)
	if nonce == nil || !strings.Contains(res.body, `<script nonce="`+nonce[1]+`">`) {
		t.Fatal("the script must carry the CSP nonce")
	}

	c, n, back := solveChallenge(t, res.body)
	if back != "/products?page=2" {
		t.Fatalf("return path %q", back)
	}
	at(t, 2*time.Second)
	solved := serve(t, h, req{target: solveTarget(c, n, back), ua: browserUA, accept: htmlAccept})
	if solved.code != http.StatusSeeOther || solved.header.Get("Location") != "/products?page=2" || solved.mark != Passed || solved.next {
		t.Fatalf("solve: %+v", solved)
	}
	cookie := passCookie(t, solved)

	at(t, PassTTL-time.Minute)
	ok := serve(t, h, req{ua: browserUA, accept: htmlAccept, cookie: cookie})
	if !ok.next || ok.mark != Pass {
		t.Fatalf("with the pass: %+v", ok)
	}
	// Same network (/24), same browser: one pass.
	if r := serve(t, h, req{ua: browserUA, accept: htmlAccept, cookie: cookie, ip: "203.0.113.200"}); !r.next {
		t.Fatalf("same network: %+v", r)
	}
	// Expired, another network, another browser, another host: challenged.
	at(t, PassTTL+time.Minute)
	if r := serve(t, h, req{ua: browserUA, accept: htmlAccept, cookie: cookie}); r.next || r.mark != Challenged {
		t.Fatalf("expired pass: %+v", r)
	}
	at(t, time.Hour)
	if r := serve(t, h, req{ua: browserUA, accept: htmlAccept, cookie: cookie, ip: "198.51.100.7"}); r.next {
		t.Fatalf("pass from another network: %+v", r)
	}
	if r := serve(t, h, req{ua: browserUA + " Edg/140", accept: htmlAccept, cookie: cookie}); r.next {
		t.Fatalf("pass with another user agent: %+v", r)
	}
	r, _ := req{ua: browserUA, accept: htmlAccept, cookie: cookie}.build()
	r.Host = "other.example.com"
	if h.validPass(r, Visitor(r)) {
		t.Fatal("pass for another host")
	}
}

func TestWrongSolutionsFail(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	res := serve(t, h, req{ua: browserUA, accept: htmlAccept})
	c, n, back := solveChallenge(t, res.body)
	wrong := "1"
	for LeadingZeroBits(c, wrong) >= DefaultDifficulty {
		wrong += "1"
	}
	bad := map[string]req{
		"wrong counter":    {target: solveTarget(c, wrong, back), ua: browserUA},
		"tampered":         {target: solveTarget(strings.Replace(c, ".16.", ".8.", 1), n, back), ua: browserUA},
		"other network":    {target: solveTarget(c, n, back), ua: browserUA, ip: "198.51.100.7"},
		"other user agent": {target: solveTarget(c, n, back), ua: browserUA + " x"},
		"leading zero":     {target: solveTarget(c, "0"+n, back), ua: browserUA},
		"empty":            {target: SolvePath, ua: browserUA},
	}
	for name, q := range bad {
		t.Run(name, func(t *testing.T) {
			r := serve(t, h, q)
			if r.code != http.StatusForbidden || r.mark != Failed || r.next || r.header.Get("Set-Cookie") != "" {
				t.Fatalf("got %+v", r)
			}
		})
	}
	at(t, ChallengeTTL+time.Second)
	if r := serve(t, h, req{target: solveTarget(c, n, back), ua: browserUA}); r.code != http.StatusForbidden {
		t.Fatalf("expired challenge: %+v", r)
	}
}

func TestReturnPathStaysOnSite(t *testing.T) {
	for in, want := range map[string]string{
		"/a?b=c":               "/a?b=c",
		"//evil.example":       "/",
		"/\\evil.example":      "/",
		"https://evil.example": "/",
		"":                     "/",
		"/x\r\nSet-Cookie: a":  "/",
		SolvePath + "?c=1":     "/",
	} {
		if got := returnTo(in); got != want {
			t.Errorf("returnTo(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestExemptRequestsGoThrough(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	cases := map[string]req{
		"curl":             {ua: "curl/8.11.1", accept: "*/*"},
		"API client":       {ua: browserUA, accept: "application/json"},
		"no accept":        {ua: browserUA},
		"POST":             {method: http.MethodPost, ua: browserUA, accept: htmlAccept},
		"HEAD":             {method: http.MethodHead, ua: browserUA, accept: htmlAccept},
		"authorization":    {ua: browserUA, accept: htmlAccept, header: map[string]string{"Authorization": "Bearer x"}},
		"websocket":        {ua: browserUA, accept: htmlAccept, header: map[string]string{"Upgrade": "websocket"}},
		"robots.txt":       {target: "/robots.txt", ua: browserUA, accept: htmlAccept},
		"sitemap":          {target: "/sitemap.xml", ua: browserUA, accept: htmlAccept},
		"sitemap index":    {target: "/sitemap-index.xml", ua: browserUA, accept: htmlAccept},
		"well-known":       {target: "/.well-known/security.txt", ua: browserUA, accept: htmlAccept},
		"acme":             {target: "/.well-known/acme-challenge/abc", ua: browserUA, accept: htmlAccept},
		"favicon":          {target: "/favicon.ico", ua: browserUA, accept: htmlAccept},
		"api":              {target: "/api/orders", ua: browserUA, accept: htmlAccept},
		"empty user agent": {ua: "", accept: htmlAccept},
	}
	for name, q := range cases {
		t.Run(name, func(t *testing.T) {
			if r := serve(t, h, q); !r.next || r.mark != nil {
				t.Fatalf("got %+v", r)
			}
		})
	}
	checked := map[string]string{
		"dot segments":      "/api/../admin",
		"escaped":           "/.well-known%2f..%2fadmin",
		"nested sitemap":    "/blog/sitemap.xml",
		"api lookalike":     "/apidocs",
		"robots lookalike":  "/robots.txt.html",
		"double slash":      "//api/x",
		"well-known itself": "/.well-known",
	}
	for name, target := range checked {
		t.Run(name, func(t *testing.T) {
			if r := serve(t, h, req{target: target, ua: browserUA, accept: htmlAccept}); r.next || r.mark != Challenged {
				t.Fatalf("got %+v", r)
			}
		})
	}
}

func TestCrawlers(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	if r := serve(t, h, req{ua: googlebotUA, accept: htmlAccept, ip: googleIP}); !r.next || r.mark != Crawler {
		t.Fatalf("verified Googlebot: %+v", r)
	}
	// The same user agent from anywhere else is checked like a browser.
	if r := serve(t, h, req{ua: googlebotUA, accept: htmlAccept}); r.next || r.mark != Challenged {
		t.Fatalf("forged Googlebot: %+v", r)
	}
	// Even without "Mozilla".
	if r := serve(t, h, req{ua: "Googlebot/2.1 (+http://www.google.com/bot.html)", accept: htmlAccept}); r.next {
		t.Fatalf("forged bare Googlebot: %+v", r)
	}
	// A real engine from another engine's range is not that engine.
	bing := ClaimedCrawler("Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)")
	if bing == nil || bing.Name != "Bing" || bing.Has(netip.MustParseAddr(googleIP)) {
		t.Fatal("bingbot lookup")
	}
	for _, c := range Crawlers {
		if len(c.Ranges()) == 0 {
			t.Fatalf("%s has no ranges", c.Name)
		}
		if !c.Has(c.Ranges()[0].Addr()) {
			t.Fatalf("%s: first range doesn't contain its own address", c.Name)
		}
	}
	if ClaimedCrawler(browserUA) != nil || ClaimedCrawler("") != nil {
		t.Fatal("a browser isn't a crawler")
	}
}

func TestLogOnlyNeverBlocks(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeLog, keys(t, 7))
	if r := serve(t, h, req{ua: browserUA, accept: htmlAccept}); !r.next || r.mark != Detected || r.body != "app" {
		t.Fatalf("log only: %+v", r)
	}
	if r := serve(t, h, req{ua: googlebotUA, accept: htmlAccept}); !r.next || r.mark != Detected {
		t.Fatalf("forged crawler, log only: %+v", r)
	}
	// The solve path isn't the module's in log only: the app answers it.
	if r := serve(t, h, req{target: SolvePath + "?c=x&n=1", ua: browserUA, accept: htmlAccept}); !r.next {
		t.Fatalf("solve path, log only: %+v", r)
	}
}

func TestKeyRotation(t *testing.T) {
	at(t, 0)
	k := keys(t, 7, 6)
	old := handler(t, ModeOn, k[1:]) // before the rotation: key 6 signs
	res := serve(t, old, req{ua: browserUA, accept: htmlAccept})
	c, n, back := solveChallenge(t, res.body)
	cookie := passCookie(t, serve(t, old, req{target: solveTarget(c, n, back), ua: browserUA}))

	rotated := handler(t, ModeOn, k) // key 7 signs, 6 still verifies
	if r := serve(t, rotated, req{ua: browserUA, accept: htmlAccept, cookie: cookie}); !r.next {
		t.Fatalf("pass signed with the previous key: %+v", r)
	}
	if r := serve(t, rotated, req{target: solveTarget(c, n, back), ua: browserUA}); r.code != http.StatusSeeOther {
		t.Fatalf("challenge signed with the previous key: %+v", r)
	}
	if !strings.HasPrefix(passCookie(t, serve(t, rotated, req{target: solveTarget(c, n, back), ua: browserUA})), "1.7.") {
		t.Fatal("new passes are signed with the current key")
	}
	dropped := handler(t, ModeOn, k[:1])
	if r := serve(t, dropped, req{ua: browserUA, accept: htmlAccept, cookie: cookie}); r.next {
		t.Fatalf("pass signed with a dropped key: %+v", r)
	}
}

func TestForgedPasses(t *testing.T) {
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	r, _ := req{ua: browserUA, accept: htmlAccept}.build()
	good := h.newPass(r, Visitor(r))
	parts := strings.Split(good, ".")
	for name, v := range map[string]string{
		"bad mac":     strings.Join([]string{parts[0], parts[1], parts[2], b64.EncodeToString(make([]byte, macBytes))}, "."),
		"later issue": strings.Join([]string{parts[0], parts[1], strconv.FormatInt(t0.Add(time.Hour).Unix(), 10), parts[3]}, "."),
		"unknown key": strings.Join([]string{parts[0], "8", parts[2], parts[3]}, "."),
		"version":     strings.Join([]string{"2", parts[1], parts[2], parts[3]}, "."),
		"short":       "1.7",
		"garbage":     "%%%",
	} {
		if res := serve(t, h, req{ua: browserUA, accept: htmlAccept, cookie: v}); res.next {
			t.Errorf("%s accepted", name)
		}
	}
}

func TestProvisionRefusesBadConfig(t *testing.T) {
	k := keys(t, 7, 6)
	for name, h := range map[string]*Handler{
		"mode":           {Mode: "block", Keys: k[:1]},
		"no key":         {Mode: ModeOn},
		"three keys":     {Mode: ModeOn, Keys: append(k, KeyFile{ID: 9, File: k[0].File})},
		"zero id":        {Mode: ModeOn, Keys: []KeyFile{{ID: 0, File: k[0].File}}},
		"same id":        {Mode: ModeOn, Keys: []KeyFile{k[0], {ID: 7, File: k[1].File}}},
		"outside":        {Mode: ModeOn, Keys: []KeyFile{{ID: 1, File: "/etc/passwd"}}},
		"relative":       {Mode: ModeOn, Keys: []KeyFile{{ID: 1, File: "key-7"}}},
		"missing":        {Mode: ModeOn, Keys: []KeyFile{{ID: 1, File: filepath.Join(secretsDir, "nope")}}},
		"low difficulty": {Mode: ModeOn, Keys: k[:1], Difficulty: 4},
	} {
		if err := h.Provision(caddy.Context{}); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	short := filepath.Join(secretsDir, "short")
	if err := os.WriteFile(short, []byte(base64.StdEncoding.EncodeToString([]byte("short"))), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := (&Handler{Mode: ModeOn, Keys: []KeyFile{{ID: 1, File: short}}}).Provision(caddy.Context{}); err == nil || strings.Contains(err.Error(), "c2hvcnQ") {
		t.Errorf("short key: %v", err)
	}
}

func TestVisitorBehindCloudflare(t *testing.T) {
	r, _ := req{ip: "2001:db8:1:2:3:4:5:6"}.build()
	if v := Visitor(r); !v.ok || v.network != "2001:db8:1:2::/64" {
		t.Fatalf("IPv6 visitor %+v", v)
	}
	r, vars := req{}.build()
	delete(vars, caddyhttp.ClientIPVarKey)
	if v := Visitor(r); v.network != "192.0.2.0/24" {
		t.Fatalf("without client_ip: %+v", v)
	}
}

// TestBotCheckPerformance bounds the cost a passed visitor pays per request
// (one cookie HMAC) and a challenge costs the edge.
func TestBotCheckPerformance(t *testing.T) {
	if testing.Short() {
		t.Skip("timing")
	}
	at(t, 0)
	h := handler(t, ModeOn, keys(t, 7))
	r, _ := req{ua: browserUA, accept: htmlAccept}.build()
	cookie := h.newPass(r, Visitor(r))
	r, _ = req{ua: browserUA, accept: htmlAccept, cookie: cookie}.build()
	pass := testing.Benchmark(func(b *testing.B) {
		for b.Loop() {
			if h.decide(r, Visitor(r)) != Pass {
				b.Fatal("not passed")
			}
		}
	})
	if per := time.Duration(pass.NsPerOp()); per > 200*time.Microsecond {
		t.Fatalf("a passed request costs %v", per)
	}
	page := testing.Benchmark(func(b *testing.B) {
		for b.Loop() {
			w := httptest.NewRecorder()
			_ = h.challenge(w, r, Visitor(r))
		}
	})
	if per := time.Duration(page.NsPerOp()); per > time.Millisecond {
		t.Fatalf("a challenge page costs %v", per)
	}
}
