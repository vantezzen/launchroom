package mcpserver

import (
	"bufio"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
	"time"
)

const modern = "2026-07-28"

func hostedServer(t *testing.T, f *fakeAPI) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(NewHTTP(HTTPOptions{Version: "test", APIURL: f.srv.URL}))
	t.Cleanup(srv.Close)
	return srv
}

// post sends one message; headers override the defaults ("" removes one).
// The body is closed when the test ends.
func post(ctx context.Context, t *testing.T, url string, body any, headers map[string]string) *answer {
	t.Helper()
	b, _ := json.Marshal(body)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url+"/mcp", strings.NewReader(string(b)))
	if err != nil {
		t.Fatal(err)
	}
	h := map[string]string{"Authorization": "Bearer tok", "Content-Type": "application/json", "Accept": "application/json, text/event-stream"}
	for k, v := range headers {
		h[k] = v
	}
	for k, v := range h {
		if v != "" {
			req.Header.Set(k, v)
		}
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = resp.Body.Close() })
	return &answer{StatusCode: resp.StatusCode, Header: resp.Header, Body: resp.Body}
}

type answer struct {
	StatusCode int
	Header     http.Header
	Body       io.Reader
}

func rpc(id any, method string, params map[string]any) map[string]any {
	m := map[string]any{"jsonrpc": "2.0", "method": method, "params": params}
	if id != nil {
		m["id"] = id
	}
	return m
}

func modernRPC(id any, method string, params map[string]any) (map[string]any, map[string]string) {
	if params == nil {
		params = map[string]any{}
	}
	meta, _ := params["_meta"].(map[string]any)
	if meta == nil {
		meta = map[string]any{}
	}
	meta["io.modelcontextprotocol/protocolVersion"] = modern
	meta["io.modelcontextprotocol/clientCapabilities"] = map[string]any{}
	params["_meta"] = meta
	headers := map[string]string{"MCP-Protocol-Version": modern, "Mcp-Method": method}
	if name, ok := params["name"].(string); ok {
		headers["Mcp-Name"] = name
	}
	return rpc(id, method, params), headers
}

func readJSON(t *testing.T, resp *answer) map[string]any {
	t.Helper()
	var m map[string]any
	if err := json.NewDecoder(resp.Body).Decode(&m); err != nil {
		t.Fatalf("answer %d is not JSON: %v", resp.StatusCode, err)
	}
	return m
}

// events reads an event stream to its end.
func events(t *testing.T, resp *answer) []map[string]any {
	t.Helper()
	if ct := resp.Header.Get("Content-Type"); ct != "text/event-stream" {
		b, _ := io.ReadAll(resp.Body)
		t.Fatalf("content type %q: %s", ct, b)
	}
	var out []map[string]any
	sc := bufio.NewScanner(resp.Body)
	sc.Buffer(nil, 4<<20)
	for sc.Scan() {
		if data, ok := strings.CutPrefix(sc.Text(), "data: "); ok {
			var m map[string]any
			if err := json.Unmarshal([]byte(data), &m); err != nil {
				t.Fatal(err)
			}
			out = append(out, m)
		}
	}
	return out
}

func TestHostedNeedsAToken(t *testing.T) {
	f := newFakeAPI(t)
	srv := hostedServer(t, f)
	for _, auth := range []string{"", "Bearer wrong", "Basic dG9r"} {
		resp := post(t.Context(), t, srv.URL, rpc(1, "initialize", map[string]any{}), map[string]string{"Authorization": auth})
		if resp.StatusCode != 401 || resp.Header.Get("WWW-Authenticate") != challenge {
			t.Errorf("%q = %d %q", auth, resp.StatusCode, resp.Header.Get("WWW-Authenticate"))
		}
	}
}

func TestHostedRefusesOtherSitesAndMethods(t *testing.T) {
	f := newFakeAPI(t)
	srv := hostedServer(t, f)
	for origin, want := range map[string]int{"https://evil.example": 403, "null": 403, srv.URL: 200, "vscode-file://vscode-app": 200} {
		resp := post(t.Context(), t, srv.URL, rpc(1, "ping", map[string]any{}), map[string]string{"Origin": origin})
		if resp.StatusCode != want {
			t.Errorf("Origin %s = %d, want %d", origin, resp.StatusCode, want)
		}
	}
	req, _ := http.NewRequestWithContext(t.Context(), http.MethodGet, srv.URL+"/mcp", nil)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != 405 || resp.Header.Get("Allow") != "POST" {
		t.Errorf("GET = %d", resp.StatusCode)
	}
}

