// Package lrratelimit is launchroom's rate limit module for the edge Caddy
// (D147, docs/22 §6.8): the handler http.handlers.lr_rate_limit counts a
// visitor's requests in a zone (one rule of one route) and marks a request
// over the limit in the Caddy var lr_rate_limit ("limited", or "detected" in
// log only mode). It never answers itself: launchroomd renders the 429 page
// right after the rule handlers, matched on the var, and the access log
// carries the var so launchroomd can count limited requests.
//
// The visitor is Caddy's resolved client address (client_ip: the
// connection's address, or CF-Connecting-IP on a connection from
// Cloudflare's ranges): an IPv4 address, or the /64 of an IPv6 address
// (one host or home network usually has a whole /64). Counting is GCRA
// (one timestamp per visitor and zone): a burst of up to Requests at once,
// then one request every Window/Requests. A request that is limited doesn't
// count in its zone, so a visitor who keeps sending is let in again at
// that rate. Memory is bounded: a visitor whose timestamp is in the past is
// the same as an unknown one and is swept, and past MaxKeys tracked
// visitors (all zones) new visitors aren't limited (fail open: a flood from
// that many addresses is no longer a per-visitor problem).
package lrratelimit

import (
	"errors"
	"fmt"
	"hash/maphash"
	"math"
	"net"
	"net/http"
	"net/netip"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
)

func init() {
	caddy.RegisterModule(new(Handler))
}

// Var is the Caddy var the handler sets on a request over a limit.
const Var = "lr_rate_limit"

// Values of Var.
const (
	Limited  = "limited"
	Detected = "detected"
)

// Bounds of the handler config (the protocol's, state.RouteRateLimit).
const (
	MaxRequests      = 100000
	MaxWindowSeconds = 3600
	maxZoneName      = 200
)

// MaxKeys bounds the visitors tracked across all zones; a variable for the tests.
var MaxKeys int64 = 1 << 20

// now is the clock; a variable for the tests.
var now = time.Now

// Handler is one rate limit rule of one route.
type Handler struct {
	// Zone names the counters: launchroomd uses the route id, the rule's
	// index, requests and window, so a changed rule starts afresh and an
	// unchanged one keeps its counters across config reloads.
	Zone string `json:"zone"`
	// Requests per WindowSeconds.
	Requests      int `json:"requests"`
	WindowSeconds int `json:"window_seconds"`
	// LogOnly marks requests over the limit "detected" instead of "limited".
	LogOnly bool `json:"log_only,omitempty"`

	zone    *zone
	poolKey string
}

// CaddyModule implements caddy.Module.
func (*Handler) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "http.handlers.lr_rate_limit", New: func() caddy.Module { return new(Handler) }}
}

// zones keeps counters across config reloads: the new config provisions
// before the old one is cleaned up, so an unchanged zone stays referenced.
var zones = caddy.NewUsagePool()

// Provision implements caddy.Provisioner.
func (h *Handler) Provision(_ caddy.Context) error {
	if err := h.validate(); err != nil {
		return err
	}
	window := time.Duration(h.WindowSeconds) * time.Second
	h.poolKey = h.Zone + "|" + strconv.Itoa(h.Requests) + "|" + strconv.Itoa(h.WindowSeconds)
	v, _, err := zones.LoadOrNew(h.poolKey, func() (caddy.Destructor, error) {
		return newZone(window/time.Duration(h.Requests), window), nil
	})
	if err != nil {
		return err
	}
	z, ok := v.(*zone)
	if !ok {
		return errors.New("lr_rate_limit: zone has the wrong type")
	}
	h.zone = z
	return nil
}

func (h *Handler) validate() error {
	switch {
	case h.Zone == "" || len(h.Zone) > maxZoneName:
		return fmt.Errorf("lr_rate_limit: zone must be 1 to %d bytes", maxZoneName)
	case h.Requests < 1 || h.Requests > MaxRequests:
		return fmt.Errorf("lr_rate_limit: requests must be between 1 and %d", MaxRequests)
	case h.WindowSeconds < 1 || h.WindowSeconds > MaxWindowSeconds:
		return fmt.Errorf("lr_rate_limit: window_seconds must be between 1 and %d", MaxWindowSeconds)
	}
	return nil
}

// Cleanup implements caddy.CleanerUpper.
func (h *Handler) Cleanup() error {
	if h.poolKey == "" {
		return nil
	}
	_, err := zones.Delete(h.poolKey)
	return err
}

// ServeHTTP implements caddyhttp.MiddlewareHandler.
func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request, next caddyhttp.Handler) error {
	if key, ok := VisitorKey(r); ok {
		if wait, limited := h.zone.take(key, now()); limited {
			h.mark(w, r, wait)
		}
	}
	return next.ServeHTTP(w, r)
}

