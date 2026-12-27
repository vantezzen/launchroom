package storage

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// ---- Network storage: where its server is (kind nfs, docs/03 §14) ----
//
// Docker only ever gets a literal address that was checked, that the firewall
// keeps apps away from, and where an NFS server answered a moment ago. A new
// address counts once the same marker was found there.

const (
	resolveTimeout = 5 * time.Second
	maxAnswers     = 16
	answerFresh    = 60 * time.Second
	// silentChecks at least silentEvery apart: that long launchroomd stays
	// with an address that is still named but doesn't answer.
	silentChecks = 2
	silentEvery  = 30 * time.Second
)

// meshResolver is the private network client's own DNS address.
var meshResolver = netip.MustParseAddr("100.100.100.100")

// Around is what a network storage may not lead to on this server.
type Around struct {
	// Addresses are this server's own and those of the team's other servers
	// in the private network.
	Addresses []netip.Addr
	// Networks are Docker's and launchroom's.
	Networks []netip.Prefix
	// Mesh: this server is in launchroom's private network.
	Mesh bool
}

func (a Around) refuses(ip netip.Addr) bool {
	return state.RefusedStorageAddress(ip) || ip == meshResolver || slices.Contains(a.Addresses, ip) ||
		slices.ContainsFunc(a.Networks, func(p netip.Prefix) bool { return p.Contains(ip) }) || a.Mesh && state.MeshStorageAddress(ip)
}

var reDockerBridge = regexp.MustCompile(`^(?:docker0|docker_gwbridge|br-[0-9a-f]{12})$`)

// Interfaces reads this server's addresses and Docker's bridges.
func Interfaces() (Around, error) {
	var out Around
	list, err := net.Interfaces()
	if err != nil {
		return out, err
	}
	for _, i := range list {
		addrs, err := i.Addrs()
		if err != nil {
			return out, err
		}
		for _, a := range addrs {
			p, err := netip.ParsePrefix(a.String())
			if err != nil {
				continue
			}
			out.Addresses = append(out.Addresses, p.Addr().Unmap().WithZone(""))
			if reDockerBridge.MatchString(i.Name) {
				out.Networks = append(out.Networks, p.Masked())
			}
		}
	}
	return out, nil
}

// around adds Docker's managed networks and the team's servers.
func (m *Manager) around(ctx context.Context) (Around, error) {
	a, err := m.o.Around()
	if err != nil {
		return a, fmt.Errorf("this server's addresses: %w", err)
	}
	nets, err := m.o.Docker.ListNetworks(ctx)
	if err != nil {
		return a, err
	}
	for _, n := range nets {
		a.Networks = append(a.Networks, n.Subnets...)
	}
	if ns := m.nodeState(); ns != nil {
		add := func(ip state.IPAddr) {
			if p, err := netip.ParseAddr(string(ip)); err == nil {
				a.Addresses = append(a.Addresses, p)
			}
		}
		for _, p := range ns.System.LinkProbe.Peers {
			add(p.IPv4)
		}
		for _, r := range ns.Firewall.MeshAllow {
			for _, ip := range r.From {
				add(ip)
			}
		}
	}
	return a, nil
}

// Lookup asks the server's resolver for a name's addresses. The name is
// absolute, so no search domain is added, except for a single label.
func Lookup(ctx context.Context, host string) ([]netip.Addr, error) {
	if strings.Contains(host, ".") {
		host += "."
	}
	ctx, cancel := context.WithTimeout(ctx, resolveTimeout)
	defer cancel()
	r := &net.Resolver{PreferGo: true}
	var out []netip.Addr
	var errs []error
	// One family at a time: an IPv4 address written as IPv6 stays apart.
	for _, network := range []string{"ip4", "ip6"} {
		got, err := r.LookupNetIP(ctx, network, host)
		if err != nil {
			errs = append(errs, err)
			continue
		}
		for _, a := range got {
			if network == "ip4" {
				a = a.Unmap()
			}
			out = append(out, a)
		}
	}
	if len(out) == 0 {
		return nil, errors.Join(errs...)
	}
	return out, nil
}

