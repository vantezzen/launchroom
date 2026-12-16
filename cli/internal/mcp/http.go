package mcp

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

// keepAlive is how often a quiet event stream gets a comment line, so
// proxies and clients don't give up on a tool that waits.
const keepAlive = 15 * time.Second

// ErrDisconnected is the cause of a call's cancelled context when only the
// connection broke: the client didn't ask to stop the work it started.
var ErrDisconnected = errors.New("the client disconnected")

// HTTPError is a request refused before any JSON-RPC handling.
type HTTPError struct {
	Status  int
	Message string
	// Challenge is the WWW-Authenticate header of a 401.
	Challenge  string
	RetryAfter time.Duration
}

func (e *HTTPError) Error() string { return e.Message }

// HTTPHandler serves MCP's Streamable HTTP transport on one URL, without
// sessions: every POST is authenticated on its own and any instance can
// answer it. It speaks ModernVersion and, for clients that open with
// initialize, ProtocolVersions.
type HTTPHandler struct {
	// Authenticate returns the server for the request's credentials and a
	// key that is the same for the same credentials; an *HTTPError is
	// answered as it is.
	Authenticate func(r *http.Request) (srv *Server, key string, err error)

	mu    sync.Mutex
	calls map[string]context.CancelCauseFunc
}

func (h *HTTPHandler) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	if foreignOrigin(r) {
		refuse(w, &HTTPError{Status: http.StatusForbidden, Message: "This Origin is not allowed."})
		return
	}
	if r.Method != http.MethodPost {
		w.Header().Set("Allow", http.MethodPost)
		refuse(w, &HTTPError{Status: http.StatusMethodNotAllowed, Message: "Send MCP messages with POST."})
		return
	}
	srv, key, err := h.Authenticate(r)
	if err != nil {
		var he *HTTPError
		if !errors.As(err, &he) {
			he = &HTTPError{Status: http.StatusInternalServerError, Message: "internal error"}
		}
		refuse(w, he)
		return
	}
	body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, maxMessage))
	if err != nil {
		var tooLarge *http.MaxBytesError
		if errors.As(err, &tooLarge) {
			refuse(w, &HTTPError{Status: http.StatusRequestEntityTooLarge, Message: "message larger than 8 MiB"})
		}
		return
	}
	// The server's read timeout is for the body; left on, it would end a
	// waiting call's context.
	_ = http.NewResponseController(w).SetReadDeadline(time.Time{})
	var m message
	if err := json.Unmarshal(bytes.TrimSpace(body), &m); err != nil {
		badRequest(w, nil, &RPCError{Code: CodeParseError, Message: "expected one JSON-RPC message: " + err.Error()})
		return
	}
	if m.JSONRPC != "2.0" {
		badRequest(w, m.ID, &RPCError{Code: CodeInvalidRequest, Message: `jsonrpc must be "2.0"`})
		return
	}
	modern, rpcErr := era(r, m)
	if rpcErr != nil {
		badRequest(w, m.ID, rpcErr)
		return
	}
	if len(m.ID) == 0 || m.Method == "" {
		// A notification, or an answer to a question this server never asks.
		if m.Method == "notifications/cancelled" {
			var p struct {
				RequestID json.RawMessage `json:"requestId"`
			}
			if json.Unmarshal(m.Params, &p) == nil {
				h.cancel(callKey(r, key, p.RequestID))
			}
		}
		w.WriteHeader(http.StatusAccepted)
		return
	}
	h.answer(w, r, srv, key, m, modern)
}