func TestHostedWithTheInitializeHandshake(t *testing.T) {
	f := newFakeAPI(t)
	srv := hostedServer(t, f)
	resp := post(t.Context(), t, srv.URL, rpc(1, "initialize", map[string]any{
		"protocolVersion": "2025-11-25", "capabilities": map[string]any{"roots": map[string]any{}}, "clientInfo": map[string]any{"name": "t", "version": "1"},
	}), map[string]string{"X-Forwarded-For": "203.0.113.7", "X-Forwarded-Host": "lr.example", "X-Forwarded-Proto": "https"})
	init := readJSON(t, resp)["result"].(map[string]any)
	if init["protocolVersion"] != "2025-11-25" || !strings.Contains(init["instructions"].(string), ".launchroom/project.json") {
		t.Errorf("initialize = %v", init)
	}
	if want := []string{"203.0.113.7", "lr.example", "https"}; !reflect.DeepEqual(f.forwarded, want) {
		t.Errorf("the API was called with %v, want %v", f.forwarded, want)
	}
	if resp := post(t.Context(), t, srv.URL, rpc(nil, "notifications/initialized", nil), nil); resp.StatusCode != 202 {
		t.Errorf("notification = %d", resp.StatusCode)
	}

	who := events(t, post(t.Context(), t, srv.URL, rpc(2, "tools/call", map[string]any{"name": "whoami", "arguments": map[string]any{}}), nil))
	text := who[0]["result"].(map[string]any)["content"].([]any)[0].(map[string]any)["text"].(string)
	if !strings.Contains(text, "Signed in to https://lr.example as Ada") || strings.Contains(text, "launchroom login") || strings.Contains(text, "launchroom link") {
		t.Errorf("whoami = %s", text)
	}

	resp = post(t.Context(), t, srv.URL, rpc(3, "ping", map[string]any{}), map[string]string{"MCP-Protocol-Version": "1900-01-01"})
	if e := readJSON(t, resp)["error"].(map[string]any); resp.StatusCode != 400 || e["code"] != float64(-32022) {
		t.Errorf("unknown revision = %d %v", resp.StatusCode, e)
	}
}

func TestHostedStreamsProgress(t *testing.T) {
	f := newFakeAPI(t)
	f.deployStatuses = []string{"active"}
	srv := hostedServer(t, f)
	msgs := events(t, post(t.Context(), t, srv.URL, rpc(9, "tools/call", map[string]any{
		"name": "wait_for_deployment", "arguments": map[string]any{"deployment": newID}, "_meta": map[string]any{"progressToken": "p1"},
	}), nil))
	last := msgs[len(msgs)-1]
	if last["id"] != float64(9) || last["result"] == nil {
		t.Errorf("last event = %v", last)
	}
	for _, m := range msgs[:len(msgs)-1] {
		if m["method"] != "notifications/progress" || m["params"].(map[string]any)["progressToken"] != "p1" {
			t.Errorf("event = %v", m)
		}
	}
}

func TestHostedWithoutAHandshake(t *testing.T) {
	f := newFakeAPI(t)
	srv := hostedServer(t, f)

	body, headers := modernRPC(1, "server/discover", nil)
	d := readJSON(t, post(t.Context(), t, srv.URL, body, headers))["result"].(map[string]any)
	if d["resultType"] != "complete" || d["supportedVersions"].([]any)[0] != modern || d["cacheScope"] != "private" || d["ttlMs"] == nil {
		t.Errorf("discover = %v", d)
	}

	body, headers = modernRPC(2, "tools/list", nil)
	l := readJSON(t, post(t.Context(), t, srv.URL, body, headers))["result"].(map[string]any)
	if len(l["tools"].([]any)) < 20 || l["ttlMs"] != float64(60000) {
		t.Errorf("tools/list = %v", l)
	}

	body, headers = modernRPC(3, "tools/call", map[string]any{"name": "list_projects", "arguments": map[string]any{}})
	msgs := events(t, post(t.Context(), t, srv.URL, body, headers))
	if res := msgs[len(msgs)-1]["result"].(map[string]any); res["resultType"] != "complete" || res["structuredContent"] == nil {
		t.Errorf("tools/call = %v", res)
	}

	refused := func(name string, body map[string]any, headers map[string]string, status int, code float64) {
		t.Helper()
		resp := post(t.Context(), t, srv.URL, body, headers)
		e, _ := readJSON(t, resp)["error"].(map[string]any)
		if resp.StatusCode != status || e["code"] != code {
			t.Errorf("%s = %d %v, want %d %v", name, resp.StatusCode, e, status, code)
		}
	}
	body, headers = modernRPC(4, "initialize", nil)
	refused("a removed method", body, headers, 404, -32601)
	body, headers = modernRPC(5, "tools/call", map[string]any{"name": "rollback", "arguments": map[string]any{}})
	headers["Mcp-Name"] = "whoami"
	refused("a header that contradicts the body", body, headers, 400, -32020)
	headers["Mcp-Name"] = ""
	refused("a missing header", body, headers, 400, -32020)
	body, headers = modernRPC(6, "tools/list", nil)
	body["params"].(map[string]any)["_meta"].(map[string]any)["io.modelcontextprotocol/protocolVersion"] = "2030-01-01"
	headers["MCP-Protocol-Version"] = "2030-01-01"
	refused("a later revision", body, headers, 400, -32022)
}