// place is where the server of a network storage is.
type place struct {
	Host state.NFSHost `json:"host"`
	// Address is where the right marker was last found, since Since.
	Address netip.Addr `json:"address"`
	Since   time.Time  `json:"since"`
	// Answers are all addresses of the last answer. Apps reach none of them.
	Answers []netip.Addr `json:"answers,omitempty"`

	loaded  bool
	asked   time.Time // when Answers were asked for
	silent  int       // checks in which Address was named but didn't answer
	heard   time.Time // when silent last grew
	problem state.StorageProblem
	// trying is the address being looked at, until its marker is known.
	trying netip.Addr
}

// all are the addresses that belong to the storage.
func (p *place) all() []netip.Addr {
	out := slices.Clone(p.Answers)
	for _, a := range []netip.Addr{p.Address, p.trying} {
		if a.IsValid() && !slices.Contains(out, a) {
			out = append(out, a)
		}
	}
	return out
}

func (m *Manager) placePath(id state.StorageID) string {
	return filepath.Join(m.o.Dir, "storage-addresses", strings.ToLower(string(id))+".json")
}

// addressOf is the last address the storage was found at.
func (m *Manager) addressOf(e *entry) netip.Addr {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.where(e).Address
}

// where returns the storage's place, with what was saved about it. It needs Manager.mu.
func (m *Manager) where(e *entry) *place {
	if e.net.loaded && e.net.Host == e.spec.Host {
		return &e.net
	}
	e.net = place{}
	b, err := os.ReadFile(m.placePath(e.spec.ID))
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		m.o.Log.Warn("the saved address of a storage can't be read", "storage", e.spec.ID, "err", err)
	}
	if err == nil && (json.Unmarshal(b, &e.net) != nil || e.net.Host != e.spec.Host) {
		e.net = place{} // of another address of the same storage, or damaged
	}
	e.net.Host, e.net.loaded = e.spec.Host, true
	if a, ok := e.spec.Host.Addr(); ok {
		e.net.Answers = []netip.Addr{a}
	}
	return &e.net
}

func (m *Manager) savePlace(id state.StorageID, p place) {
	b, err := json.Marshal(p)
	if err == nil {
		err = os.MkdirAll(filepath.Dir(m.placePath(id)), 0o700)
	}
	if err == nil {
		err = atomicfile.Write(m.placePath(id), b, 0o600)
	}
	if err != nil {
		m.o.Log.Warn("the address of a storage wasn't saved", "storage", id, "err", err)
	}
}

// arrived keeps the address the right marker was found at.
func (m *Manager) arrived(e *entry, at netip.Addr) {
	m.mu.Lock()
	p := m.where(e)
	id, was := e.spec.ID, p.Address
	p.trying, p.silent = netip.Addr{}, 0
	if was == at {
		m.mu.Unlock()
		return
	}
	p.Address, p.Since = at, m.o.Now().UTC()
	saved := *p
	m.mu.Unlock()
	if was.IsValid() {
		m.o.Log.Info("network storage has another address", "storage", id, "from", was, "to", at)
	}
	m.savePlace(id, saved)
}

// trouble is why a network storage can't be used where it is.
type trouble struct {
	state   state.StorageState
	problem state.StorageProblem
	refusal state.StorageSetupRefusal
	msg     string
	address netip.Addr
}

func unreachable() *trouble {
	return &trouble{state: state.StorageMissing, refusal: state.SetupUnreachable, msg: "no NFS server answers at its address"}
}

// locate finds the address to mount e from. It has e.op. When it returns an
// address, that one passed every rule, the firewall covers it, and an NFS
// server answered there right now.
func (m *Manager) locate(ctx context.Context, e *entry, spec state.StorageSpec) (netip.Addr, *trouble) {
	around, err := m.around(ctx)
	if err != nil {
		m.o.Log.Warn("network storage", "storage", spec.ID, "err", err)
		return netip.Addr{}, &trouble{state: state.StorageError, msg: "this server's own networks can't be read"}
	}
	answers, problem := m.resolve(ctx, e, spec)
	if len(answers) == 0 {
		t := unreachable()
		t.problem, t.msg = problem, "its name gives no address"
		return netip.Addr{}, t
	}
	if t := judgeAnswers(answers, around, spec.AllowPublic); t != nil {
		m.problem(e, t.problem)
		return netip.Addr{}, t
	}
	m.problem(e, problem)
	at, err := m.choose(ctx, e, spec, answers)
	if err != nil {
		if ctx.Err() == nil {
			m.o.Log.Info("network storage doesn't answer", "storage", spec.ID, "err", err)
		}
		t := unreachable()
		if errors.Is(err, errNFSVersion) {
			t.refusal, t.msg = state.SetupVersion, "it doesn't offer NFS 4"
		}
		return netip.Addr{}, t
	}
	m.mu.Lock()
	m.where(e).trying = at
	m.mu.Unlock()
	if err := m.o.Firewall(ctx); err != nil {
		return netip.Addr{}, &trouble{state: state.StorageError, msg: "the firewall can't keep apps away from it right now"}
	}
	return at, nil
}