// answer runs one request: tools as an event stream (they can wait for
// minutes and report progress), everything else as one JSON object.
func (h *HTTPHandler) answer(w http.ResponseWriter, r *http.Request, srv *Server, key string, m message, modern bool) {
	// The connection ending cancels the call in both eras, but means "stop"
	// only in the modern one; before it, clients send notifications/cancelled.
	ctx, cancel := context.WithCancelCause(context.WithoutCancel(r.Context()))
	defer cancel(nil)
	defer context.AfterFunc(r.Context(), func() {
		if modern {
			cancel(context.Canceled)
		} else {
			cancel(ErrDisconnected)
		}
	})()

	run := func(send func(message)) message {
		if modern {
			return srv.modern(ctx, m, send)
		}
		if m.Method == "initialize" {
			res, _, err := srv.initialize(m.Params)
			return srv.response(m.ID, res, err)
		}
		res, err := srv.handle(ctx, m, send)
		return srv.response(m.ID, res, err)
	}

	if m.Method != "tools/call" || !strings.Contains(r.Header.Get("Accept"), "text/event-stream") {
		if m.Method == "initialize" && !modern {
			// Not a session: only tells one client's request ids from another's
			// when it cancels a call. Nothing is stored and any value is accepted.
			w.Header().Set("Mcp-Session-Id", rand.Text())
		}
		res := run(func(message) {})
		status := http.StatusOK
		if modern && res.Error != nil && res.Error.Code == CodeMethodNotFound {
			status = http.StatusNotFound
		}
		writeMessage(w, status, res)
		return
	}

	if ck := callKey(r, key, m.ID); ck != "" && !modern {
		h.register(ck, cancel)
		defer h.forget(ck)
	}
	w.Header().Set("Content-Type", "text/event-stream")
	w.Header().Set("X-Accel-Buffering", "no")
	rc := http.NewResponseController(w)
	w.WriteHeader(http.StatusOK)
	_ = rc.Flush()

	events := make(chan message)
	done := make(chan message, 1)
	go func() {
		done <- run(func(m message) {
			select {
			case events <- m:
			case <-ctx.Done():
			}
		})
	}()
	tick := time.NewTicker(keepAlive)
	defer tick.Stop()
	emit := func(m message) {
		if b, err := json.Marshal(m); err == nil && r.Context().Err() == nil {
			_, _ = w.Write([]byte("event: message\ndata: " + string(b) + "\n\n"))
			_ = rc.Flush()
		}
	}
	for {
		select {
		case m := <-events:
			emit(m)
		case <-tick.C:
			if r.Context().Err() == nil {
				_, _ = w.Write([]byte(": waiting\n\n"))
				_ = rc.Flush()
			}
		case res := <-done:
			// Nobody waits for a cancelled call's answer.
			if ctx.Err() == nil {
				emit(res)
			}
			return
		}
	}
}

// ---- cancelling calls (revisions before ModernVersion)

// callKey names a running call: the same credentials, the same client (the
// id initialize handed out) and the same request id. "" without that id:
// two clients on one token would stop each other's calls.
func callKey(r *http.Request, key string, id json.RawMessage) string {
	session := r.Header.Get("Mcp-Session-Id")
	if session == "" || len(session) > 64 || len(id) == 0 {
		return ""
	}
	return key + "\n" + session + "\n" + string(id)
}

func (h *HTTPHandler) register(key string, cancel context.CancelCauseFunc) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if h.calls == nil {
		h.calls = map[string]context.CancelCauseFunc{}
	}
	h.calls[key] = cancel
}

func (h *HTTPHandler) forget(key string) {
	h.mu.Lock()
	defer h.mu.Unlock()
	delete(h.calls, key)
}

func (h *HTTPHandler) cancel(key string) {
	h.mu.Lock()
	cancel := h.calls[key]
	h.mu.Unlock()
	if cancel != nil {
		cancel(context.Canceled)
	}
}

// ---- revisions

const (
	metaVersion      = "io.modelcontextprotocol/protocolVersion"
	metaCapabilities = "io.modelcontextprotocol/clientCapabilities"
	metaServerInfo   = "io.modelcontextprotocol/serverInfo"
)

// era tells whether m follows ModernVersion and checks what that revision
// requires: the version in _meta, and headers that repeat the body.
func era(r *http.Request, m message) (modern bool, _ *RPCError) {
	header := r.Header.Get("Mcp-Protocol-Version")
	var p struct {
		Name string                     `json:"name"`
		URI  string                     `json:"uri"`
		Meta map[string]json.RawMessage `json:"_meta"`
	}
	_ = json.Unmarshal(m.Params, &p)
	var version string
	_ = json.Unmarshal(p.Meta[metaVersion], &version)

	if version == "" && header != ModernVersion {
		if header != "" && !slices.Contains(ProtocolVersions, header) {
			return false, unsupported(header)
		}
		return false, nil
	}
	if len(m.ID) == 0 {
		return true, nil // the revision defines no headers for notifications
	}
	if version == "" {
		return true, &RPCError{Code: CodeInvalidParams, Message: "params._meta needs " + metaVersion}
	}
	if header != version {
		return true, mismatch("MCP-Protocol-Version", header, version)
	}
	if version != ModernVersion {
		return true, unsupported(version)
	}
	if p.Meta[metaCapabilities] == nil {
		return true, &RPCError{Code: CodeInvalidParams, Message: "params._meta needs " + metaCapabilities}
	}
	if got := r.Header.Get("Mcp-Method"); got != m.Method {
		return true, mismatch("Mcp-Method", got, m.Method)
	}
	want := ""
	switch m.Method {
	case "tools/call", "prompts/get":
		want = p.Name
	case "resources/read":
		want = p.URI
	default:
		return true, nil
	}
	if got := headerValue(r.Header.Get("Mcp-Name")); got != want {
		return true, mismatch("Mcp-Name", got, want)
	}
	return true, nil
}

