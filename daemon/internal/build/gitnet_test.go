package build

import (
	"context"
	"encoding/base64"
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

func TestGitAddressRules(t *testing.T) {
	lan := []netip.Prefix{netip.MustParsePrefix("192.168.10.0/24")}
	local := func() []netip.Addr { return []netip.Addr{netip.MustParseAddr("203.0.113.7")} }
	cases := []struct {
		addr    string
		rules   gitAddrRules
		allowed bool
	}{
		{"140.82.112.3", gitAddrRules{}, true},
		{"2606:50c0:8000::153", gitAddrRules{}, true},
		{"127.0.0.1", gitAddrRules{}, false},
		{"::1", gitAddrRules{}, false},
		{"10.0.0.5", gitAddrRules{}, false},
		{"192.168.10.4", gitAddrRules{}, false},
		{"fd12::1", gitAddrRules{}, false},
		{"0.0.0.0", gitAddrRules{}, false},
		{"198.18.0.1", gitAddrRules{}, false},
		{"::ffff:127.0.0.1", gitAddrRules{}, false},
		// The host's own public address.
		{"203.0.113.7", gitAddrRules{localAddrs: local}, false},
		// Metadata and mesh: never, whatever allows private networks.
		{"169.254.169.254", gitAddrRules{privateNetwork: true}, false},
		{"fd00:ec2::254", gitAddrRules{privateNetwork: true}, false},
		{"100.64.0.3", gitAddrRules{privateNetwork: true, allowPrivate: []netip.Prefix{netip.MustParsePrefix("100.64.0.0/10")}}, false},
		{"fd7a:115c:a1e0::3", gitAddrRules{privateNetwork: true}, false},
		// LR_FIREWALL_ALLOW_PRIVATE opens its ranges only.
		{"192.168.10.4", gitAddrRules{allowPrivate: lan}, true},
		{"192.168.11.4", gitAddrRules{allowPrivate: lan}, false},
		// A connection an instance owner allowed on a private network.
		{"10.0.0.5", gitAddrRules{privateNetwork: true}, true},
		{"127.0.0.1", gitAddrRules{privateNetwork: true}, true},
	}
	for _, c := range cases {
		r := c.rules
		if r.localAddrs == nil {
			r.localAddrs = func() []netip.Addr { return nil }
		}
		if got := r.allowed(netip.MustParseAddr(c.addr), ""); got != c.allowed {
			t.Errorf("%s with %+v: allowed = %v, want %v", c.addr, c.rules, got, c.allowed)
		}
	}
}

// A git server launchroom runs on this very server is reached through the
// public ingress, and through nothing else on the host.
func TestGitOwnPublicAddress(t *testing.T) {
	r := gitAddrRules{localAddrs: func() []netip.Addr {
		return []netip.Addr{netip.MustParseAddr("203.0.113.7"), netip.MustParseAddr("10.0.0.5"), netip.MustParseAddr("127.0.0.1")}
	}}
	for _, c := range []struct {
		addr, port string
		want       bool
	}{
		{"203.0.113.7", "443", true}, {"203.0.113.7", "80", true}, {"::ffff:203.0.113.7", "443", true},
		{"203.0.113.7", "5000", false}, {"203.0.113.7", "8443", false}, {"203.0.113.7", "", false},
		{"10.0.0.5", "443", false}, {"127.0.0.1", "443", false}, {"169.254.169.254", "80", false}, {"100.64.0.3", "443", false},
	} {
		if got := r.allowed(netip.MustParseAddr(c.addr), c.port); got != c.want {
			t.Errorf("%s port %q: allowed = %v, want %v", c.addr, c.port, got, c.want)
		}
	}
}

func TestGitDialPinsTheCheckedAddress(t *testing.T) {
	var dialled []string
	r := gitAddrRules{
		localAddrs: func() []netip.Addr { return nil },
		// A rebinding answer: one public address, one loopback.
		resolve: func(context.Context, string) ([]netip.Addr, error) {
			return []netip.Addr{netip.MustParseAddr("127.0.0.1"), netip.MustParseAddr("140.82.112.3")}, nil
		},
		dial: func(_ context.Context, _, addr string) (net.Conn, error) {
			dialled = append(dialled, addr)
			return nil, errors.New("no network in tests")
		},
	}
	_, _ = r.dialChecked(t.Context(), "git.example.com", "443")
	if len(dialled) != 1 || dialled[0] != "140.82.112.3:443" {
		t.Fatalf("dialled %v, want only the public address", dialled)
	}

	r.resolve = func(context.Context, string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr("10.1.2.3")}, nil
	}
	dialled = nil
	if _, err := r.dialChecked(t.Context(), "git.example.com", "443"); !isGitAddress(err) || len(dialled) != 0 {
		t.Fatalf("private answer: err = %v, dialled %v", err, dialled)
	}
	// Daemon-local insecure hosts (dev fixtures) are the operator's.
	r.exempt = []string{"git.example.com"}
	if _, _ = r.dialChecked(t.Context(), "Git.Example.com", "443"); len(dialled) != 1 {
		t.Fatalf("exempt host not dialled: %v", dialled)
	}
}

