package storage

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"io"
	"net"
	"net/netip"
	"os"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func ip(s string) netip.Addr { return netip.MustParseAddr(s) }

func ips(s ...string) []netip.Addr {
	var out []netip.Addr
	for _, a := range s {
		out = append(out, ip(a))
	}
	return out
}

func nfsSpec(id, host string) state.StorageSpec {
	return state.StorageSpec{
		ID: state.StorageID(id), Installation: install, Kind: state.StorageNFS, Filesystem: state.FilesystemNFS4,
		Host: state.NFSHost(host), Port: 2049, ExportPath: "/data", NFSVersion: state.NFS42,
	}
}

// serve puts a set up share at the addresses.
func (w *world) serve(s state.StorageSpec, marker bool, at ...string) *disk {
	d := w.attach(s, marker)
	d.dev, d.uuid = "0:50", ""
	w.mu.Lock()
	defer w.mu.Unlock()
	delete(w.disks, device(s))
	for _, a := range at {
		w.disks[a+":"+string(s.ExportPath)] = d
	}
	return d
}

func (w *world) set(f func()) {
	w.mu.Lock()
	defer w.mu.Unlock()
	f()
}

func (w *world) used(t *testing.T) (netip.Addr, state.StorageProblem) {
	t.Helper()
	s := w.m.Report(t.Context()).Storages[0]
	if s.Address == "" {
		return netip.Addr{}, s.Problem
	}
	return ip(string(s.Address)), s.Problem
}

func ip0(res *state.StorageSetupResult) netip.Addr {
	a, _ := netip.ParseAddr(string(res.Address))
	return a
}