func judgeAnswers(answers []netip.Addr, around Around, allowPublic bool) *trouble {
	// One refused address refuses the whole name.
	for _, a := range answers {
		if around.refuses(a) {
			msg := "its address belongs to this server or to a reserved network"
			if state.MeshStorageAddress(a) {
				msg = "its address belongs to a private network like Tailscale, which launchroom uses here as well"
			}
			return &trouble{state: state.StorageMissing, problem: state.ProblemRefusedAddress, refusal: state.SetupAddress, msg: msg, address: a}
		}
	}
	for _, a := range answers {
		// Here an address in Tailscale's range is the user's own network.
		if !allowPublic && !state.PrivateStorageAddress(a) && !state.MeshStorageAddress(a) {
			return &trouble{state: state.StorageMissing, problem: state.ProblemPublicAddress, refusal: state.SetupPublic, msg: "its address is a public one, and nobody confirmed that", address: a}
		}
	}
	return nil
}

func (m *Manager) problem(e *entry, p state.StorageProblem) {
	m.mu.Lock()
	changed := m.where(e).problem != p
	e.net.problem = p
	m.mu.Unlock()
	if changed {
		m.o.OnChange()
	}
}

// resolve returns the addresses of the storage's host. A name that gives none
// right now keeps its last address.
func (m *Manager) resolve(ctx context.Context, e *entry, spec state.StorageSpec) ([]netip.Addr, state.StorageProblem) {
	if a, ok := spec.Host.Addr(); ok {
		return []netip.Addr{a}, ""
	}
	m.mu.Lock()
	p := m.where(e)
	if p.problem == "" && e.state == state.StorageReady && len(p.Answers) > 0 && m.o.Now().Sub(p.asked) < answerFresh {
		defer m.mu.Unlock()
		return slices.Clone(p.Answers), ""
	}
	m.mu.Unlock()
	got, err := m.o.Resolve(ctx, string(spec.Host))
	if err == nil && len(got) > maxAnswers {
		err = fmt.Errorf("%d addresses, at most %d", len(got), maxAnswers)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	p = m.where(e)
	if err != nil || len(got) == 0 {
		m.o.Log.Info("the name of a network storage doesn't resolve", "storage", spec.ID, "err", err)
		if p.Address.IsValid() {
			return []netip.Addr{p.Address}, state.ProblemUnresolved
		}
		return nil, state.ProblemUnresolved
	}
	slices.SortFunc(got, byFamily)
	got = slices.Compact(got)
	changed := !slices.Equal(p.Answers, got)
	p.Answers, p.asked = got, m.o.Now()
	if changed && p.Address.IsValid() {
		m.savePlace(spec.ID, *p)
	}
	return slices.Clone(got), ""
}

// byFamily: IPv4 first, each family in numeric order. The order of the DNS
// answer changes with every question and means nothing.
func byFamily(a, b netip.Addr) int {
	if a.Is4() != b.Is4() {
		if a.Is4() {
			return -1
		}
		return 1
	}
	return a.Compare(b)
}

// choose picks one of the checked answers.
func (m *Manager) choose(ctx context.Context, e *entry, spec state.StorageSpec, answers []netip.Addr) (netip.Addr, error) {
	null := func(a netip.Addr) error { return m.o.NFSNull(ctx, netip.AddrPortFrom(a, uint16(spec.Port))) } //nolint:gosec // 1-65535
	m.mu.Lock()
	current := m.where(e).Address
	inUse := m.elsewhere(spec.ID)
	m.mu.Unlock()
	var last error
	if current.IsValid() && slices.Contains(answers, current) {
		if last = null(current); last == nil {
			m.mu.Lock()
			e.net.silent = 0
			m.mu.Unlock()
			return current, nil
		}
		m.mu.Lock()
		if now := m.o.Now(); e.net.silent == 0 || now.Sub(e.net.heard) >= silentEvery {
			e.net.silent, e.net.heard = e.net.silent+1, now
		}
		stay := e.net.silent < silentChecks
		m.mu.Unlock()
		if stay {
			return netip.Addr{}, last
		}
	}
	// The kernel treats two addresses of one NFS server as one, whichever a
	// mount names. A storage on the same server therefore uses the same one.
	slices.SortStableFunc(answers, func(a, b netip.Addr) int {
		return boolInt(slices.Contains(inUse, b)) - boolInt(slices.Contains(inUse, a))
	})
	for _, a := range answers {
		if a == current {
			continue
		}
		err := null(a)
		if err == nil {
			return a, nil
		}
		if last == nil || errors.Is(err, errNFSVersion) {
			last = err
		}
	}
	return netip.Addr{}, last
}

func boolInt(b bool) int {
	if b {
		return 1
	}
	return 0
}

// elsewhere are the addresses other network storages use. It needs Manager.mu.
func (m *Manager) elsewhere(id state.StorageID) []netip.Addr {
	var out []netip.Addr
	for other, e := range m.entries {
		if other == id || e.spec.Kind != state.StorageNFS {
			continue
		}
		if p := m.where(e); p.Address.IsValid() {
			out = append(out, p.Address)
		}
	}
	return out
}

// Blocked are the addresses and ports the firewall keeps apps away from: all
// addresses every declared network storage has now, and those in Docker
// entries that still exist, so that an earlier address stays blocked until
// nothing can use it any more.
func (m *Manager) Blocked(ctx context.Context) ([]netip.AddrPort, error) {
	vols, err := m.o.Docker.ListVolumes(ctx)
	if err != nil {
		return nil, err
	}
	var out []netip.AddrPort
	for _, v := range vols {
		if s, err := storagevol.ParseOptions(v.Options); err == nil && s.Kind == state.StorageNFS {
			out = append(out, netip.AddrPortFrom(s.Address, uint16(s.Port))) //nolint:gosec // parsed as 1-65535
		}
	}
	ns := m.nodeState()
	m.mu.Lock()
	defer m.mu.Unlock()
	if ns != nil {
		for _, s := range ns.Storages {
			if s.Kind == state.StorageNFS && m.entries[s.ID] == nil {
				m.entries[s.ID] = &entry{spec: s}
			}
		}
	}
	for _, e := range m.entries {
		if e.spec.Kind != state.StorageNFS {
			continue
		}
		out = append(out, e.before...)
		for _, a := range m.where(e).all() {
			out = append(out, netip.AddrPortFrom(a, uint16(e.spec.Port))) //nolint:gosec // validated
		}
	}
	slices.SortFunc(out, netip.AddrPort.Compare)
	return slices.Compact(out), nil
}

// shape is the driver options of e's volumes now. It needs Manager.mu.
func (m *Manager) shape(e *entry) storagevol.Shape {
	if e.spec.Kind != state.StorageNFS {
		return storagevol.ShapeOf(&e.spec)
	}
	return storagevol.ShapeAt(&e.spec, m.where(e).Address)
}

func (m *Manager) options(e *entry) map[string]string {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.shape(e).Options()
}

// Outdated reports whether a volume on a network storage names an address
// the storage no longer has. A container that isn't running has to be made
// again then, because it keeps the volume from being replaced.
func (m *Manager) Outdated(v docker.Volume) bool {
	s, err := storagevol.ParseOptions(v.Options)
	if err != nil || s.Kind != state.StorageNFS {
		return false
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	e := m.entries[v.Storage()]
	return e != nil && e.spec.Kind == s.Kind && m.where(e).Address.IsValid() && m.where(e).Address != s.Address
}

// renew replaces a service's volume that names an earlier address, unless a
// container still refers to it. The volume holds no data. While one runs, the
// share is mounted at the old address, and that one has to answer.
func (m *Manager) renew(ctx context.Context, e *entry, name string) error {
	m.mu.Lock()
	spec := e.spec
	m.mu.Unlock()
	if spec.Kind != state.StorageNFS {
		return nil
	}
	v, ok, err := m.volume(ctx, name)
	if err != nil || !ok || !m.Outdated(v) {
		return err
	}
	if err := docker.CheckVolumePlace(v, &spec); err != nil {
		return err
	}
	used, err := m.inUse(ctx, name, false)
	if err != nil {
		return err
	}
	if used {
		s, _ := storagevol.ParseOptions(v.Options)
		if m.o.NFSNull(ctx, netip.AddrPortFrom(s.Address, uint16(s.Port))) != nil { //nolint:gosec // parsed as 1-65535
			return &NotReadyError{
				Storage: spec.ID, State: state.StorageMissing, Code: state.FailureStorageMissing,
				Message: "waiting for its network storage: it has another address now, and an earlier container still uses the old one",
			}
		}
		return nil
	}
	if err := m.o.Docker.RemoveVolume(ctx, name); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return err
	}
	return m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: v.Labels, Options: m.options(e)})
}

