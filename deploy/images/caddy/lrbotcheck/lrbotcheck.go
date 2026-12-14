// Package lrbotcheck is launchroom's bot protection module for the edge
// Caddy (D158, docs/22 §6.9): the handler http.handlers.lr_bot_check shows
// browser-looking visitors that haven't passed yet a small proof-of-work
// page before a route serves them, the way Anubis does, without a separate
// service.
//
// Who is checked: a GET request that accepts text/html, carries a browser
// user agent ("Mozilla/" or "Opera/") or claims to be a search engine, has
// no Authorization or Upgrade header and no valid pass cookie. Everything
// else goes on to the next handler (rate limits ran before, the web
// firewall runs after): API clients, webhooks, POSTs, fetch calls,
// WebSockets, HEAD, robots.txt, sitemaps, /.well-known, /favicon.ico and
// /api. Search engines pass when their user agent and their published
// address ranges both match (crawlers.go); a user agent alone is never
// trusted.
//
// Stateless: the challenge and the pass cookie are HMACs with the team's
// key (IngressSpec.botCheck, sealed to every edge of the team), so a
// visitor who passed on one edge passes on every other, and nothing is
// stored. The handler marks what it did in the Caddy var lr_bot_check
// (Values below); the access log carries it so launchroomd counts it, and
// the request trace writes it into the ray.
package lrbotcheck

import (
	"crypto/rand"
	"encoding/base64"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

func init() {
	caddy.RegisterModule(new(Handler))
}

// Var is the Caddy var the handler sets.
const Var = "lr_bot_check"

// Values of Var.
const (
	// Challenged: the challenge page was served (mode on).
	Challenged = "challenged"
	// Passed: a correct solution; the pass cookie was set.
	Passed = "passed"
	// Failed: a wrong, expired or foreign solution.
	Failed = "failed"
	// Crawler: a search engine verified by user agent and address.
	Crawler = "crawler"
	// Detected: would have been challenged (log only).
	Detected = "detected"
	// Pass: carried a valid pass cookie.
	Pass = "pass"
)

// Modes.
const (
	ModeOn  = "on"
	ModeLog = "log"
)

// SolvePath is where the challenge page sends its solution.
const SolvePath = "/.well-known/launchroom/bot-check"

// originVar is the request trace's origin var (lrtrace): the challenge
// and solve answers are the edge's own.
const originVar = "lr_origin"

// Difficulty bounds (leading zero bits of the SHA-256 proof of work).
const (
	DefaultDifficulty = 16
	MinDifficulty     = 8
	MaxDifficulty     = 24
)

// Lifetimes.
const (
	ChallengeTTL = 10 * time.Minute
	PassTTL      = 7 * 24 * time.Hour
	clockSkew    = time.Minute
)

// secretsDir is launchroomd's secrets directory in the Caddy container; a
// variable for the tests.
var secretsDir = "/data/launchroom/secrets"

// now is the clock; a variable for the tests.
var now = time.Now

// Handler is the bot check of one route.
type Handler struct {
	// Mode is "on" (serve the challenge) or "log" (only mark Detected).
	Mode string `json:"mode"`
	// Keys are the team's keys: the first signs, every one verifies
	// (the previous key for a while after a rotation). 1 or 2.
	Keys []KeyFile `json:"keys"`
	// Difficulty is the proof of work in leading zero bits; 0 = DefaultDifficulty.
	Difficulty int `json:"difficulty,omitempty"`

	keys []key
}

// KeyFile names one key: its id (in every token it signs) and the file in
// the secrets directory holding 32 bytes in standard base64.
type KeyFile struct {
	ID   uint32 `json:"id"`
	File string `json:"file"`
}

type key struct {
	id  uint32
	raw []byte
}

// CaddyModule implements caddy.Module.
func (*Handler) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "http.handlers.lr_bot_check", New: func() caddy.Module { return new(Handler) }}
}

// Provision implements caddy.Provisioner.
func (h *Handler) Provision(_ caddy.Context) error {
	switch h.Mode {
	case ModeOn, ModeLog:
	default:
		return fmt.Errorf("lr_bot_check: mode must be %q or %q", ModeOn, ModeLog)
	}
	if h.Difficulty == 0 {
		h.Difficulty = DefaultDifficulty
	}
	if h.Difficulty < MinDifficulty || h.Difficulty > MaxDifficulty {
		return fmt.Errorf("lr_bot_check: difficulty must be between %d and %d", MinDifficulty, MaxDifficulty)
	}
	if len(h.Keys) < 1 || len(h.Keys) > 2 {
		return errors.New("lr_bot_check: one or two keys are required")
	}
	h.keys = h.keys[:0]
	for _, k := range h.Keys {
		if k.ID == 0 {
			return errors.New("lr_bot_check: key ids start at 1")
		}
		for _, seen := range h.keys {
			if seen.id == k.ID {
				return errors.New("lr_bot_check: key ids must differ")
			}
		}
		raw, err := loadKey(k.File)
		if err != nil {
			return err
		}
		h.keys = append(h.keys, key{id: k.ID, raw: raw})
	}
	return nil
}

