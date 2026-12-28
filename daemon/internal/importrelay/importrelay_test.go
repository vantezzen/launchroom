package importrelay

import (
	"bufio"
	"context"
	"errors"
	"io"
	"net"
	"net/netip"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

type fakeForeign struct {
	list     []guardapi.ForeignContainerSummary
	networks map[string]guardapi.ForeignNetwork
}

func (f *fakeForeign) ForeignContainers(context.Context) ([]guardapi.ForeignContainerSummary, error) {
	return f.list, nil
}

func (f *fakeForeign) ForeignNetwork(_ context.Context, ref string) (guardapi.ForeignNetwork, error) {
	n, ok := f.networks[ref]
	if !ok {
		return n, errors.New("no such network")
	}
	return n, nil
}

const (
	pgID   = "1111111111111111111111111111111111111111111111111111111111111111"
	taskID = "2222222222222222222222222222222222222222222222222222222222222222"
)

func world() *fakeForeign {
	return &fakeForeign{
		list: []guardapi.ForeignContainerSummary{
			{ID: pgID, Names: []string{"/shop-db-1"}, State: "running", Ports: []guardapi.ForeignPort{{PrivatePort: 5432, Type: "tcp"}},
				Networks: map[string]guardapi.ForeignEndpoint{"shop_default": {NetworkID: "n1", IPAddress: "172.20.0.3"}}},
			{ID: taskID, Names: []string{"/app-db.1.x7"}, State: "running", Labels: map[string]string{"com.docker.swarm.service.name": "app-db"},
				Ports:    []guardapi.ForeignPort{{PrivatePort: 5432, Type: "tcp"}},
				Networks: map[string]guardapi.ForeignEndpoint{"dokploy-network": {NetworkID: "n2", IPAddress: "10.0.1.7"}}},
			{ID: strings.Repeat("3", 64), Names: []string{"/stopped-db"}, State: "exited", Ports: []guardapi.ForeignPort{{PrivatePort: 5432, Type: "tcp"}}},
			{ID: strings.Repeat("4", 64), Names: []string{"/published"}, State: "running",
				Ports:    []guardapi.ForeignPort{{PrivatePort: 3306, PublicPort: 33060, Type: "tcp", IP: "0.0.0.0"}},
				Networks: map[string]guardapi.ForeignEndpoint{"ov": {NetworkID: "n3", IPAddress: "10.0.9.2"}}},
			{ID: strings.Repeat("5", 64), Names: []string{"/hostnet"}, State: "running", Ports: []guardapi.ForeignPort{{PrivatePort: 5432, Type: "tcp"}},
				Networks: map[string]guardapi.ForeignEndpoint{"host": {}}},
		},
		networks: map[string]guardapi.ForeignNetwork{
			"n1": {Name: "shop_default", Driver: "bridge", Scope: "local"},
			"n2": {Name: "dokploy-network", Driver: "overlay", Scope: "swarm"},
			"n3": {Name: "ov", Driver: "overlay", Scope: "swarm"},
			"docker_gwbridge": {Name: "docker_gwbridge", Driver: "bridge", Scope: "local", Containers: map[string]guardapi.ForeignNetworkMember{
				taskID: {Name: "gateway_abc", IPv4Address: "172.18.0.5/16"},
			}},
		},
	}
}

func TestResolve(t *testing.T) {
	f := world()
	ctx := t.Context()
	for _, c := range []struct {
		name string
		port int
		want string
	}{
		{"shop-db-1", 5432, "172.20.0.3:5432"},   // a bridge address
		{"app-db", 5432, "172.18.0.5:5432"},      // a swarm task on an overlay: docker_gwbridge
		{"published", 3306, "127.0.0.1:33060"},   // only a published port
		{"app-db.1.x7", 5432, "172.18.0.5:5432"}, // the task by its own name
	} {
		got, err := Resolve(ctx, f, state.SameHostSource{Name: state.ForeignObjectName(c.name), Port: c.port})
		if err != nil || got.Addr.String() != c.want {
			t.Errorf("%s:%d = %v, %v; want %s", c.name, c.port, got.Addr, err, c.want)
		}
	}
	for _, c := range []struct {
		name string
		port int
		want string
	}{
		{"stopped-db", 5432, "not running"},
		{"nobody", 5432, "not running"},
		{"shop-db-1", 22, "doesn't expose port 22"},
		{"hostnet", 5432, "host network"},
		{"../etc", 5432, "does not match"},
	} {
		_, err := Resolve(ctx, f, state.SameHostSource{Name: state.ForeignObjectName(c.name), Port: c.port})
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s:%d: %v, want %q", c.name, c.port, err, c.want)
		}
	}
}