func TestAddressRules(t *testing.T) {
	const host = "nas.example.com"
	around := Around{Addresses: ips("192.168.1.2"), Networks: []netip.Prefix{netip.MustParsePrefix("172.30.0.0/16")}}
	mesh := around
	mesh.Mesh = true
	for name, c := range map[string]struct {
		answers string
		around  Around
		public  bool
		want    state.StorageState
		problem state.StorageProblem
		refusal state.StorageSetupRefusal
	}{
		"private":                                   {"192.168.1.20", around, false, state.StorageReady, "", ""},
		"private IPv6":                              {"fd12::20", around, false, state.StorageReady, "", ""},
		"public":                                    {"203.0.113.20", around, false, state.StorageMissing, state.ProblemPublicAddress, state.SetupPublic},
		"public IPv6":                               {"2001:db8::20", around, false, state.StorageMissing, state.ProblemPublicAddress, state.SetupPublic},
		"public, confirmed":                         {"203.0.113.20", around, true, state.StorageReady, "", ""},
		"public IPv6, confirmed":                    {"2001:db8::20", around, true, state.StorageReady, "", ""},
		"one public among private":                  {"192.168.1.20 203.0.113.20", around, false, state.StorageMissing, state.ProblemPublicAddress, state.SetupPublic},
		"this server":                               {"192.168.1.2", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"a Docker network":                          {"172.30.0.5", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"loopback":                                  {"127.0.0.1", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"metadata":                                  {"169.254.169.254", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"IPv4 written as IPv6":                      {"::ffff:192.168.1.20", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"one refused among good":                    {"192.168.1.20 169.254.169.254", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"a tailnet, no mesh here":                   {"100.70.0.5", around, false, state.StorageReady, "", ""},
		"a tailnet, IPv6, no mesh here":             {"fd7a:115c:a1e0::5", around, false, state.StorageReady, "", ""},
		"a tailnet and a public one":                {"100.70.0.5 203.0.113.20", around, false, state.StorageMissing, state.ProblemPublicAddress, state.SetupPublic},
		"a tailnet and a public one, IPv6":          {"fd7a:115c:a1e0::5 2001:db8::20", around, false, state.StorageMissing, state.ProblemPublicAddress, state.SetupPublic},
		"a tailnet, mesh here, not confirmed":       {"100.70.0.5", mesh, false, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"a tailnet, IPv6, mesh here, not confirmed": {"fd7a:115c:a1e0::5", mesh, false, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"a tailnet, mesh here":                      {"100.70.0.5", mesh, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"a tailnet, IPv6, mesh here":                {"fd7a:115c:a1e0::5", mesh, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"the tailnet's resolver, not confirmed":     {"100.100.100.100", around, false, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"the tailnet's resolver, mesh here":         {"100.100.100.100", mesh, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"the tailnet's resolver":                    {"100.100.100.100", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
		"another server of the team":                {"100.64.0.9", around, true, state.StorageMissing, state.ProblemRefusedAddress, state.SetupAddress},
	} {
		t.Run(name, func(t *testing.T) {
			ctx := context.Background()
			w := newWorld(t)
			answers := strings.Fields(c.answers)
			spec := nfsSpec(sto1, host)
			spec.AllowPublic = c.public
			w.serve(spec, true, answers...)
			w.around, w.dns[host] = c.around, ips(answers...)
			w.ns = &state.NodeState{ServerID: server}
			w.ns.System.LinkProbe.Peers = []state.LinkProbePeer{{IPv4: "100.64.0.9"}}

			res, err := w.m.Setup(ctx, &state.StorageSetupSpec{Storage: spec, Action: state.StorageAdopt, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install}})
			if res == nil || res.Refusal != c.refusal || (err == nil) != (c.refusal == "") {
				t.Fatalf("setup: %+v %v", res, err)
			}
			if a := ip0(res); c.refusal == state.SetupPublic && (state.PrivateStorageAddress(a) || state.MeshStorageAddress(a)) {
				t.Fatalf("the confirmation needs the public address, got %q", res.Address)
			}
			w.set(func() { w.asked, w.ns.Storages = nil, []state.StorageSpec{spec} })
			if got := w.m.Check(ctx, spec); got != c.want {
				t.Fatalf("state %s, want %s", got, c.want)
			}
			if _, p := w.used(t); p != c.problem {
				t.Fatalf("problem %q, want %q", p, c.problem)
			}
			if c.want != state.StorageReady && len(w.asked) > 0 {
				t.Fatalf("a refused address was asked: %v", w.asked)
			}
		})
	}
}

func TestAddressChoice(t *testing.T) {
	const host = "nas"
	ctx := context.Background()
	w := newWorld(t)
	spec := nfsSpec(sto1, host)
	w.declare([]state.StorageSpec{spec})
	w.serve(spec, true, "192.168.1.9", "192.168.1.20", "fd12::1")
	check := func(step, want string, st state.StorageState, problem state.StorageProblem) {
		t.Helper()
		w.advance(2 * time.Minute)
		if got := w.m.Check(ctx, spec); got != st {
			t.Fatalf("%s: state %s, want %s", step, got, st)
		}
		if a, p := w.used(t); a != ip(want) || p != problem { //nolint:contextcheck // only reads the report
			t.Fatalf("%s: %s %q, want %s %q", step, a, p, want, problem)
		}
	}
	w.dns[host] = ips("fd12::1", "192.168.1.20", "192.168.1.9")
	check("IPv4 first, in numeric order", "192.168.1.9", state.StorageReady, "")
	if len(w.rules) != 3 {
		t.Fatalf("every answer is blocked: %v", w.rules)
	}
	w.set(func() { w.dns[host] = ips("192.168.1.20", "fd12::1", "192.168.1.9") })
	check("another order changes nothing", "192.168.1.9", state.StorageReady, "")
	w.set(func() {
		w.dns[host] = ips("192.168.1.9", "192.168.1.5")
		w.disks["192.168.1.5:/data"] = w.disks["192.168.1.9:/data"]
	})
	check("a lower address changes nothing", "192.168.1.9", state.StorageReady, "")

	w.set(func() { w.down[ip("192.168.1.9")] = errNoNFS })
	if got := w.m.Check(ctx, spec); got != state.StorageMissing {
		t.Fatalf("silent: %s", got)
	}
	w.advance(10 * time.Second)
	if got := w.m.Check(ctx, spec); got != state.StorageMissing {
		t.Fatal("two checks within 30 s count as one")
	}
	check("silent for two checks", "192.168.1.5", state.StorageReady, "")

	w.set(func() { w.dnsErr = errors.New("no resolver") })
	check("the name doesn't resolve", "192.168.1.5", state.StorageReady, state.ProblemUnresolved)
	b, err := os.ReadFile(w.m.placePath(sto1))
	if err != nil || !bytes.Contains(b, []byte("192.168.1.5")) {
		t.Fatalf("saved: %s %v", b, err)
	}
	// After a restart the saved address is all launchroomd has.
	o := w.m.o
	w.m = New(o)
	check("after a restart", "192.168.1.5", state.StorageReady, state.ProblemUnresolved)

	w.set(func() { w.dnsErr = nil; w.dns[host] = ips("192.168.1.40", "192.168.1.30") })
	w.serve(spec, true, "192.168.1.40")
	check("the name moved", "192.168.1.40", state.StorageReady, "")
	if !slices.Contains(w.rules, netip.MustParseAddrPort("192.168.1.30:2049")) {
		t.Fatalf("every new answer is blocked: %v", w.rules)
	}
	w.set(func() { w.dns[host] = ips("203.0.113.20") })
	check("it became public", "192.168.1.40", state.StorageMissing, state.ProblemPublicAddress)
}

func TestNewAddressWithAnotherMarker(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec, v := nfsSpec(sto1, "nas"), volumeSpec(name1, sto1)
	w.declare([]state.StorageSpec{spec}, v)
	w.dns["nas"] = ips("192.168.1.20")
	w.serve(spec, true, "192.168.1.20")
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	if err := w.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	w.serve(nfsSpec(sto2, "nas"), true, "192.168.1.30")
	w.set(func() { w.dns["nas"] = ips("192.168.1.30") })
	w.advance(2 * time.Minute)
	if got := w.m.Check(ctx, spec); got != state.StorageMismatch {
		t.Fatalf("state %s", got)
	}
	if a, _ := w.used(t); a != ip("192.168.1.20") {
		t.Fatalf("the address may only change with the same marker: %s", a)
	}
	if w.m.Ready(ctx, v) == nil {
		t.Fatal("nothing may start on another device")
	}
	if got := w.addressOf(t, name1); got != ip("192.168.1.20") {
		t.Fatalf("the service's entry changed to %s", got)
	}
}

func (w *world) addressOf(t *testing.T, volume string) netip.Addr {
	t.Helper()
	v, ok, err := w.m.volume(context.Background(), volume)
	if err != nil || !ok {
		t.Fatalf("volume %s: %v %v", volume, ok, err)
	}
	s, err := storagevol.ParseOptions(v.Options)
	if err != nil {
		t.Fatal(err)
	}
	return s.Address
}

func TestEntriesFollowTheAddress(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec, v := nfsSpec(sto1, "nas"), volumeSpec(name1, sto1)
	w.declare([]state.StorageSpec{spec}, v)
	w.dns["nas"] = ips("192.168.1.20")
	w.serve(spec, true, "192.168.1.20", "192.168.1.30")
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	w.d.AddImage("img")
	c, err := w.d.CreateContainer(ctx, workload(name1))
	if err != nil {
		t.Fatal(err)
	}
	w.set(func() { w.dns["nas"] = ips("192.168.1.30") })
	w.advance(2 * time.Minute)
	if err := w.m.Ready(ctx, v); err != nil {
		t.Fatalf("a container that may still run on the old address: %v", err)
	}
	if a := w.addressOf(t, name1); a != ip("192.168.1.20") {
		t.Fatalf("an entry in use was replaced with %s", a)
	}
	if !slices.Contains(w.rules, netip.MustParseAddrPort("192.168.1.20:2049")) {
		t.Fatalf("the old address must stay blocked: %v", w.rules)
	}
	vol, _, _ := w.m.volume(ctx, name1)
	if !w.m.Outdated(vol) {
		t.Fatal("not outdated")
	}
	w.set(func() { w.down[ip("192.168.1.20")] = errNoNFS })
	if err := w.m.Ready(ctx, v); err == nil {
		t.Fatal("nothing may be started on a dead old address")
	}
	if err := w.d.RemoveContainer(ctx, c); err != nil {
		t.Fatal(err)
	}
	if err := w.m.Ready(ctx, v); err != nil {
		t.Fatal(err)
	}
	if a := w.addressOf(t, name1); a != ip("192.168.1.30") {
		t.Fatalf("the entry has %s", a)
	}
	if vol, _, _ = w.m.volume(ctx, name1); w.m.Outdated(vol) || vol.Labels[names.LabelStorage] != sto1 {
		t.Fatalf("%+v", vol)
	}
	if got, _ := w.m.Blocked(ctx); slices.Contains(got, netip.MustParseAddrPort("192.168.1.20:2049")) {
		t.Fatalf("nothing uses the old address any more: %v", got)
	}
}

func TestStoragesOnOneServerUseOneAddress(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	a, b := nfsSpec(sto1, "192.168.1.20"), nfsSpec(sto2, "nas")
	b.ExportPath = "/other"
	w.declare([]state.StorageSpec{a, b})
	w.serve(a, true, "192.168.1.20")
	w.serve(b, true, "192.168.1.9", "192.168.1.20")
	w.dns["nas"] = ips("192.168.1.9", "192.168.1.20")
	if w.m.Check(ctx, a) != state.StorageReady || w.m.Check(ctx, b) != state.StorageReady {
		t.Fatal("not ready")
	}
	if s := w.m.Report(ctx).Storages; s[0].Address != "192.168.1.20" || s[1].Address != "192.168.1.20" {
		t.Fatalf("%s and %s", s[0].Address, s[1].Address)
	}
}

func TestNoFirewallNoMount(t *testing.T) {
	w := newWorld(t)
	spec := nfsSpec(sto1, "192.168.1.20")
	w.declare([]state.StorageSpec{spec})
	w.serve(spec, true, "192.168.1.20")
	w.fwErr = errors.New("no nftables")
	if got := w.m.Check(context.Background(), spec); got != state.StorageError {
		t.Fatalf("state %s", got)
	}
	if len(w.runs) != 0 {
		t.Fatal("something was mounted")
	}
}

func TestSilentShareDoesntHoldTheOthers(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	w := newWorld(t)
	share, local := nfsSpec(sto1, "192.168.1.20"), diskSpec(sto2)
	w.serve(share, true, "192.168.1.20")
	w.attach(local, true)
	w.declare([]state.StorageSpec{share, local})
	var probes atomic.Int32
	w.hook = func(ctx context.Context, h storagevol.Helper) (storagevol.Line, error, bool) {
		if h.Storage != sto1 {
			return storagevol.Line{}, nil, false
		}
		probes.Add(1)
		<-ctx.Done()
		return storagevol.Line{}, ctx.Err(), true
	}
	for range 2 {
		start := time.Now()
		w.m.tick(ctx, true)
		if d := time.Since(start); d > remoteWait+2*time.Second {
			t.Fatalf("a tick took %s", d)
		}
	}
	if g := w.m.Gate(w.ns, volumeSpec(name1, sto2)); g != nil {
		t.Fatalf("the disk waits for the share: %v", g)
	}
	if n := probes.Load(); n != 1 {
		t.Fatalf("%d looks at a share that hangs", n)
	}
	cancel()
	w.m.jobs.Wait()
}

func TestNoSecondLookWhileOneHangs(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := nfsSpec(sto1, "192.168.1.20")
	w.declare([]state.StorageSpec{spec})
	w.serve(spec, true, "192.168.1.20")
	if got := w.m.Check(ctx, spec); got != state.StorageReady {
		t.Fatal(got)
	}
	w.d.AddImage("img")
	id, err := w.d.CreateContainer(ctx, workload(names.StorageVolume(sto1)))
	if err != nil {
		t.Fatal(err)
	}
	w.set(func() { w.now = time.Now().Add(2 * hungAfter) })
	w.d.Before = func(_ context.Context, op, c string) error {
		if op == "remove" && c == id {
			return errors.New("tried to kill container, but did not receive an exit event")
		}
		return nil
	}
	before := len(w.runs)
	if got := w.m.Check(ctx, spec); got != state.StorageMissing {
		t.Fatalf("state %s", got)
	}
	if len(w.runs) != before {
		t.Fatal("a second look was started")
	}
	w.d.Before = nil
	if got := w.m.Check(ctx, spec); got != state.StorageReady {
		t.Fatalf("after the share is back: %s", got)
	}
}

func TestNetworkSetup(t *testing.T) {
	ctx := context.Background()
	denied := errors.New("error while mounting volume: failed to mount local volume: mount :/data: permission denied")
	version := errors.New("error while mounting volume: failed to mount local volume: mount :/data: protocol not supported")
	other := errors.New("error while mounting volume: failed to mount local volume: mount :/data: connection refused")
	mount := func(err error) func(*world) {
		return func(w *world) {
			w.hook = func(context.Context, storagevol.Helper) (storagevol.Line, error, bool) {
				return storagevol.Line{}, err, true
			}
		}
	}
	for name, c := range map[string]struct {
		change func(w *world)
		want   state.StorageSetupRefusal
	}{
		"works":            {func(*world) {}, ""},
		"no name":          {func(w *world) { w.dns = nil }, state.SetupUnreachable},
		"nothing answers":  {func(w *world) { w.down[ip("192.168.1.20")] = errNoNFS }, state.SetupUnreachable},
		"NFS 3 only":       {func(w *world) { w.down[ip("192.168.1.20")] = errNFSVersion }, state.SetupVersion},
		"denied":           {mount(denied), state.SetupDenied},
		"version":          {mount(version), state.SetupVersion},
		"another error":    {mount(other), state.SetupUnreachable},
		"no write":         {func(w *world) { w.upload = func() error { return errors.New("mkdir launchroom: permission denied") } }, state.SetupNotWritable},
		"no owner, upload": {func(w *world) { w.upload = func() error { return errors.New("lchown /x: operation not permitted") } }, state.SetupOwner},
		"no owner":         {func(w *world) { w.refused = &storagevol.Check{Failed: []state.StorageSetupRefusal{state.SetupOwner}} }, state.SetupOwner},
		"no sync":          {func(w *world) { w.refused = &storagevol.Check{Failed: []state.StorageSetupRefusal{state.SetupSync}} }, state.SetupSync},
	} {
		t.Run(name, func(t *testing.T) {
			w := newWorld(t)
			spec := nfsSpec(sto1, "nas")
			d := w.serve(spec, false, "192.168.1.20")
			w.dns["nas"] = ips("192.168.1.20")
			c.change(w)
			s := &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate}
			res, err := w.m.Setup(ctx, s)
			if res == nil || res.Refusal != c.want || (err == nil) != (c.want == "") {
				t.Fatalf("%+v %v", res, err)
			}
			if c.want != "" {
				if len(d.files) > 0 {
					t.Fatalf("a marker was written: %v", d.files)
				}
				if vols, _ := w.d.ListVolumes(ctx); len(vols) > 0 {
					t.Fatalf("volumes left: %+v", vols)
				}
				if strings.Contains(err.Error(), "mount") {
					t.Fatalf("Docker's own message is for the server's log: %v", err)
				}
				// The way out: fixed, and tried again on what is there now.
				w.hook, w.upload, w.refused, w.down = nil, nil, nil, map[netip.Addr]error{}
				w.dns = map[string][]netip.Addr{"nas": ips("192.168.1.20")}
				if res, err = w.m.Setup(ctx, s); err != nil {
					t.Fatalf("after the fix: %v", err)
				}
			}
			if res.Address != "192.168.1.20" || res.Checks == nil || !res.Checks.Lock || res.Marker == nil {
				t.Fatalf("%+v", res)
			}
		})
	}
}

// A share the server mounted keeps working whatever the check finds.
func TestMountedShareOnlyWarns(t *testing.T) {
	w := newWorld(t)
	spec := shareSpec()
	w.attach(spec, false)
	w.table += "30 1 0:50 / " + string(spec.MountPoint) + " rw - " + string(spec.Filesystem) + " nas:/x rw\n"
	w.disks[device(spec)].dev = "0:50"
	w.refused = &storagevol.Check{Failed: []state.StorageSetupRefusal{state.SetupOwner}, Lock: true}
	res, err := w.m.Setup(context.Background(), &state.StorageSetupSpec{Storage: spec, Action: state.StorageCreate})
	if err != nil || res.Checks == nil || !slices.Equal(res.Checks.Warnings, []state.StorageSetupRefusal{state.SetupOwner}) || res.Address != "" {
		t.Fatalf("%+v %v", res, err)
	}
}

func TestAnotherAddressByHand(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec := nfsSpec(sto1, "192.168.1.20")
	w.declare([]state.StorageSpec{spec})
	w.serve(spec, true, "192.168.1.20")
	if got := w.m.Check(ctx, spec); got != state.StorageReady {
		t.Fatal(got)
	}
	moved := nfsSpec(sto1, "192.168.1.30")
	adopt := &state.StorageSetupSpec{Storage: moved, Action: state.StorageAdopt, Expect: &state.StorageMarkerRef{Storage: sto1, Installation: install}}
	w.serve(nfsSpec(sto2, "x"), true, "192.168.1.30")
	if res, _ := w.m.Setup(ctx, adopt); res == nil || res.Refusal != state.SetupMarkerMismatch {
		t.Fatalf("%+v", res)
	}
	if got := w.m.Check(ctx, spec); got != state.StorageReady {
		t.Fatalf("a refused change changes nothing: %s", got)
	}
	if got := w.addressOf(t, names.StorageVolume(sto1)); got != ip("192.168.1.20") {
		t.Fatalf("still at %s", got)
	}
	w.serve(spec, true, "192.168.1.30")
	blocked := false
	w.hook = func(context.Context, storagevol.Helper) (storagevol.Line, error, bool) {
		got, _ := w.m.Blocked(ctx)
		blocked = slices.Contains(got, netip.MustParseAddrPort("192.168.1.20:2049")) && slices.Contains(got, netip.MustParseAddrPort("192.168.1.30:2049"))
		return storagevol.Line{}, nil, false
	}
	if res, err := w.m.Setup(ctx, adopt); err != nil || res.Address != "192.168.1.30" {
		t.Fatalf("%+v %v", res, err)
	}
	if !blocked {
		t.Fatal("both addresses must be blocked during the change")
	}
	w.set(func() { w.ns.Storages = []state.StorageSpec{moved} })
	if got := w.m.Check(ctx, moved); got != state.StorageReady {
		t.Fatal(got)
	}
}

func TestNFSNull(t *testing.T) {
	reply := func(words ...uint32) func(uint32) []byte {
		return func(id uint32) []byte {
			b := binary.BigEndian.AppendUint32(nil, 1<<31|uint32(4*(len(words)+1))) //nolint:gosec // small
			for _, v := range append([]uint32{id}, words...) {
				b = binary.BigEndian.AppendUint32(b, v)
			}
			return b
		}
	}
	for name, c := range map[string]struct {
		answer func(uint32) []byte
		want   error
	}{
		"NFS 4":          {reply(1, 0, 0, 0, 0), nil},
		"with verifier":  {reply(1, 0, 1, 4, 7, 0), nil},
		"no version 4":   {reply(1, 0, 0, 0, 2, 2, 3), errNFSVersion},
		"no NFS there":   {reply(1, 0, 0, 0, 1), errNoNFS},
		"denied":         {reply(1, 1, 0, 2, 2), errNoNFS},
		"a call back":    {reply(0, 0, 0, 0, 0), errNoNFS},
		"huge verifier":  {reply(1, 0, 0, 1<<31, 0), errNoNFS},
		"another answer": {func(uint32) []byte { return []byte("HTTP/1.1 400 Bad Request\r\n\r\n") }, errNoNFS},
		"closed":         {func(uint32) []byte { return nil }, errNoNFS},
	} {
		t.Run(name, func(t *testing.T) {
			l, err := (&net.ListenConfig{}).Listen(context.Background(), "tcp", "127.0.0.1:0")
			if err != nil {
				t.Fatal(err)
			}
			defer func() { _ = l.Close() }()
			go func() {
				c2, err := l.Accept()
				if err != nil {
					return
				}
				defer func() { _ = c2.Close() }()
				b := make([]byte, 44)
				if _, err := io.ReadFull(c2, b); err == nil {
					_, _ = c2.Write(c.answer(binary.BigEndian.Uint32(b[4:])))
				}
			}()
			if err := nfsNull(context.Background(), netip.MustParseAddrPort(l.Addr().String())); !errors.Is(err, c.want) || (c.want == nil) != (err == nil) {
				t.Fatalf("got %v, want %v", err, c.want)
			}
		})
	}
	if err := nfsNull(context.Background(), netip.MustParseAddrPort("127.0.0.1:1")); !errors.Is(err, errNoNFS) {
		t.Fatal(err)
	}
}

// The NFS server answers at its new address, but the mount hangs, because
// the kernel sends it over the connection to the old one (TestNFSAddressChanges).
func TestDeadOldAddressIsNamed(t *testing.T) {
	w := newWorld(t)
	spec := nfsSpec(sto1, "nas")
	w.declare([]state.StorageSpec{spec})
	w.dns["nas"] = ips("192.168.1.20")
	w.serve(spec, true, "192.168.1.20", "192.168.1.30")
	if got := w.m.Check(t.Context(), spec); got != state.StorageReady {
		t.Fatal(got)
	}
	w.set(func() {
		w.dns["nas"] = ips("192.168.1.30")
		w.down[ip("192.168.1.20")] = errNoNFS
		w.hook = func(context.Context, storagevol.Helper) (storagevol.Line, error, bool) {
			return storagevol.Line{}, context.DeadlineExceeded, true
		}
	})
	w.advance(2 * time.Minute)
	if got := w.m.Check(t.Context(), spec); got != state.StorageMissing {
		t.Fatal(got)
	}
	s := w.m.Report(t.Context()).Storages[0]
	if !strings.Contains(s.Message, "from 192.168.1.20 to 192.168.1.30") || s.Moved == nil || *s.Moved != (state.StorageMove{From: "192.168.1.20", To: "192.168.1.30"}) || s.Address != "192.168.1.20" {
		t.Fatalf("%+v", s)
	}
	// Back at the old address.
	w.set(func() {
		w.dns["nas"], w.hook = ips("192.168.1.20"), nil
		delete(w.down, ip("192.168.1.20"))
	})
	w.advance(2 * time.Minute)
	if got := w.m.Check(t.Context(), spec); got != state.StorageReady || w.m.Report(t.Context()).Storages[0].Moved != nil {
		t.Fatalf("%s, %+v", got, w.m.Report(t.Context()).Storages[0].Moved)
	}
}

func TestDeleteAfterTheAddressChanged(t *testing.T) {
	ctx := context.Background()
	w := newWorld(t)
	spec, v := nfsSpec(sto1, "nas"), volumeSpec(name1, sto1)
	w.declare([]state.StorageSpec{spec}, v)
	w.dns["nas"] = ips("192.168.1.20")
	d := w.serve(spec, true, "192.168.1.20", "192.168.1.30")
	if err := w.m.EnsureVolume(ctx, sto1, name1, labelsOf(sto1)); err != nil {
		t.Fatal(err)
	}
	d.folders[name1]["f"] = "x"
	w.set(func() { w.dns["nas"] = ips("192.168.1.30") })
	w.declare([]state.StorageSpec{spec})
	w.advance(2 * time.Minute)
	del := state.VolumeDeletion{ID: vol1, Name: name1, Service: svc1, Environment: env1, Storage: sto1}
	if out, msg := w.m.Delete(ctx, del); out != state.VolumeDeleted {
		t.Fatalf("%s %s", out, msg)
	}
	if _, ok, _ := w.m.volume(ctx, name1); ok || len(d.folders[name1]) != 0 {
		t.Fatalf("left: %v %v", ok, d.folders[name1])
	}
}