// loadKey reads a key file, which must be directly in secretsDir. Errors
// never contain the key.
func loadKey(path string) ([]byte, error) {
	if path == "" || !filepath.IsAbs(path) || filepath.Clean(path) != path || filepath.Dir(path) != secretsDir {
		return nil, errors.New("lr_bot_check: key files must be files in " + secretsDir)
	}
	data, err := os.ReadFile(path) //nolint:gosec // checked to be in the secrets directory
	if err != nil {
		return nil, errors.New("lr_bot_check: can't read a key file")
	}
	raw, err := base64.StdEncoding.Strict().DecodeString(strings.TrimSpace(string(data)))
	if err != nil || len(raw) != 32 {
		return nil, errors.New("lr_bot_check: a key file must hold 32 bytes in standard base64")
	}
	return raw, nil
}

// ServeHTTP implements caddyhttp.MiddlewareHandler.
func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request, next caddyhttp.Handler) error {
	if h.Mode == ModeOn && r.URL.Path == SolvePath && r.Method == http.MethodGet {
		return h.solve(w, r)
	}
	v := Visitor(r)
	switch decision := h.decide(r, v); decision {
	case "":
	case Challenged:
		if h.Mode == ModeLog {
			caddyhttp.SetVar(r.Context(), Var, Detected)
			break
		}
		caddyhttp.SetVar(r.Context(), Var, Challenged)
		caddyhttp.SetVar(r.Context(), originVar, "edge")
		return h.challenge(w, r, v)
	default:
		caddyhttp.SetVar(r.Context(), Var, decision)
	}
	return next.ServeHTTP(w, r)
}

// decide is what to do with a request: "" (not checked), Crawler, Pass
// or Challenged.
func (h *Handler) decide(r *http.Request, v visitor) string {
	if !checked(r) {
		return ""
	}
	ua := r.UserAgent()
	if c := ClaimedCrawler(ua); c != nil {
		if v.ok && c.Has(v.addr) {
			return Crawler
		}
		// A forged search engine: checked like a browser.
	} else if !browserLike(ua) {
		return ""
	}
	if h.validPass(r, v) {
		return Pass
	}
	return Challenged
}

// checked reports whether a request is one the bot check looks at: a GET
// for an HTML page, not an API call, not one of the paths that keep the
// web working.
func checked(r *http.Request) bool {
	if r.Method != http.MethodGet || r.Header.Get("Authorization") != "" || r.Header.Get("Upgrade") != "" {
		return false
	}
	if !strings.Contains(strings.ToLower(r.Header.Get("Accept")), "text/html") {
		return false
	}
	return !AlwaysAllowed(r.URL)
}

func browserLike(ua string) bool {
	return strings.Contains(ua, "Mozilla/") || strings.Contains(ua, "Opera/")
}

// AlwaysAllowed reports the paths every client may fetch: robots.txt,
// sitemaps, /.well-known (ACME, launchroom's checks, security.txt),
// /favicon.ico and /api. Only a canonical path counts (no escapes, no dot
// or empty segments), so "/api/../page" is checked like any page.
func AlwaysAllowed(u interface{ EscapedPath() string }) bool {
	p := u.EscapedPath()
	if !canonical(p) {
		return false
	}
	switch {
	case p == "/robots.txt", p == "/favicon.ico", p == "/api", strings.HasPrefix(p, "/api/"), strings.HasPrefix(p, "/.well-known/"):
		return true
	case strings.HasPrefix(p, "/sitemap") && (strings.HasSuffix(p, ".xml") || strings.HasSuffix(p, ".xml.gz")) && !strings.Contains(p[1:], "/"):
		return true
	}
	return false
}

func canonical(p string) bool {
	if p == "" || p[0] != '/' || strings.ContainsAny(p, "%\\") {
		return false
	}
	for _, seg := range strings.Split(p[1:], "/") {
		if seg == "." || seg == ".." {
			return false
		}
	}
	return !strings.Contains(p, "//")
}

// visitor is the client's address and the network a token is bound to.
type visitor struct {
	addr netip.Addr
	// network is the IPv4 /24 or IPv6 /64: a pass works for the visitor's
	// network, so a solved challenge can't be shared across a botnet,
	// while a home or office network shares one pass.
	network string
	ok      bool
}

// Visitor is Caddy's client_ip (the connection's address when unset).
func Visitor(r *http.Request) visitor {
	ip, _ := caddyhttp.GetVar(r.Context(), caddyhttp.ClientIPVarKey).(string)
	if ip == "" {
		host, _, err := net.SplitHostPort(r.RemoteAddr)
		if err != nil {
			return visitor{}
		}
		ip = host
	}
	a, err := netip.ParseAddr(ip)
	if err != nil {
		return visitor{}
	}
	a = a.Unmap().WithZone("")
	bits := 64
	if a.Is4() {
		bits = 24
	}
	p, err := a.Prefix(bits)
	if err != nil {
		return visitor{}
	}
	return visitor{addr: a, network: p.String(), ok: true}
}

// host is the request's host without port, lowercase.
func host(r *http.Request) string {
	h := r.Host
	if hh, _, err := net.SplitHostPort(h); err == nil {
		h = hh
	}
	return strings.ToLower(h)
}

func randomBytes(n int) []byte {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return b
}

// Interface guards.
var (
	_ caddy.Provisioner           = (*Handler)(nil)
	_ caddyhttp.MiddlewareHandler = (*Handler)(nil)
)
