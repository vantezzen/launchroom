package guard

import (
	"encoding/json"
	"net/http"
	"net/netip"
	"strings"
	"testing"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"
	"github.com/moby/moby/api/types/network"

	"github.com/vantezzen/launchroom/daemon/internal/browser"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
)

func browserRequest() container.CreateRequest {
	labels := managed()
	labels[names.LabelHelper] = names.HelperBrowser
	return container.CreateRequest{
		Config: &container.Config{
			Image: "docker.io/chromedp/headless-shell@" + policy.BrowserImageDigest, Labels: labels, User: browser.User,
			Entrypoint: browser.Entrypoint, Cmd: browser.Args(browser.Gateway(netip.MustParsePrefix("10.232.3.0/24")), false),
		},
		HostConfig: browser.HostConfig(names.BrowserNetwork),
	}
}

// TestBrowserContainer (D166, docs/09 R63): the site preview browser runs
// the pinned image with launchroomd's exact flags, as nobody, only on the
// browser network, without capabilities, mounts or ports; it is never
// exec'd into or written to.
func TestBrowserContainer(t *testing.T) {
	const name = "lr-brw-0123456789ab"
	h := newHarness(t)
	h.fake.addNetwork(names.BrowserNetwork, managed())
	h.fake.networks[names.BrowserNetwork]["IPAM"] = map[string]any{"Config": []map[string]any{{"Subnet": "10.232.3.0/24"}}}
	check := func(n string, req container.CreateRequest) error {
		raw, err := json.Marshal(req)
		if err != nil {
			t.Fatal(err)
		}
		return h.srv.CheckCreate(t.Context(), n, raw)
	}
	if err := check(name, browserRequest()); err != nil {
		t.Fatalf("browser refused: %v", err)
	}
	mut := func(f func(*container.CreateRequest)) container.CreateRequest {
		r := browserRequest()
		f(&r)
		return r
	}
	for what, req := range map[string]container.CreateRequest{
		"other image": mut(func(r *container.CreateRequest) { r.Image = "docker.io/chromedp/headless-shell@" + testDigest }),
		"dev flag":    mut(func(r *container.CreateRequest) { r.Cmd = append(r.Cmd, browser.IgnoreCertificates) }),
		"other proxy": mut(func(r *container.CreateRequest) {
			r.Cmd = browser.Args(netip.MustParseAddrPort("10.0.0.1:3128"), false)
		}),
		"extra flag":   mut(func(r *container.CreateRequest) { r.Cmd = append(r.Cmd, "--remote-allow-origins=*") }),
		"entrypoint":   mut(func(r *container.CreateRequest) { r.Entrypoint = []string{"/bin/sh"} }),
		"root":         mut(func(r *container.CreateRequest) { r.User = "" }),
		"env":          mut(func(r *container.CreateRequest) { r.Env = []string{"A=b"} }),
		"env network":  mut(func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "lr-e_abc" }),
		"host network": mut(func(r *container.CreateRequest) { r.HostConfig.NetworkMode = "host" }),
		"second network": mut(func(r *container.CreateRequest) {
			r.NetworkingConfig = &network.NetworkingConfig{EndpointsConfig: map[string]*network.EndpointSettings{"lr-e_abc": {}}}
		}),
		"mount": mut(func(r *container.CreateRequest) {
			r.HostConfig.Mounts = []mount.Mount{{Type: mount.TypeVolume, Source: "lr-v_x", Target: "/data"}}
		}),
		"cap add":     mut(func(r *container.CreateRequest) { r.HostConfig.CapAdd = []string{"SYS_ADMIN"} }),
		"writable":    mut(func(r *container.CreateRequest) { r.HostConfig.ReadonlyRootfs = false }),
		"tmpfs exec":  mut(func(r *container.CreateRequest) { r.HostConfig.Tmpfs = map[string]string{"/tmp": "rw,size=256m"} }),
		"swap":        mut(func(r *container.CreateRequest) { r.HostConfig.MemorySwap = -1 }),
		"more memory": mut(func(r *container.CreateRequest) { r.HostConfig.Memory, r.HostConfig.MemorySwap = 8<<30, 8<<30 }),
		"privileged":  mut(func(r *container.CreateRequest) { r.HostConfig.Privileged = true }),
		"oom":         mut(func(r *container.CreateRequest) { r.HostConfig.OomScoreAdj = -500 }),
		"restart":     mut(func(r *container.CreateRequest) { r.HostConfig.RestartPolicy = container.RestartPolicy{Name: "always"} }),
	} {
		if err := check(name, req); err == nil {
			t.Errorf("%s: passed", what)
		}
	}
	if err := check("lr-stat-0123456789ab", browserRequest()); err == nil {
		t.Error("browser under another name passed")
	}
	// No other container joins the browser network.
	wl := workload()
	wl.HostConfig.NetworkMode = names.BrowserNetwork
	raw, _ := json.Marshal(wl)
	if err := h.srv.CheckCreate(t.Context(), "lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8", raw); err == nil {
		t.Fatal("a workload on the browser network passed")
	}

	labels := managed()
	labels[names.LabelHelper] = names.HelperBrowser
	h.fake.addContainer(strings.Repeat("5", 64), name, labels)
	ok(t, h.do(http.MethodPost, "/v1.52/containers/"+name+"/start", nil))
	refused(t, h.do(http.MethodPut, "/v1.52/containers/"+name+"/archive?path=/tmp", tarOf(t, "x").Bytes()), "no uploads")
	refused(t, h.do(http.MethodPost, "/v1.52/containers/"+name+"/exec", map[string]any{"Cmd": []string{"ls"}}), "no exec")
}