// answers asks the NFS server of a storage right before something mounts it.
func (m *Manager) answers(ctx context.Context, id state.StorageID) error {
	m.mu.Lock()
	e := m.entries[id]
	if e == nil || e.spec.Kind != state.StorageNFS {
		m.mu.Unlock()
		return nil
	}
	spec, at := e.spec, m.where(e).Address
	m.mu.Unlock()
	if !at.IsValid() || m.o.NFSNull(ctx, netip.AddrPortFrom(at, uint16(spec.Port))) != nil { //nolint:gosec // validated
		return notReady(&spec, state.StorageMissing, unreachable().msg)
	}
	return nil
}

// mountable is answers for every place a data helper mounts.
func (m *Manager) mountable(ctx context.Context, h storagevol.Helper) error {
	for _, p := range []*storagevol.Place{h.Source, h.Target} {
		if p != nil && p.Storage != "" {
			if err := m.answers(ctx, p.Storage); err != nil {
				return err
			}
		}
	}
	return nil
}

// run is Tools.Run for a data helper.
func (m *Manager) run(ctx context.Context, h storagevol.Helper, progress func(state.CopyProgress)) (storagevol.Line, error) {
	if err := m.mountable(ctx, h); err != nil {
		return storagevol.Line{}, err
	}
	return m.o.Tools.Run(ctx, h, progress)
}

