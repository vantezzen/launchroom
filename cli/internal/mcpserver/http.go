package mcpserver

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/cli/internal/api"
	"github.com/vantezzen/launchroom/cli/internal/link"
	"github.com/vantezzen/launchroom/cli/internal/mcp"
)

// idleServer is how long a token's server is kept after its last request.
const idleServer = 10 * time.Minute

// HTTPOptions wire the hosted server (the dashboard's /mcp, docs/16 §7.7).
type HTTPOptions struct {
	Version string
	// APIURL is the dashboard as this process reaches it.
	APIURL string
	Log    io.Writer
}

// NewHTTP serves the same tools over Streamable HTTP. Every request brings
// its own token, which the public API checks: this process holds no
// credentials and decides nothing about access.
func NewHTTP(opts HTTPOptions) http.Handler {
	h := &hosted{opts: opts, servers: map[string]*tokenServer{}}
	return &mcp.HTTPHandler{Authenticate: h.authenticate}
}

type hosted struct {
	opts HTTPOptions

	mu sync.Mutex
	// servers by the token's SHA-256, only for tokens the API accepted.
	servers map[string]*tokenServer
}

type tokenServer struct {
	*server
	used time.Time
}

func (h *hosted) authenticate(r *http.Request) (*mcp.Server, string, error) {
	// The API sees who really called: its rate limits, audit log and "last
	// used" name the client's address, and its links the public URL.
	*r = *r.WithContext(context.WithValue(r.Context(), forwardedKey{}, forwarded(r)))

	token := ""
	if scheme, t, ok := strings.Cut(r.Header.Get("Authorization"), " "); ok && strings.EqualFold(scheme, "Bearer") {
		token = strings.TrimSpace(t)
	}
	sum := sha256.Sum256([]byte(token))
	key := hex.EncodeToString(sum[:])

	h.mu.Lock()
	known := h.servers[key]
	h.mu.Unlock()
	s := known
	if s == nil {
		s = &tokenServer{server: h.newServer(token, publicURL(r))}
	}
	if _, err := s.fetchMe(r.Context()); err != nil {
		return nil, "", refusal(err)
	}

	h.mu.Lock()
	defer h.mu.Unlock()
	now := time.Now()
	if known == nil {
		for k, old := range h.servers {
			if now.Sub(old.used) > idleServer {
				delete(h.servers, k)
			}
		}
		if other := h.servers[key]; other != nil {
			s = other // a request at the same moment was faster
		}
		h.servers[key] = s
	}
	s.used = now
	return s.srv, key, nil
}

func (h *hosted) newServer(token, public string) *server {
	client := api.New(h.opts.APIURL, token, "launchroom-mcp/"+h.opts.Version)
	s := newServer(Options{
		Version: h.opts.Version,
		Log:     h.opts.Log,
		Remote:  true,
		Session: func(*link.Link) (*api.Client, string, error) { return client, public, nil },
	})
	t := &forwardTransport{unauthorized: s.forget}
	client.HTTP.Transport, client.StreamHTTP.Transport, client.TransferHTTP.Transport = t, t, t
	return s
}

// refusal is the HTTP answer for a token the API didn't accept, or an API
// that can't be asked.
func refusal(err error) error {
	var e *api.Error
	if !errors.As(err, &e) {
		return &mcp.HTTPError{Status: http.StatusServiceUnavailable, Message: "launchroom can't be reached right now."}
	}
	switch {
	case e.Status == http.StatusUnauthorized:
		challenge := e.Challenge
		if challenge == "" {
			challenge = "Bearer"
		}
		return &mcp.HTTPError{Status: http.StatusUnauthorized, Message: "Sign in to launchroom.", Challenge: challenge}
	case e.Status >= 400 && e.Status < 500:
		return &mcp.HTTPError{Status: e.Status, Message: e.Message, RetryAfter: e.RetryAfter}
	}
	return &mcp.HTTPError{Status: http.StatusServiceUnavailable, Message: "launchroom can't be reached right now.", RetryAfter: e.RetryAfter}
}

// ---- forwarding

type forwardedKey struct{}

var forwardedHeaders = []string{"X-Forwarded-For", "X-Forwarded-Host", "X-Forwarded-Proto"}

// forwarded copies the proxy headers the dashboard's own Caddy set.
func forwarded(r *http.Request) http.Header {
	out := http.Header{}
	for _, name := range forwardedHeaders {
		if v := r.Header.Get(name); v != "" {
			out.Set(name, v)
		}
	}
	return out
}

// publicURL is the dashboard as the client reaches it, for display.
func publicURL(r *http.Request) string {
	proto, host := r.Header.Get("X-Forwarded-Proto"), r.Header.Get("X-Forwarded-Host")
	if proto == "" {
		proto = "http"
	}
	if host == "" {
		host = r.Host
	}
	return proto + "://" + host
}

type forwardTransport struct {
	// unauthorized runs when the API refuses the token.
	unauthorized func()
}

func (t *forwardTransport) RoundTrip(req *http.Request) (*http.Response, error) {
	if h, ok := req.Context().Value(forwardedKey{}).(http.Header); ok {
		req = req.Clone(req.Context())
		for name, v := range h {
			req.Header[name] = v
		}
	}
	resp, err := http.DefaultTransport.RoundTrip(req)
	if err == nil && resp.StatusCode == http.StatusUnauthorized {
		t.unauthorized()
	}
	return resp, err
}
