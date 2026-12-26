package screenshot

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/netip"
	"regexp"
	"sync"
	"time"

	"github.com/coder/websocket"
)

// A minimal DevTools client: one page target, commands with ids, events
// delivered in order. launchroomd never evaluates script in the page.

var reTargetID = regexp.MustCompile(`^[A-F0-9]{32}$`)

// maxCDPMessage bounds one DevTools message (a screenshot is the largest).
const maxCDPMessage = 8 << 20

type cdpMessage struct {
	ID     int64           `json:"id,omitempty"`
	Method string          `json:"method,omitempty"`
	Params json.RawMessage `json:"params,omitempty"`
	Result json.RawMessage `json:"result,omitempty"`
	Error  *struct {
		Message string `json:"message"`
	} `json:"error,omitempty"`
}

type cdpEvent struct {
	Method string
	Params json.RawMessage
}

type cdp struct {
	conn   *websocket.Conn
	next   int64
	mu     sync.Mutex
	wait   map[int64]chan cdpMessage
	events chan cdpEvent
	done   chan struct{}
	err    error
}

// pageTarget waits for the browser's DevTools on addr and returns its first
// page target's id.
// pageTarget returns the id of the browser's page, opening one with
// PUT /json/new when the browser started without (headless-shell does).
func pageTarget(ctx context.Context, addr netip.AddrPort) (string, error) {
	client := &http.Client{Timeout: 2 * time.Second}
	for {
		if id, up := devtools(ctx, client, http.MethodGet, addr, "/json/list"); id != "" {
			return id, nil
		} else if up {
			if id, _ := devtools(ctx, client, http.MethodPut, addr, "/json/new?about:blank"); id != "" {
				return id, nil
			}
		}
		select {
		case <-ctx.Done():
			return "", fmt.Errorf("the browser's DevTools didn't answer: %w", ctx.Err())
		case <-time.After(200 * time.Millisecond):
		}
	}
}

// devtools asks DevTools' HTTP endpoint for a page target: /json/list
// answers a list, /json/new one target. up says DevTools answered at all.
func devtools(ctx context.Context, client *http.Client, method string, addr netip.AddrPort, path string) (id string, up bool) {
	req, err := http.NewRequestWithContext(ctx, method, "http://"+addr.String()+path, nil)
	if err != nil {
		return "", false
	}
	res, err := client.Do(req)
	if err != nil {
		return "", false
	}
	body, _ := io.ReadAll(io.LimitReader(res.Body, 64<<10))
	_ = res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return "", true
	}
	type target struct {
		ID   string `json:"id"`
		Type string `json:"type"`
	}
	var targets []target
	if json.Unmarshal(body, &targets) != nil {
		var one target
		if json.Unmarshal(body, &one) != nil {
			return "", true
		}
		targets = []target{one}
	}
	for _, t := range targets {
		if t.Type == "page" && reTargetID.MatchString(t.ID) {
			return t.ID, true
		}
	}
	return "", true
}

func dialCDP(ctx context.Context, addr netip.AddrPort, target string) (*cdp, error) {
	conn, resp, err := websocket.Dial(ctx, "ws://"+addr.String()+"/devtools/page/"+target, nil)
	if resp != nil && resp.Body != nil {
		_ = resp.Body.Close() // the library owns the connection; this only satisfies bodyclose
	}
	if err != nil {
		return nil, err
	}
	conn.SetReadLimit(maxCDPMessage)
	c := &cdp{conn: conn, wait: map[int64]chan cdpMessage{}, events: make(chan cdpEvent, 1024), done: make(chan struct{})}
	go c.read(context.WithoutCancel(ctx))
	return c, nil
}

func (c *cdp) read(ctx context.Context) {
	defer close(c.done)
	for {
		_, data, err := c.conn.Read(ctx)
		if err != nil {
			c.err = err
			return
		}
		var m cdpMessage
		if json.Unmarshal(data, &m) != nil {
			continue
		}
		if m.ID != 0 {
			c.mu.Lock()
			ch := c.wait[m.ID]
			delete(c.wait, m.ID)
			c.mu.Unlock()
			if ch != nil {
				ch <- m
			}
			continue
		}
		select {
		case c.events <- cdpEvent{Method: m.Method, Params: m.Params}:
		default: // a page flooding events loses the oldest ones' successors
		}
	}
}

