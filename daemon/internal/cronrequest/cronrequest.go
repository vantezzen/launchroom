// Package cronrequest sends the HTTP request of a "Request a path" cron
// (D139): one typed request to a workload's private address on this server,
// never through the edge, never to another host, never through a proxy and
// without following redirects. It returns how the request went; the body
// is reduced to a short snippet and neither it nor the header values are
// ever logged.
package cronrequest

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"syscall"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// UserAgent identifies launchroom's cron requests.
const UserAgent = "launchroom-cron/1"

// maxRead bounds how much of an answer is read for the snippet.
const maxRead = 4096

// Request is one cron request.
type Request struct {
	// Addr is the target container's private address and port on this server.
	Addr   netip.AddrPort
	Method state.CronRequestMethod
	Path   state.HTTPPath
	// Host is sent as the Host header ("" = the address).
	Host    state.Hostname
	Headers map[string]secret.Secret
	// Timeout bounds the whole request (connect, answer, body).
	Timeout time.Duration
}

// Result is how a request went.
type Result struct {
	state.CronRequestOutcome
	// TimedOut: no full answer within Timeout.
	TimedOut bool
}

var transport = &http.Transport{
	Proxy:                  nil, // never through a proxy
	DisableKeepAlives:      true,
	DialContext:            (&net.Dialer{Timeout: 5 * time.Second}).DialContext,
	MaxResponseHeaderBytes: 64 << 10,
	DisableCompression:     true,
}

var client = &http.Client{
	Transport:     transport,
	CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
}

// URL is the request URL: http, the address as host, the spec's path and
// query. The path never changes the host.
func URL(addr netip.AddrPort, path state.HTTPPath) (*url.URL, error) {
	if !addr.IsValid() {
		return nil, errors.New("no address")
	}
	if err := path.Validate(); err != nil || len(path) > 1 && path[1] == '/' {
		return nil, errors.New("the path isn't a valid request path")
	}
	ref, err := url.ParseRequestURI(string(path))
	if err != nil || ref.Host != "" || ref.Scheme != "" {
		return nil, errors.New("the path isn't a valid request path")
	}
	return &url.URL{Scheme: "http", Host: addr.String(), Path: ref.Path, RawPath: ref.RawPath, RawQuery: ref.RawQuery}, nil
}

// Do sends the request and reports how it went. It never returns an error:
// a request that could not be sent is an outcome with Error set.
func Do(ctx context.Context, r Request) Result {
	start := time.Now()
	timeout := r.Timeout
	if timeout <= 0 {
		timeout = state.DefaultCronRequestTimeout
	}
	done := func(res Result) Result {
		res.DurationMs = time.Since(start).Milliseconds()
		res.Error = state.Clip(res.Error, state.MaxCronRequestError)
		return res
	}
	u, err := URL(r.Addr, r.Path)
	if err != nil {
		return done(Result{CronRequestOutcome: state.CronRequestOutcome{Error: err.Error()}})
	}
	method := http.MethodGet
	if r.Method == state.CronRequestPost {
		method = http.MethodPost
	}
	rctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	req, err := http.NewRequestWithContext(rctx, method, u.String(), http.NoBody)
	if err != nil {
		return done(Result{CronRequestOutcome: state.CronRequestOutcome{Error: "the request couldn't be built"}})
	}
	req.URL = u // exactly the built URL
	for name, v := range r.Headers {
		req.Header.Set(name, v.Reveal())
	}
	req.Header.Set("User-Agent", UserAgent)
	if method == http.MethodPost {
		req.ContentLength = 0
		req.Header.Set("Content-Length", "0")
	}
	if r.Host != "" {
		req.Host = string(r.Host)
		req.Header.Set("X-Forwarded-Proto", "https")
		req.Header.Set("X-Forwarded-Host", string(r.Host))
	}
	resp, err := client.Do(req)
	if err != nil {
		return done(failed(ctx, rctx, err, timeout))
	}
	raw, readErr := io.ReadAll(io.LimitReader(resp.Body, maxRead))
	_ = resp.Body.Close()
	res := Result{CronRequestOutcome: state.CronRequestOutcome{Status: resp.StatusCode, Body: health.Snippet(raw, resp.Header.Get("Content-Type"))}}
	if readErr != nil && rctx.Err() != nil && ctx.Err() == nil {
		res.TimedOut = true
		res.Error = fmt.Sprintf("no full answer within %s", timeout)
	}
	return done(res)
}

// failed describes a request that got no answer, without values.
func failed(parent, rctx context.Context, err error, timeout time.Duration) Result {
	switch {
	case parent.Err() != nil:
		return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "launchroom stopped before the answer"}}
	case errors.Is(rctx.Err(), context.DeadlineExceeded):
		return Result{TimedOut: true, CronRequestOutcome: state.CronRequestOutcome{Error: fmt.Sprintf("no answer within %s", timeout)}}
	case errors.Is(err, syscall.ECONNREFUSED):
		return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "connection refused"}}
	case errors.Is(err, syscall.ECONNRESET), errors.Is(err, io.EOF), errors.Is(err, io.ErrUnexpectedEOF):
		return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "the app closed the connection without an answer"}}
	case errors.Is(err, syscall.EHOSTUNREACH), errors.Is(err, syscall.ENETUNREACH):
		return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "the app's address can't be reached"}}
	}
	var ne net.Error
	if errors.As(err, &ne) && ne.Timeout() {
		return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "the app didn't accept the connection in time"}}
	}
	return Result{CronRequestOutcome: state.CronRequestOutcome{Error: "the request failed"}}
}
