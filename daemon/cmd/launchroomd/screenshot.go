package main

import (
	"net/netip"

	"github.com/vantezzen/launchroom/daemon/internal/browser"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/screenshot"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Site previews (D166, docs/03 §13.10): the screenshot task.

// screenshotFeatures announces the task where the browser network can be
// confined: rootful Linux with launchroom's firewall enforced.
func (rt *daemonRuntime) screenshotFeatures() []state.DaemonFeature {
	if rt.firewall == nil || !rt.firewall.Enforced() || !rt.accessPublishable() {
		return nil
	}
	if _, ok := rt.docker.(screenshot.Docker); !ok {
		return nil
	}
	return []state.DaemonFeature{state.FeatureScreenshot}
}

func (rt *daemonRuntime) addScreenshotHandler(h map[state.TaskType]tasks.Handler) {
	d, ok := rt.docker.(screenshot.Docker)
	if !ok {
		return
	}
	o := screenshot.Options{
		ServerID: string(rt.serverID), Docker: d, Subnet: rt.cfg.BrowserSubnet, AllowLocal: rt.cfg.BrowserAllowLocal,
		Policy: func() policy.Config { return rt.policy },
		Proxy: &screenshot.Proxy{
			Listen: browser.Gateway(rt.cfg.BrowserSubnet), AllowPrivate: rt.cfg.FirewallAllowPrivate,
			AllowLocal: rt.cfg.BrowserAllowLocal, Never: []netip.Prefix{rt.cfg.BrowserSubnet},
			Log: rt.log.With("component", "screenshot-proxy"),
		},
		Log: rt.log.With("component", "screenshot"), Now: rt.now,
	}
	if host, ok := rt.docker.(docker.HostOps); ok {
		o.FreeDisk = hostinfo.DockerDisk(host, rt.cfg.DataDir)
	}
	h[state.TaskScreenshot] = screenshot.Handler(o)
}
