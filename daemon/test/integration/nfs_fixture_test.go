//go:build integration

package integration

import (
	"context"
	"fmt"
	"net"
	"os"
	"slices"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/moby/moby/api/pkg/stdcopy"
	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Network storages (D170) on NFS servers of the test's own (dev/nfs). They
// are containers without a Docker network, wired up by hand, because
// launchroomd refuses addresses in Docker's networks.
//
// A share that stays silent leaves processes in the kernel that nobody can
// kill, and that kernel is the dev machine's. So silence is an nftables
// element that the kernel itself drops after silentAtMost, even when this
// process dies, and a server is only removed once nothing has it mounted.

const (
	nfsImage     = "launchroom-dev-nfs:dev"
	silentAtMost = 4 * time.Minute
	nfsTable     = "lr_itest_nfs"
)

var nfsCount atomic.Int32

type nfsServer struct {
	t       *testing.T
	api     *client.Client
	id      string // the server
	tools   string // a container in this server's own network
	n       int
	port    int
	removed []string // addresses taken away
	wired   bool
}

func devContainer(t *testing.T, api *client.Client, cfg *container.Config, host *container.HostConfig) string {
	t.Helper()
	cfg.Labels = map[string]string{"launchroom.dev": "true"}
	cr, err := api.ContainerCreate(t.Context(), client.ContainerCreateOptions{Config: cfg, HostConfig: host})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := api.ContainerStart(t.Context(), cr.ID, client.ContainerStartOptions{}); err != nil {
		t.Fatal(err)
	}
	return cr.ID
}

func startNFS(t *testing.T, port int, env ...string) *nfsServer {
	t.Helper()
	api, err := client.New(client.FromEnv)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = api.Close() })
	if _, err := api.ImageInspect(t.Context(), nfsImage); err != nil {
		t.Skip("no NFS server image (make dev-nfs-image)")
	}
	s := &nfsServer{t: t, api: api, n: int(nfsCount.Add(1)), port: port}
	s.tools = devContainer(t, api, &container.Config{Image: nfsImage, Entrypoint: []string{"sleep", "infinity"}},
		&container.HostConfig{NetworkMode: "host", PidMode: "host", Privileged: true})
	s.id = devContainer(t, api, &container.Config{Image: nfsImage, Env: append(env, "NFS_PORT="+strconv.Itoa(port))},
		&container.HostConfig{NetworkMode: "none", Privileged: true})
	for _, args := range [][]string{
		{"add", "table", "inet", nfsTable},
		{"add", "set", "inet", nfsTable, "silent4", "{ type ipv4_addr; flags timeout; }"},
		{"add", "set", "inet", nfsTable, "silent6", "{ type ipv6_addr; flags timeout; }"},
		{"add", "chain", "inet", nfsTable, "out", "{ type filter hook output priority -300; }"},
		{"add", "chain", "inet", nfsTable, "in", "{ type filter hook input priority -300; }"},
		{"flush", "table", "inet", nfsTable},
		{"add", "rule", "inet", nfsTable, "out", "ip daddr @silent4 drop"},
		{"add", "rule", "inet", nfsTable, "in", "ip saddr @silent4 drop"},
		{"add", "rule", "inet", nfsTable, "out", "ip6 daddr @silent6 drop"},
		{"add", "rule", "inet", nfsTable, "in", "ip6 saddr @silent6 drop"},
	} {
		s.exec(s.tools, append([]string{"nft"}, args...)...)
	}
	t.Cleanup(s.remove)
	s.wire()
	return s
}

func (s *nfsServer) exec(id string, argv ...string) string {
	s.t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	ex, err := s.api.ExecCreate(ctx, id, client.ExecCreateOptions{AttachStdout: true, AttachStderr: true, Cmd: argv})
	if err != nil {
		s.t.Fatal(err)
	}
	hr, err := s.api.ExecAttach(ctx, ex.ID, client.ExecAttachOptions{})
	if err != nil {
		s.t.Fatal(err)
	}
	defer hr.Close()
	var out, errOut strings.Builder
	_, err = stdcopy.StdCopy(&out, &errOut, hr.Reader)
	info, ierr := s.api.ExecInspect(ctx, ex.ID, client.ExecInspectOptions{})
	if err != nil || ierr != nil || info.ExitCode != 0 {
		s.t.Fatalf("%v: %v %v, exit code %d: %s", argv, err, ierr, info.ExitCode, errOut.String())
	}
	return out.String()
}

func (s *nfsServer) dev() string           { return "lrnfs" + strconv.Itoa(s.n) }
func (s *nfsServer) addr(last int) string  { return fmt.Sprintf("10.99.%d.%d", s.n, last) }
func (s *nfsServer) addr6(last int) string { return fmt.Sprintf("fd99:%d::%d", s.n, last) }

