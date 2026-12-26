// Package screenshot takes site preview pictures (the "screenshot" task,
// D166, docs/03 §13.10, docs/09 R63): a headless browser in a throwaway
// container on lr-system-browser, whose only way out is the capture proxy
// on that network's gateway.
package screenshot

import (
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"log/slog"
	"net/netip"
	"net/url"
	"os"
	"runtime"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/moby/moby/api/types/container"

	"github.com/vantezzen/launchroom/daemon/internal/browser"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Thresholds of the load check (R63).
const (
	minMemTotalMB     = 1536
	minMemAvailableMB = 768
	minFreeDiskMB     = 2048
	loadBudget        = 30 * time.Second
	devtoolsWait      = 15 * time.Second
	loadWait          = 15 * time.Second
)

// Docker is what a capture needs from the Docker layer.
type Docker interface {
	ListNetworks(ctx context.Context) ([]docker.Network, error)
	CreateNetwork(ctx context.Context, n docker.NetworkCreate) (string, error)
	ListContainers(ctx context.Context, labels map[string]string) ([]docker.Container, error)
	InspectContainer(ctx context.Context, id string) (docker.Container, error)
	CreateContainer(ctx context.Context, cc *docker.ContainerCreate) (string, error)
	StartContainer(ctx context.Context, id string) error
	RemoveContainer(ctx context.Context, id string) error
	ImagePresent(ctx context.Context, ref string) (bool, error)
	PullImage(ctx context.Context, ref string) error
}

// Options configures the handler.
type Options struct {
	ServerID string
	Docker   Docker
	Policy   func() policy.Config
	// Subnet is lr-system-browser's subnet (LR_BROWSER_SUBNET).
	Subnet netip.Prefix
	Proxy  *Proxy
	// AllowLocal is LR_BROWSER_ALLOW_LOCAL (dev): the dev flag that accepts
	// any certificate.
	AllowLocal bool
	// ProcRoot is /proc (memory and load); FreeDisk Docker's free disk.
	ProcRoot string
	FreeDisk func(ctx context.Context) (state.FilesystemUsage, bool)
	Log      *slog.Logger
	Now      func() time.Time
}

// Handler runs screenshot tasks, one at a time.
func Handler(o Options) tasks.Handler {
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.ProcRoot == "" {
		o.ProcRoot = "/proc"
	}
	slot := make(chan struct{}, 1)
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.ScreenshotSpec)
		if !ok {
			return state.TaskResults{}, errors.New("screenshot handler got another spec")
		}
		select {
		case slot <- struct{}{}:
		case <-ctx.Done():
			return state.TaskResults{}, ctx.Err()
		}
		defer func() { <-slot }()
		res, err := Capture(ctx, o, spec)
		if err != nil {
			return state.TaskResults{}, err
		}
		return state.TaskResults{Screenshot: res}, nil
	}
}