// mark records a request over the limit: "limited" with Retry-After (the
// longest wait of the rules that limited it), or "detected" in log only
// mode, which never overrides "limited".
func (h *Handler) mark(w http.ResponseWriter, r *http.Request, wait time.Duration) {
	if h.LogOnly {
		if caddyhttp.GetVar(r.Context(), Var) != Limited {
			caddyhttp.SetVar(r.Context(), Var, Detected)
		}
		return
	}
	caddyhttp.SetVar(r.Context(), Var, Limited)
	secs := max(int(math.Ceil(wait.Seconds())), 1)
	if prev, err := strconv.Atoi(w.Header().Get("Retry-After")); err == nil && prev > secs {
		secs = prev
	}
	w.Header().Set("Retry-After", strconv.Itoa(secs))
}

// VisitorKey is the visitor a request counts for: Caddy's client_ip (the
// connection's address when it isn't set), an IPv4 address or an IPv6 /64.
func VisitorKey(r *http.Request) (string, bool) {
	ip, _ := caddyhttp.GetVar(r.Context(), caddyhttp.ClientIPVarKey).(string)
	if ip == "" {
		host, _, err := net.SplitHostPort(r.RemoteAddr)
		if err != nil {
			return "", false
		}
		ip = host
	}
	a, err := netip.ParseAddr(ip)
	if err != nil {
		return "", false
	}
	a = a.Unmap().WithZone("")
	if a.Is4() {
		return a.String(), true
	}
	p, err := a.Prefix(64)
	if err != nil {
		return "", false
	}
	return p.String(), true
}

// tracked counts the visitors of all zones (MaxKeys).
var tracked atomic.Int64

const (
	shards     = 64
	sweepEvery = 4096
)

var seed = maphash.MakeSeed()

// zone is one rule's counters: per visitor the theoretical arrival time of
// its next request (GCRA), in Unix nanoseconds.
type zone struct {
	interval, window int64
	lastSweep        atomic.Int64
	shards           [shards]shard
}

type shard struct {
	mu  sync.Mutex
	m   map[string]int64
	ops int
}

func newZone(interval, window time.Duration) *zone {
	z := &zone{interval: int64(interval), window: int64(window)}
	for i := range z.shards {
		z.shards[i].m = map[string]int64{}
	}
	return z
}

// Destruct implements caddy.Destructor: the zone's visitors no longer count.
func (z *zone) Destruct() error {
	for i := range z.shards {
		s := &z.shards[i]
		s.mu.Lock()
		tracked.Add(-int64(len(s.m)))
		s.m = map[string]int64{}
		s.mu.Unlock()
	}
	return nil
}

// take counts a request of key at t. Over the limit it returns how long
// until the next request would pass, and the request doesn't count.
func (z *zone) take(key string, t time.Time) (time.Duration, bool) {
	at := t.UnixNano()
	s := &z.shards[maphash.String(seed, key)%shards]
	wait, limited, full := s.take(key, at, z.interval, z.window)
	if full && z.sweepAll(at) {
		wait, limited, _ = s.take(key, at, z.interval, z.window)
	}
	return wait, limited
}

// take is zone.take on one shard; full reports a new visitor that wasn't
// tracked because MaxKeys visitors are.
func (s *shard) take(key string, at, interval, window int64) (wait time.Duration, limited, full bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.ops++
	if s.ops%sweepEvery == 0 {
		s.sweep(at)
	}
	tat, known := s.m[key]
	if !known || tat < at {
		tat = at
	}
	next := tat + interval
	if next-at > window {
		return time.Duration(next - window - at), true, false
	}
	if !known {
		if tracked.Load() >= MaxKeys {
			return 0, false, true
		}
		tracked.Add(1)
	}
	s.m[key] = next
	return 0, false, false
}

// sweepAll sweeps every shard of the zone, at most once a second; it
// reports whether it ran.
func (z *zone) sweepAll(at int64) bool {
	last := z.lastSweep.Load()
	if at-last < int64(time.Second) || !z.lastSweep.CompareAndSwap(last, at) {
		return false
	}
	for i := range z.shards {
		s := &z.shards[i]
		s.mu.Lock()
		s.sweep(at)
		s.mu.Unlock()
	}
	return true
}

// sweep forgets visitors whose next request is already allowed as if they
// were new.
func (s *shard) sweep(at int64) {
	var n int64
	for k, tat := range s.m {
		if tat <= at {
			delete(s.m, k)
			n++
		}
	}
	tracked.Add(-n)
}

// Interface guards.
var (
	_ caddy.Provisioner           = (*Handler)(nil)
	_ caddy.CleanerUpper          = (*Handler)(nil)
	_ caddyhttp.MiddlewareHandler = (*Handler)(nil)
	_ caddy.Destructor            = (*zone)(nil)
)