// echo serves one line back, upper-cased, on a loopback port.
func echo(t *testing.T) netip.AddrPort {
	t.Helper()
	var lc net.ListenConfig
	ln, err := lc.Listen(t.Context(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = ln.Close() })
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go func() {
				defer func() { _ = c.Close() }()
				line, _ := bufio.NewReader(c).ReadString('\n')
				_, _ = io.WriteString(c, strings.ToUpper(line))
			}()
		}
	}()
	return netip.MustParseAddrPort(ln.Addr().String())
}

func roundTrip(t *testing.T, addr netip.AddrPort, from string) (string, error) {
	t.Helper()
	d := net.Dialer{Timeout: 2 * time.Second, LocalAddr: &net.TCPAddr{IP: net.ParseIP(from)}}
	c, err := d.DialContext(t.Context(), "tcp", addr.String())
	if err != nil {
		return "", err
	}
	defer func() { _ = c.Close() }()
	_ = c.SetDeadline(time.Now().Add(2 * time.Second))
	if _, err := io.WriteString(c, "select 1\n"); err != nil {
		return "", err
	}
	return bufio.NewReader(c).ReadString('\n')
}

func freePort(t *testing.T) netip.AddrPort {
	t.Helper()
	var lc net.ListenConfig
	ln, err := lc.Listen(t.Context(), "tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	ap := netip.MustParseAddrPort(ln.Addr().String())
	_ = ln.Close()
	return ap
}

// TestRelay: the relay listens only while a session runs, relays the
// session's address to its source, closes every other address unread, and
// ends at its deadline.
func TestRelay(t *testing.T) {
	src := echo(t)
	listen := freePort(t)
	r := New(listen, nil)
	if _, err := roundTrip(t, listen, "127.0.0.1"); err == nil {
		t.Fatal("the relay listens without a session")
	}
	ss, err := r.Open(t.Context(), netip.MustParseAddr("127.0.0.1"), src, time.Now().Add(time.Minute), "shop-db-1")
	if err != nil {
		t.Fatal(err)
	}
	got, err := roundTrip(t, listen, "127.0.0.1")
	if err != nil || got != "SELECT 1\n" {
		t.Fatalf("relayed %q, %v", got, err)
	}
	// The relay counts after the write, so the answer can arrive first.
	for end := time.Now().Add(5 * time.Second); ss.Bytes() == 0; time.Sleep(time.Millisecond) {
		if time.Now().After(end) {
			t.Fatal("no bytes counted")
		}
	}
	// Another address of this host: closed before anything is read.
	if got, err := roundTrip(t, listen, "127.0.0.2"); err == nil && got != "" {
		t.Fatalf("another address was relayed: %q", got)
	}
	if _, err := r.Open(t.Context(), netip.MustParseAddr("127.0.0.1"), src, time.Now().Add(time.Minute), "again"); err == nil {
		t.Fatal("a second session for the same address")
	}
	ss.Close()
	if _, err := roundTrip(t, listen, "127.0.0.1"); err == nil {
		t.Fatal("the relay still listens after its last session")
	}

	// The deadline closes the session and the listener.
	short, err := r.Open(t.Context(), netip.MustParseAddr("127.0.0.1"), src, time.Now().Add(200*time.Millisecond), "shop-db-1")
	if err != nil {
		t.Fatal(err)
	}
	defer short.Close()
	time.Sleep(600 * time.Millisecond)
	if _, err := roundTrip(t, listen, "127.0.0.1"); err == nil {
		t.Fatal("the relay outlived its deadline")
	}
}