// Capture takes one picture. Errors are for launchroomd's own failures
// (Docker, the network); a page that fails is a result.
func Capture(ctx context.Context, o Options, spec *state.ScreenshotSpec) (*state.ScreenshotResult, error) {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.ProcRoot == "" {
		o.ProcRoot = "/proc"
	}
	start := o.Now()
	res := func(outcome state.ScreenshotOutcome, reason state.ScreenshotReason) *state.ScreenshotResult {
		return &state.ScreenshotResult{Outcome: outcome, Reason: reason, CapturedAt: o.Now().UTC(), DurationMs: o.Now().Sub(start).Milliseconds()}
	}
	host, err := spec.Host()
	if err != nil {
		return nil, fmt.Errorf("screenshot: %w", err)
	}
	if o.Policy != nil {
		if err := policy.CheckSystemImage(names.SystemBrowser, spec.Image, o.Policy()); err != nil {
			return nil, fmt.Errorf("screenshot: %w", err)
		}
	}
	if r := o.loadCheck(ctx); r != "" {
		o.Log.Info("site preview skipped", "reason", string(r))
		return res(state.ScreenshotSkipped, r), nil
	}
	o.sweep(ctx)
	if err := ensureNetwork(ctx, o.Docker, o.ServerID, o.Subnet); err != nil {
		return nil, err
	}
	ref := string(spec.Image)
	if present, err := o.Docker.ImagePresent(ctx, ref); err != nil || !present {
		if err := o.Docker.PullImage(ctx, ref); err != nil {
			return nil, fmt.Errorf("screenshot: pulling the browser image: %w", err)
		}
	}
	name := names.BrowserContainer()
	labels := docker.ManagedLabels(o.ServerID)
	labels[names.LabelHelper] = names.HelperBrowser
	cc := &docker.ContainerCreate{
		Name: name,
		Config: &container.Config{
			Image: ref, Labels: labels, User: browser.User,
			Entrypoint: browser.Entrypoint, Cmd: browser.Args(browser.Gateway(o.Subnet), o.AllowLocal),
		},
		HostConfig: browser.HostConfig(names.BrowserNetwork),
	}
	id, err := o.Docker.CreateContainer(ctx, cc)
	if err != nil {
		return nil, fmt.Errorf("screenshot: creating the browser: %w", err)
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		if err := o.Docker.RemoveContainer(rctx, id); err != nil {
			o.Log.Warn("removing the site preview browser failed", "container", name, "err", err)
		}
	}()
	if err := o.Docker.StartContainer(ctx, id); err != nil {
		return nil, fmt.Errorf("screenshot: starting the browser: %w", err)
	}
	c, err := o.Docker.InspectContainer(ctx, id)
	if err != nil {
		return nil, fmt.Errorf("screenshot: inspecting the browser: %w", err)
	}
	ip := c.Networks[names.BrowserNetwork]
	if !ip.IsValid() {
		return nil, errors.New("screenshot: the browser has no address on its network")
	}
	sess, err := o.Proxy.Open(ctx, ip)
	if err != nil {
		return nil, err
	}
	defer sess.Close()

	cctx, cancel := context.WithTimeout(ctx, loadBudget+devtoolsWait)
	defer cancel()
	devtools := netip.AddrPortFrom(ip, browser.DevToolsPort)
	wctx, wcancel := context.WithTimeout(cctx, devtoolsWait)
	target, err := pageTarget(wctx, devtools)
	wcancel()
	if err != nil {
		o.Log.Warn("site preview browser didn't start", "err", err)
		return res(state.ScreenshotFailed, state.ScreenshotBrowser), nil
	}
	conn, err := dialCDP(cctx, devtools, target)
	if err != nil {
		o.Log.Warn("site preview DevTools connection failed", "err", err)
		return res(state.ScreenshotFailed, state.ScreenshotBrowser), nil
	}
	defer conn.close()
	vp := spec.Viewport
	p := &page{c: conn, target: target}
	if err := p.setup(cctx, vp.Width, vp.Height, vp.Scale); err != nil {
		o.Log.Warn("site preview setup failed", "err", err)
		return res(state.ScreenshotFailed, state.ScreenshotBrowser), nil
	}
	navStart := o.Now()
	errText, err := p.navigate(cctx, spec.URL)
	if err != nil {
		return res(state.ScreenshotFailed, state.ScreenshotTimeout), nil
	}
	if errText != "" {
		r := navReason(errText, sess.Failure(string(host)))
		o.Log.Info("site preview page failed", "error", state.Shorten(errText, 80))
		return res(state.ScreenshotFailed, r), nil
	}
	p.wait(cctx, navStart.Add(loadWait), navStart.Add(loadWait+time.Duration(spec.WaitMs)*time.Millisecond))
	if !p.loaded && p.status == 0 {
		return res(state.ScreenshotFailed, state.ScreenshotTimeout), nil
	}
	if p.status >= 400 {
		r := res(state.ScreenshotFailed, state.ScreenshotHTTPStatus)
		r.Status = min(p.status, 599)
		return r, nil
	}
	img, w, h, err := p.fit(cctx, vp)
	if err != nil {
		o.Log.Warn("site preview capture failed", "err", err)
		return res(state.ScreenshotFailed, state.ScreenshotBrowser), nil
	}
	title, final := p.info(cctx)
	r := res(state.ScreenshotCaptured, "")
	r.Image, r.Width, r.Height = state.WebPImage(base64.StdEncoding.EncodeToString(img)), w, h
	r.Title = cleanTitle(title)
	r.FinalURL = cleanURL(final)
	o.Log.Info("site preview captured", "bytes", len(img), "ms", r.DurationMs)
	return r, nil
}