// wire gives the server the addresses .2 and .3, over IPv4 and IPv6.
func (s *nfsServer) wire() {
	s.t.Helper()
	info, err := s.api.ContainerInspect(context.Background(), s.id, client.ContainerInspectOptions{})
	if err != nil {
		s.t.Fatal(err)
	}
	dev := s.dev()
	ip := func(id string, args ...string) { s.t.Helper(); s.exec(id, append([]string{"ip"}, args...)...) }
	// While the server is away its addresses are "no route to host", like a
	// NAS in the local network that is off.
	ip(s.tools, "route", "replace", "unreachable", s.addr(0)+"/24", "metric", "4000")
	ip(s.tools, "link", "add", dev, "type", "veth", "peer", "name", "eth0", "netns", strconv.Itoa(info.Container.State.Pid))
	ip(s.tools, "addr", "add", s.addr(1)+"/24", "dev", dev)
	ip(s.tools, "-6", "addr", "add", s.addr6(1)+"/64", "dev", dev, "nodad")
	ip(s.tools, "link", "set", dev, "up")
	s.exec(s.id, "sysctl", "-w", "net.ipv4.conf.eth0.promote_secondaries=1") // .3 stays when .2 goes
	for _, last := range []int{2, 3} {
		ip(s.id, "addr", "add", s.addr(last)+"/24", "dev", "eth0")
		ip(s.id, "-6", "addr", "add", s.addr6(last)+"/64", "dev", "eth0", "nodad")
	}
	ip(s.id, "link", "set", "eth0", "up")
	ip(s.id, "route", "add", "default", "via", s.addr(1)) // the second server comes through this one
	s.removed, s.wired = nil, true
	for range 100 {
		if c, err := net.DialTimeout("tcp", net.JoinHostPort(s.addr(2), strconv.Itoa(s.port)), time.Second); err == nil { //nolint:noctx // bounded
			_ = c.Close()
			return
		}
		time.Sleep(100 * time.Millisecond)
	}
	s.t.Error("the NFS server doesn't answer")
}

// silent drops everything between this server and the share, for silentAtMost.
func (s *nfsServer) silent() {
	s.t.Helper()
	limit := strconv.Itoa(int(silentAtMost.Seconds())) + "s"
	s.exec(s.tools, "nft", "add", "element", "inet", nfsTable, "silent4", fmt.Sprintf("{ %s timeout %s, %s timeout %s }", s.addr(2), limit, s.addr(3), limit))
	s.exec(s.tools, "nft", "add", "element", "inet", nfsTable, "silent6", fmt.Sprintf("{ %s timeout %s, %s timeout %s }", s.addr6(2), limit, s.addr6(3), limit))
}

// back ends every kind of absence.
func (s *nfsServer) back() {
	s.t.Helper()
	s.exec(s.tools, "nft", "flush", "set", "inet", nfsTable, "silent4")
	s.exec(s.tools, "nft", "flush", "set", "inet", nfsTable, "silent6")
	info, err := s.api.ContainerInspect(context.Background(), s.id, client.ContainerInspectOptions{})
	if err != nil {
		s.t.Fatal(err)
	}
	if !info.Container.State.Running {
		s.start()
	} else if !s.wired {
		s.wire()
	}
	for _, a := range s.removed {
		s.exec(s.id, "ip", "addr", "add", a+"/24", "dev", "eth0")
	}
	s.removed = nil
}

// crash takes the NFS server away, with its address and all it knew about
// its clients; start brings it back with its files. Its kernel threads are
// told to end first: killed with their container they linger, and block the
// next server on this kernel.
func (s *nfsServer) crash() {
	s.t.Helper()
	s.exec(s.id, "rpc.nfsd", "0")
	s.exec(s.tools, "ip", "link", "del", s.dev()) // else its name stays taken for a while
	s.wired = false
	if _, err := s.api.ContainerKill(context.Background(), s.id, client.ContainerKillOptions{Signal: "KILL"}); err != nil {
		s.t.Fatal(err)
	}
}

func (s *nfsServer) start() {
	s.t.Helper()
	if _, err := s.api.ContainerStart(context.Background(), s.id, client.ContainerStartOptions{}); err != nil {
		s.t.Fatal(err)
	}
	s.wire()
}

// drop takes an IPv4 address away from the server.
func (s *nfsServer) drop(last int) {
	s.t.Helper()
	s.exec(s.id, "ip", "addr", "del", s.addr(last)+"/24", "dev", "eth0")
	s.removed = append(s.removed, s.addr(last))
}