// Who stops a command: the client (either revision's way), never a broken
// connection of a client that has another way to say stop.
func TestHostedCancellation(t *testing.T) {
	args := map[string]any{"name": "run_command", "arguments": map[string]any{"service": webID, "argv": []string{"sleep", "100"}, "confirm": true}}
	start := func(t *testing.T, body map[string]any, headers map[string]string) (*fakeAPI, *httptest.Server, context.CancelFunc) {
		f := newFakeAPI(t)
		f.slowRun = true
		srv := hostedServer(t, f)
		ctx, cancel := context.WithCancel(t.Context())
		post(ctx, t, srv.URL, body, headers)
		eventually(t, "the command runs", func() bool { return f.saw("GET /command-runs/" + runID) })
		return f, srv, cancel
	}
	stopped := func(f *fakeAPI) func() bool {
		return func() bool { return f.saw("POST /command-runs/" + runID + "/cancel") }
	}

	t.Run("notifications/cancelled", func(t *testing.T) {
		f, srv, _ := start(t, rpc(7, "tools/call", args), map[string]string{"Mcp-Session-Id": "a"})
		post(t.Context(), t, srv.URL, rpc(nil, "notifications/cancelled", map[string]any{"requestId": 7}), map[string]string{"Mcp-Session-Id": "another client"})
		time.Sleep(50 * time.Millisecond)
		if stopped(f)() {
			t.Fatal("another client's request id stopped this call")
		}
		post(t.Context(), t, srv.URL, rpc(nil, "notifications/cancelled", map[string]any{"requestId": 7}), map[string]string{"Mcp-Session-Id": "a"})
		eventually(t, "the command is cancelled", stopped(f))
	})
	t.Run("a broken connection", func(t *testing.T) {
		f, srv, drop := start(t, rpc(7, "tools/call", args), nil)
		drop()
		srv.Close() // waits for the call to end
		if stopped(f)() {
			t.Error("a lost connection stopped the command")
		}
	})
	t.Run("closing the stream since "+modern, func(t *testing.T) {
		body, headers := modernRPC(7, "tools/call", args)
		f, _, drop := start(t, body, headers)
		drop()
		eventually(t, "the command is cancelled", stopped(f))
	})
}

func eventually(t *testing.T, what string, ok func() bool) {
	t.Helper()
	for deadline := time.Now().Add(5 * time.Second); !ok(); time.Sleep(5 * time.Millisecond) {
		if time.Now().After(deadline) {
			t.Fatalf("never: %s", what)
		}
	}
}

func TestHostedNoticesARevokedToken(t *testing.T) {
	f := newFakeAPI(t)
	h := &hosted{opts: HTTPOptions{APIURL: f.srv.URL}, servers: map[string]*tokenServer{}}
	r := httptest.NewRequestWithContext(t.Context(), http.MethodPost, "/mcp", nil)
	r.Header.Set("Authorization", "Bearer tok")
	if _, _, err := h.authenticate(r); err != nil {
		t.Fatal(err)
	}
	for _, s := range h.servers {
		if s.me == nil {
			t.Fatal("the token's access is cached")
		}
		c, _ := s.connect(t.Context())
		c.client.Token = "revoked"
		if _, err := c.client.Projects(t.Context()); err == nil || s.me != nil {
			t.Errorf("a 401 must clear the cache: %v", err)
		}
	}
	if len(h.servers) != 1 {
		t.Errorf("servers = %d", len(h.servers))
	}
}
