// Package browser describes the site preview browser container (D166,
// docs/09 R63): its process, user, limits and the one network it joins. The
// screenshot task builds containers from it and dockerd-guard checks create
// requests against it, so both sides agree on every flag.
package browser

import (
	"net/netip"
	"slices"

	"github.com/moby/moby/api/types/container"
)

// Fixed parts of the browser container.
const (
	// User is nobody; the image's own user is never used.
	User = "65534:65534"
	// DevToolsPort is where the browser answers DevTools on its own address.
	DevToolsPort = 9222
	// ProxyPort is launchroomd's capture proxy on the network's gateway.
	ProxyPort = 15434
	// Tmp is the one writable path (the profile); TmpfsOptions its mount.
	Tmp          = "/tmp"
	TmpfsOptions = "rw,noexec,nosuid,nodev,size=256m"
	// MemoryBytes, NanoCPUs, Pids, CPUShares and OOMScore bound the browser
	// like a build (D59): it loses every contest for the host.
	MemoryBytes = 1 << 30
	NanoCPUs    = 1_000_000_000
	Pids        = 512
	CPUShares   = 256
	OOMScore    = 1000
	// IgnoreCertificates is the dev-only flag (LR_BROWSER_ALLOW_LOCAL);
	// dockerd-guard never accepts it.
	IgnoreCertificates = "--ignore-certificate-errors"
)

// Entrypoint is the image's own start script: headless-shell listens for
// DevTools only on 127.0.0.1 (it ignores --remote-debugging-address), so
// run.sh starts it on 127.0.0.1:9223 and forwards DevToolsPort on the
// container's address to it with socat. It appends these Args.
var Entrypoint = []string{"/headless-shell/run.sh"}

// Gateway is the capture proxy's address on subnet: its first host.
func Gateway(subnet netip.Prefix) netip.AddrPort {
	return netip.AddrPortFrom(subnet.Masked().Addr().Next(), ProxyPort)
}

// Args are the browser's flags: headless, no Chrome sandbox (the container
// is the sandbox), a fresh profile in /tmp, every request through the proxy
// (loopback included), no QUIC or UDP for WebRTC, no background traffic.
func Args(proxy netip.AddrPort, allowLocal bool) []string {
	args := []string{
		"--headless",
		"--no-sandbox",
		"--disable-gpu",
		"--disable-dev-shm-usage",
		"--no-first-run",
		"--no-default-browser-check",
		"--disable-extensions",
		"--disable-background-networking",
		"--disable-component-update",
		"--disable-domain-reliability",
		"--disable-sync",
		"--disable-breakpad",
		"--disable-quic",
		"--mute-audio",
		"--hide-scrollbars",
		"--force-webrtc-ip-handling-policy=disable_non_proxied_udp",
		"--user-data-dir=/tmp/profile",
		"--proxy-server=http://" + proxy.String(),
		"--proxy-bypass-list=<-loopback>",
		"--window-size=1440,900",
	}
	if allowLocal {
		args = append(args, IgnoreCertificates)
	}
	return args
}

// HostConfig is the browser's host config on network.
func HostConfig(network string) *container.HostConfig {
	pids := int64(Pids)
	init := true
	return &container.HostConfig{
		NetworkMode:    container.NetworkMode(network),
		RestartPolicy:  container.RestartPolicy{Name: container.RestartPolicyDisabled},
		CapDrop:        []string{"ALL"},
		SecurityOpt:    []string{"no-new-privileges:true"},
		Init:           &init,
		ReadonlyRootfs: true,
		Tmpfs:          map[string]string{Tmp: TmpfsOptions},
		OomScoreAdj:    OOMScore,
		LogConfig:      container.LogConfig{Type: "json-file", Config: map[string]string{"max-size": "10m", "max-file": "3"}},
		Resources: container.Resources{
			Memory: MemoryBytes, MemorySwap: MemoryBytes, NanoCPUs: NanoCPUs, CPUShares: CPUShares, PidsLimit: &pids,
		},
	}
}

// SameArgs reports whether got are the browser's flags for proxy (never
// with the dev flag).
func SameArgs(got []string, proxy netip.AddrPort) bool {
	return slices.Equal(got, Args(proxy, false))
}