func TestGitRedirectsStayOnTheOrigin(t *testing.T) {
	req := func(raw string) *http.Request {
		u, err := url.Parse(raw)
		if err != nil {
			t.Fatal(err)
		}
		return &http.Request{URL: u}
	}
	first := req("https://git.example.com/acme/app.git/info/refs?service=git-upload-pack")
	for raw, ok := range map[string]bool{
		"https://git.example.com/acme/app-renamed.git/info/refs": true,
		"https://git.example.com:443/acme/app.git/info/refs":     true,
		"https://internal.example.com/acme/app.git/info/refs":    false,
		"https://git.example.com:8443/acme/app.git/info/refs":    false,
		"http://git.example.com/acme/app.git/info/refs":          false,
		"https://169.254.169.254/latest/meta-data/info/refs":     false,
	} {
		err := sameOriginRedirect(req(raw), []*http.Request{first})
		if (err == nil) != ok {
			t.Errorf("redirect to %s: err = %v, want allowed %v", raw, err, ok)
		}
	}
}

func TestCloneRefusesPrivateRemotes(t *testing.T) {
	var hits atomic.Int32
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		hits.Add(1)
		http.NotFound(w, nil)
	}))
	defer srv.Close()
	sha := state.GitSHA("4015b57a143aec5156fd1444a017a32137a3fd0f")

	err := clone(t.Context(), t.TempDir(), cloneOptions{Repo: state.RepoSpec{Provider: state.GitGeneric, CloneURL: state.GitURL(srv.URL + "/app.git"), SHA: sha}})
	if !isGitAddress(err) || hits.Load() != 0 {
		t.Fatalf("https to loopback: err = %v, hits %d", err, hits.Load())
	}

	// Allowed by LR_FIREWALL_ALLOW_PRIVATE: the server is reached (and its
	// test certificate refused, which is not an address error).
	err = clone(t.Context(), t.TempDir(), cloneOptions{
		Repo:         state.RepoSpec{Provider: state.GitGeneric, CloneURL: state.GitURL(srv.URL + "/app.git"), SHA: sha},
		AllowPrivate: []netip.Prefix{netip.MustParsePrefix("127.0.0.0/8")},
	})
	if err == nil || isGitAddress(err) {
		t.Fatalf("allowed loopback: err = %v", err)
	}

	// ssh: refused before anything is dialled.
	_, seed := newEd25519Signer(t)
	host, _ := newEd25519Signer(t)
	err = clone(t.Context(), t.TempDir(), cloneOptions{
		Repo:   state.RepoSpec{Provider: state.GitGeneric, CloneURL: "ssh://git@127.0.0.1:1/srv/app.git", SHA: sha, KnownHosts: []state.HostKey{hostKeyPin(t, host)}},
		SSHKey: secret.Secret(base64.StdEncoding.EncodeToString(seed)),
	})
	if !isGitAddress(err) {
		t.Fatalf("ssh to loopback: err = %v", err)
	}
	if !strings.Contains(err.Error(), "LR_FIREWALL_ALLOW_PRIVATE") {
		t.Fatalf("message names no way out: %v", err)
	}
}

func TestSSHTargetIsTheCheckedAddress(t *testing.T) {
	r := gitAddrRules{
		localAddrs: func() []netip.Addr { return nil },
		resolve: func(context.Context, string) ([]netip.Addr, error) {
			return []netip.Addr{netip.MustParseAddr("140.82.112.4")}, nil
		},
	}
	u, _ := url.Parse("ssh://deploy@git.example.com:2222/srv/app.git")
	got, err := r.sshTarget(t.Context(), u)
	if err != nil || got.String() != "ssh://deploy@140.82.112.4:2222/srv/app.git" {
		t.Fatalf("target = %v, %v", got, err)
	}
	u, _ = url.Parse("ssh://git@[::1]/~/app.git")
	r.privateNetwork = true
	got, err = r.sshTarget(t.Context(), u)
	if err != nil || remoteURL(got) != "git@[::1]:~/app.git" {
		t.Fatalf("v6 target = %v (%s), %v", got, remoteURL(got), err)
	}
}