// fit captures at falling quality until the picture fits, then at scale 1.
func (p *page) fit(ctx context.Context, vp state.ScreenshotViewport) ([]byte, int, int, error) {
	scale := vp.Scale
	for _, q := range []int{80, 65, 50, 50} {
		img, err := p.capture(ctx, q)
		if err != nil {
			return nil, 0, 0, err
		}
		if len(img) <= state.MaxScreenshotBytes && len(img) >= 20 && string(img[:4]) == "RIFF" && string(img[8:12]) == "WEBP" {
			return img, vp.Width * scale, vp.Height * scale, nil
		}
		if q == 50 && scale > 1 {
			scale = 1
			if err := p.rescale(ctx, vp.Width, vp.Height, 1); err != nil {
				return nil, 0, 0, err
			}
		}
	}
	return nil, 0, 0, errors.New("the picture stays too large")
}

// navReason maps Chrome's navigation error and the proxy's own reason.
func navReason(errText string, proxy state.ScreenshotReason) state.ScreenshotReason {
	switch {
	case proxy != "":
		return proxy
	case strings.Contains(errText, "CERT") || strings.Contains(errText, "SSL"):
		return state.ScreenshotTLS
	case strings.Contains(errText, "TIMED_OUT"):
		return state.ScreenshotTimeout
	default:
		return state.ScreenshotUnreachable
	}
}

// loadCheck skips small, busy and full servers.
func (o Options) loadCheck(ctx context.Context) state.ScreenshotReason {
	if m, ok := hostinfo.ReadMemInfo(o.ProcRoot); ok {
		if m.TotalMB < minMemTotalMB {
			return state.ScreenshotSmall
		}
		if m.AvailableMB < minMemAvailableMB {
			return state.ScreenshotBusy
		}
	}
	if b, err := os.ReadFile(o.ProcRoot + "/loadavg"); err == nil {
		if f := strings.Fields(string(b)); len(f) > 0 {
			if l, err := strconv.ParseFloat(f[0], 64); err == nil && l > float64(runtime.NumCPU()) {
				return state.ScreenshotBusy
			}
		}
	}
	if o.FreeDisk != nil {
		if fs, ok := o.FreeDisk(ctx); ok && fs.FreeMB < minFreeDiskMB {
			return state.ScreenshotDisk
		}
	}
	return ""
}

// sweep removes browsers an earlier capture left behind (a crash).
func (o Options) sweep(ctx context.Context) {
	cs, err := o.Docker.ListContainers(ctx, map[string]string{names.LabelManaged: "true", names.LabelHelper: names.HelperBrowser})
	if err != nil {
		return
	}
	for _, c := range cs {
		if names.ReBrowser.MatchString(c.Name) {
			_ = o.Docker.RemoveContainer(ctx, c.ID)
		}
	}
}

// ensureNetwork creates lr-system-browser when it is missing; the firewall
// gives its bridge the browser chain before the container joins it.
func ensureNetwork(ctx context.Context, d Docker, serverID string, subnet netip.Prefix) error {
	ns, err := d.ListNetworks(ctx)
	if err != nil {
		return err
	}
	for _, n := range ns {
		if n.Name != names.BrowserNetwork {
			continue
		}
		if len(n.Subnets) == 1 && n.Subnets[0] == subnet {
			return nil
		}
		return fmt.Errorf("screenshot: network %s exists with subnet %v, want %s (remove it or change LR_BROWSER_SUBNET)", names.BrowserNetwork, n.Subnets, subnet)
	}
	labels := docker.ManagedLabels(serverID)
	labels[names.LabelNetwork] = "system-browser"
	// A system network: the reconciler leaves it alone (it removes managed
	// networks without this label that no workload wants).
	labels[names.LabelSystem] = names.SystemBrowser
	_, err = d.CreateNetwork(ctx, docker.NetworkCreate{Name: names.BrowserNetwork, Subnet: subnet, Labels: labels})
	return err
}

// cleanTitle keeps 200 characters of plain text.
func cleanTitle(s string) string {
	if !utf8.ValidString(s) {
		s = strings.ToValidUTF8(s, "")
	}
	s = strings.Join(strings.FieldsFunc(s, func(r rune) bool { return unicode.IsSpace(r) || unicode.IsControl(r) }), " ")
	if r := []rune(s); len(r) > 200 {
		s = string(r[:200])
	}
	return s
}

// cleanURL keeps an http(s) URL without user info of at most 2048 bytes.
func cleanURL(s string) string {
	u, err := url.Parse(s)
	if err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" || u.User != nil || len(s) > 2048 {
		return ""
	}
	for _, r := range s {
		if r < 0x20 || r == 0x7f {
			return ""
		}
	}
	return s
}