func (s *nfsServer) mounted() bool {
	b, _ := os.ReadFile("/proc/1/mountinfo")
	return slices.ContainsFunc([]string{s.addr(2), s.addr(3), s.addr6(2), s.addr6(3)}, func(a string) bool {
		return strings.Contains(string(b), "addr="+a)
	})
}

func (s *nfsServer) remove() {
	s.back()
	for range 240 {
		if !s.mounted() {
			s.exec(s.id, "rpc.nfsd", "0")
			s.exec(s.tools, "ip", "link", "del", s.dev())
			s.exec(s.tools, "ip", "route", "del", "unreachable", s.addr(0)+"/24", "metric", "4000")
			for _, id := range []string{s.id, s.tools} {
				if _, err := s.api.ContainerRemove(context.Background(), id, client.ContainerRemoveOptions{Force: true, RemoveVolumes: true}); err != nil {
					s.t.Errorf("remove the NFS server: %v", err)
				}
			}
			return
		}
		time.Sleep(500 * time.Millisecond)
	}
	s.t.Errorf("the share is still mounted, its server %s stays", s.id)
}

func (s *nfsServer) spec() state.StorageSpec {
	return state.StorageSpec{
		ID: state.StorageID(randomID("sto")), Installation: itestInstall, Kind: state.StorageNFS, Filesystem: state.FilesystemNFS4,
		Host: state.NFSHost(s.addr(2)), Port: s.port, ExportPath: "/", NFSVersion: state.NFS42,
	}
}

// nfsEnv is a launchroomd with its firewall and the servers' shares.
func nfsEnv(t *testing.T, servers ...*nfsServer) *storageEnv {
	t.Helper()
	t.Cleanup(func() { _ = firewall.NewBackend().Remove() })
	e := setupStorage(t)
	e.c.Firewall = true
	e.restart(t)
	// Before anything of launchroom's is removed, the shares have to answer.
	t.Cleanup(func() {
		for _, s := range servers {
			s.back()
		}
	})
	return e
}

func (s *storageEnv) create(t *testing.T, spec state.StorageSpec) {
	t.Helper()
	if res, err := s.m.Setup(t.Context(), &state.StorageSetupSpec{Action: state.StorageCreate, Storage: spec}); err != nil || res.Refusal != "" || res.Marker == nil {
		t.Fatalf("%+v %v", res, err)
	}
}

// worker appends the time to a file on its volume, once a second. Not with
// busybox's sync: that waits for every filesystem of the kernel.
func (s *storageEnv) worker(t *testing.T, vol *state.VolumeSpec) state.WorkloadSpec {
	t.Helper()
	w := s.postgres(t, vol.ID)
	w.Image, w.Stop = busyboxImage, nil
	w.Command = []string{crashShell, "-c", "while true; do date +%s | dd of=/data/log oflag=append conv=notrunc,fsync 2>/dev/null; sleep 1; done"}
	w.Mounts = []state.Mount{{Volume: vol.ID, Target: "/data"}}
	w.Networks[0].Aliases = []state.Slug{state.Slug("w" + strings.ToLower(string(w.ID[len(w.ID)-8:])))}
	vol.Service = w.Service
	return w
}

func (s *storageEnv) container(t *testing.T, wl state.WorkloadID) *docker.Container {
	t.Helper()
	cs, err := s.engine.ListContainers(context.Background(), map[string]string{names.LabelWorkload: string(wl)})
	if err != nil {
		t.Fatal(err)
	}
	if len(cs) == 0 {
		return nil
	}
	return &cs[0]
}

func (s *storageEnv) running(t *testing.T, wl state.WorkloadID) func() bool {
	return func() bool { c := s.container(t, wl); return c != nil && c.Running() }
}

func newVolume(sto state.StorageID) state.VolumeSpec {
	return state.VolumeSpec{ID: state.VolumeID(randomID("vol")), Name: volumeName(), Storage: sto}
}

// pass runs one pass and says how long it took.
func (s *storageEnv) pass(t *testing.T, ns *state.NodeState) time.Duration {
	t.Helper()
	start := time.Now()
	ctx, cancel := context.WithTimeout(context.Background(), 4*time.Minute)
	defer cancel()
	if err := s.rec.Reconcile(ctx, ns); err != nil {
		t.Logf("pass: %v", err)
	}
	return time.Since(start)
}

func (s *storageEnv) reported(t *testing.T, id state.StorageID) state.StorageStatus {
	t.Helper()
	r := s.m.Report(t.Context())
	i := slices.IndexFunc(r.Storages, func(x state.StorageStatus) bool { return x.ID == id })
	if i < 0 {
		t.Fatalf("not reported: %+v", r)
	}
	return r.Storages[i]
}