// attached is Tools.Attached for a data helper.
func (m *Manager) attached(ctx context.Context, h storagevol.Helper, in io.Reader, each func(storagevol.Line) error) (storagevol.Line, error) {
	if err := m.mountable(ctx, h); err != nil {
		return storagevol.Line{}, err
	}
	return m.o.Tools.Attached(ctx, h, in, each)
}

// beside does work on a remote storage next to the watch loop, one piece of
// each kind at a time: a share that doesn't answer keeps it for a while, and
// the other storages must not wait for that.
func (m *Manager) beside(e *entry, kind string, work func()) (done <-chan struct{}) {
	ch := make(chan struct{})
	m.mu.Lock()
	defer m.mu.Unlock()
	if e.busy[kind] {
		close(ch)
		return ch
	}
	if e.busy == nil {
		e.busy = map[string]bool{}
	}
	e.busy[kind] = true
	m.jobs.Add(1)
	go func() {
		defer m.jobs.Done()
		defer close(ch)
		work()
		m.mu.Lock()
		delete(e.busy, kind)
		m.mu.Unlock()
	}()
	return ch
}

// hangs says whether an earlier look at a remote storage still hangs in
// Docker. A second one would hang as well and leave one more process nobody
// can end. Docker carries out the removal once the share is back.
func (m *Manager) hangs(ctx context.Context, id state.StorageID) (bool, error) {
	cs, err := m.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return false, err
	}
	for _, c := range docker.VolumeUsers(cs, names.StorageVolume(id)) {
		if m.o.Now().Sub(c.Created) < hungAfter {
			continue // another look that is going on right now
		}
		rctx, cancel := context.WithTimeout(ctx, hungRemove)
		err := m.o.Docker.RemoveContainer(rctx, c.ID)
		cancel()
		if err != nil && !errors.Is(err, docker.ErrNotFound) {
			return true, nil
		}
	}
	return false, nil
}