// call sends a command and decodes its result into out (may be nil).
func (c *cdp) call(ctx context.Context, method string, params any, out any) error {
	c.mu.Lock()
	c.next++
	id := c.next
	ch := make(chan cdpMessage, 1)
	c.wait[id] = ch
	c.mu.Unlock()
	raw, err := json.Marshal(params)
	if err != nil {
		return err
	}
	msg, _ := json.Marshal(cdpMessage{ID: id, Method: method, Params: raw})
	if err := c.conn.Write(ctx, websocket.MessageText, msg); err != nil {
		return err
	}
	select {
	case m := <-ch:
		if m.Error != nil {
			return fmt.Errorf("%s: %s", method, m.Error.Message)
		}
		if out != nil {
			return json.Unmarshal(m.Result, out)
		}
		return nil
	case <-c.done:
		return errors.Join(errors.New(method+": the browser closed the connection"), c.err)
	case <-ctx.Done():
		return ctx.Err()
	}
}

func (c *cdp) close() { _ = c.conn.Close(websocket.StatusNormalClosure, "") }

// page drives one navigation and capture.
type page struct {
	c        *cdp
	target   string
	loaderID string
	status   int
	loaded   bool
	idle     bool
}

type navigateResult struct {
	FrameID   string `json:"frameId"`
	LoaderID  string `json:"loaderId"`
	ErrorText string `json:"errorText"`
}

func (p *page) setup(ctx context.Context, width, height, scale int) error {
	for _, step := range []struct {
		method string
		params any
	}{
		{"Page.enable", struct{}{}},
		{"Network.enable", struct{}{}},
		{"Page.setLifecycleEventsEnabled", map[string]bool{"enabled": true}},
		{"Emulation.setDeviceMetricsOverride", map[string]any{"width": width, "height": height, "deviceScaleFactor": scale, "mobile": false}},
		{"Emulation.setEmulatedMedia", map[string]any{"features": []map[string]string{{"name": "prefers-color-scheme", "value": "light"}}}},
	} {
		if err := p.c.call(ctx, step.method, step.params, nil); err != nil {
			return err
		}
	}
	return nil
}

// navigate opens url and returns Chrome's error text for a failed load.
func (p *page) navigate(ctx context.Context, url string) (string, error) {
	var r navigateResult
	if err := p.c.call(ctx, "Page.navigate", map[string]string{"url": url}, &r); err != nil {
		return "", err
	}
	p.loaderID = r.LoaderID
	return r.ErrorText, nil
}

// wait handles events until the load event (up to loadBy) and then network
// idle (up to idleBy). It returns whether the page loaded.
func (p *page) wait(ctx context.Context, loadBy, idleBy time.Time) {
	for {
		deadline := loadBy
		if p.loaded {
			deadline = idleBy
		}
		if p.loaded && p.idle {
			return
		}
		t := time.NewTimer(time.Until(deadline))
		select {
		case <-ctx.Done():
			t.Stop()
			return
		case <-t.C:
			return
		case <-p.c.done:
			t.Stop()
			return
		case ev := <-p.c.events:
			t.Stop()
			p.event(ev)
		}
	}
}

func (p *page) event(ev cdpEvent) {
	switch ev.Method {
	case "Network.responseReceived":
		var r struct {
			LoaderID string `json:"loaderId"`
			Type     string `json:"type"`
			Response struct {
				Status float64 `json:"status"`
			} `json:"response"`
		}
		if json.Unmarshal(ev.Params, &r) == nil && r.Type == "Document" && r.LoaderID == p.loaderID {
			p.status = int(r.Response.Status)
		}
	case "Page.loadEventFired":
		p.loaded = true
	case "Page.lifecycleEvent":
		var l struct {
			LoaderID string `json:"loaderId"`
			Name     string `json:"name"`
		}
		if json.Unmarshal(ev.Params, &l) == nil && l.LoaderID == p.loaderID {
			switch l.Name {
			case "load":
				p.loaded = true
			case "networkIdle":
				p.idle = true
			}
		}
	}
}

// capture takes a WebP of the viewport.
func (p *page) capture(ctx context.Context, quality int) ([]byte, error) {
	var r struct {
		Data []byte `json:"data"`
	}
	if err := p.c.call(ctx, "Page.captureScreenshot", map[string]any{"format": "webp", "quality": quality, "fromSurface": true}, &r); err != nil {
		return nil, err
	}
	return r.Data, nil
}

// info reads the page's title and URL from its target info.
func (p *page) info(ctx context.Context) (title, url string) {
	var r struct {
		TargetInfo struct {
			Title string `json:"title"`
			URL   string `json:"url"`
		} `json:"targetInfo"`
	}
	if p.c.call(ctx, "Target.getTargetInfo", map[string]string{"targetId": p.target}, &r) != nil {
		return "", ""
	}
	return r.TargetInfo.Title, r.TargetInfo.URL
}

func (p *page) rescale(ctx context.Context, width, height, scale int) error {
	return p.c.call(ctx, "Emulation.setDeviceMetricsOverride", map[string]any{"width": width, "height": height, "deviceScaleFactor": scale, "mobile": false}, nil)
}