// headerValue decodes the =?base64?…?= form of a mirrored header.
func headerValue(v string) string {
	if enc, ok := strings.CutPrefix(v, "=?base64?"); ok {
		if enc, ok = strings.CutSuffix(enc, "?="); ok {
			if b, err := base64.StdEncoding.DecodeString(enc); err == nil {
				return string(b)
			}
		}
	}
	return v
}

func mismatch(header, got, want string) *RPCError {
	return &RPCError{Code: CodeHeaderMismatch, Message: "Header mismatch: " + header + " is " + strconv.Quote(got) + ", the body says " + strconv.Quote(want)}
}

func unsupported(version string) *RPCError {
	return &RPCError{Code: CodeUnsupportedVersion, Message: "Unsupported protocol version", Data: map[string]any{
		"supported": append([]string{ModernVersion}, ProtocolVersions...),
		"requested": version,
	}}
}

// modern answers a ModernVersion request: the same methods without the
// handshake, with the result fields that revision adds.
func (s *Server) modern(ctx context.Context, m message, send func(message)) message {
	var res any
	var err error
	ttl := -1 // milliseconds a client may reuse the result; -1: not cacheable
	switch m.Method {
	case "server/discover":
		ttl = 3600_000
		res = map[string]any{
			"supportedVersions": append([]string{ModernVersion}, ProtocolVersions...),
			"capabilities":      s.capabilities(),
			"instructions":      s.Instructions,
		}
	case "tools/list":
		ttl = 60_000 // the token's access can change
		res, err = s.handle(ctx, m, send)
	case "prompts/list", "resources/list", "resources/templates/list":
		ttl = 3600_000
		res, err = s.handle(ctx, m, send)
	case "resources/read":
		ttl = 0
		res, err = s.handle(ctx, m, send)
	case "tools/call", "prompts/get":
		res, err = s.handle(ctx, m, send)
	default:
		err = &RPCError{Code: CodeMethodNotFound, Message: "unknown method " + m.Method}
	}
	out := s.response(m.ID, res, err)
	if out.Error != nil {
		if out.Error.Code == CodeResourceNotFound {
			out.Error = &RPCError{Code: CodeInvalidParams, Message: out.Error.Message}
		}
		return out
	}
	fields := map[string]any{}
	var result map[string]json.RawMessage
	if err := json.Unmarshal(out.Result, &result); err != nil {
		return s.response(m.ID, nil, err)
	}
	for k, v := range result {
		fields[k] = v
	}
	fields["resultType"] = "complete"
	fields["_meta"] = map[string]any{metaServerInfo: s.info()}
	if ttl >= 0 {
		fields["ttlMs"] = ttl
		fields["cacheScope"] = "private"
	}
	return s.response(m.ID, fields, nil)
}

// ---- responses

func badRequest(w http.ResponseWriter, id json.RawMessage, e *RPCError) {
	writeMessage(w, http.StatusBadRequest, message{JSONRPC: "2.0", ID: id, Error: e})
}

func refuse(w http.ResponseWriter, e *HTTPError) {
	if e.Challenge != "" {
		w.Header().Set("WWW-Authenticate", e.Challenge)
	}
	if e.RetryAfter > 0 {
		w.Header().Set("Retry-After", strconv.Itoa(int(e.RetryAfter.Seconds())))
	}
	writeMessage(w, e.Status, message{JSONRPC: "2.0", Error: &RPCError{Code: -32000, Message: e.Message}})
}

func writeMessage(w http.ResponseWriter, status int, m message) {
	b, err := json.Marshal(m)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_, _ = w.Write(b)
}

// foreignOrigin reports a request sent by a web page of another site (DNS
// rebinding, docs/09 R62). Editors built on a browser engine send their own
// schemes, which no web page can have.
func foreignOrigin(r *http.Request) bool {
	origin := r.Header.Get("Origin")
	if origin == "" {
		return false
	}
	u, err := url.Parse(origin)
	if err != nil || u.Scheme == "" {
		return true // "null" (a sandboxed page) or not an origin
	}
	if u.Scheme == "http" || u.Scheme == "https" {
		return !strings.EqualFold(u.Host, r.Host)
	}
	return false
}