const (
	// hungAfter is longer than any look takes. An earlier one that is this
	// old hangs; after the share is back Docker needs up to 30 s to end it.
	hungAfter  = 45 * time.Second
	hungRemove = 5 * time.Second
	// checkTimeout is for a few small files.
	checkTimeout = time.Minute
)

const checkPurpose = "storage-check"

// checkShare tries on a folder of its own what services need from a share.
// A share the server mounted is set up anyway, because it may already work
// for what the user wants with it.
func (m *Manager) checkShare(ctx context.Context, e *entry, spec state.StorageSpec) (*state.StorageChecks, error) {
	name := names.StorageThrowaway(spec.ID, checkPurpose+":"+string(m.o.Server))
	if !m.take(name) {
		return nil, errors.New("the storage is already used for the same kind of work")
	}
	defer m.released(name)
	b, err := setupTar(name, nil, nil, nil, m.o.Now())
	if err != nil {
		return nil, err
	}
	if err := m.answers(ctx, spec.ID); err != nil {
		return nil, refuseSetup(state.SetupUnreachable, err.Error())
	}
	if err := m.upload(ctx, spec, b); err != nil {
		if r := uploadRefusal(err); r != "" && spec.Kind == state.StorageNFS {
			m.o.Log.Info("network storage refused a folder", "storage", spec.ID, "err", err)
			return nil, refuseSetup(r, refusedWork(r))
		}
		return nil, fmt.Errorf("write to the storage: %w", err)
	}
	labels := docker.ManagedLabels(string(m.o.Server))
	labels[names.LabelStorage], labels[names.LabelHelper] = string(spec.ID), checkPurpose
	if err := m.o.Docker.RemoveVolume(ctx, name); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return nil, err
	}
	if err := m.o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: name, Labels: labels, Options: m.options(e)}); err != nil {
		return nil, err
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), removeTimeout)
		defer cancel()
		if err := m.o.Docker.RemoveVolume(rctx, name); err != nil && !errors.Is(err, docker.ErrNotFound) {
			m.o.Log.Warn("throwaway volume not removed", "volume", name, "err", err)
		}
	}()
	cctx, cancel := context.WithTimeout(ctx, checkTimeout)
	defer cancel()
	l, err := m.run(cctx, storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbCheck}, Target: &storagevol.Place{Name: name, Storage: spec.ID},
	}, nil)
	switch {
	case err != nil:
		return nil, err
	case l.Check == nil:
		return nil, storagevol.ErrNoResult
	}
	if len(l.Check.Failed) > 0 {
		m.o.Log.Info("a storage failed its check", "storage", spec.ID, "failed", l.Check.Failed, "message", l.Check.Message)
		if spec.Kind == state.StorageNFS {
			return nil, refuseSetup(l.Check.Failed[0], refusedWork(l.Check.Failed[0]))
		}
	}
	return &state.StorageChecks{Xattr: l.Check.Xattr, Lock: l.Check.Lock, Warnings: l.Check.Failed}, nil
}

func refusedWork(r state.StorageSetupRefusal) string {
	switch r {
	case state.SetupOwner:
		return "files can't be given to other users there"
	case state.SetupSync:
		return "it didn't confirm a write"
	}
	return "it can't be written"
}

// uploadRefusal reads why Docker couldn't unpack a folder on a share. Setting
// the folder's owner is a call of its own with its own error.
func uploadRefusal(err error) state.StorageSetupRefusal {
	msg := strings.ToLower(err.Error())
	switch {
	case strings.Contains(msg, "chown") || strings.Contains(msg, "operation not permitted"):
		return state.SetupOwner
	case strings.Contains(msg, "read-only file system"), strings.Contains(msg, "permission denied"):
		return state.SetupNotWritable
	}
	return ""
}

// mountRefusal reads what Docker says about a failed NFS mount. Only an NFS
// server that answered gives a reason; everything else stays "unreachable".
func mountRefusal(err error) state.StorageSetupRefusal {
	msg := strings.ToLower(err.Error())
	i := strings.LastIndex(msg, ": ")
	reason := strings.TrimSpace(msg[i+1:])
	switch reason {
	case "permission denied", "operation not permitted", "no such file or directory", "access denied by server":
		return state.SetupDenied
	case "protocol not supported", "protonosupport", "operation not supported", "invalid argument":
		return state.SetupVersion
	}
	return state.SetupUnreachable
}
