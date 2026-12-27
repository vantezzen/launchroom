package storage

import (
	"encoding/json"
	"errors"
	"io/fs"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/atomicfile"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// ---- A database that was taken over (docs/03 §14, contract-2 §3.8) ----
//
// The one case in which launchroomd stops a container because of its storage:
// a person said this server is off and moved a database on a shared storage
// to another one, but its container still runs here. Two servers writing one
// database destroy it. In doubt nothing is stopped.

const (
	// takeoverEvery is how often the other servers' files are read while
	// this server has a database's claim.
	takeoverEvery = 60 * time.Second
	// takeoverAgain is how far apart two looks that say the same must be.
	takeoverAgain = 5 * time.Second
	// takeoverFresh: a look older than this proves nothing any more.
	takeoverFresh = 90 * time.Second
)

// Taken is a database volume another server took over.
type Taken struct {
	state.VolumeTakeover
	Way state.TakeoverWay
}

// held is the exclusive claim this server had for a database, with the
// highest epoch: a dashboard restored from a backup sends lower ones, which
// must not make a claim from an earlier takeover count again.
type held struct {
	Volume  state.VolumeID  `json:"volume"`
	Storage state.StorageID `json:"storage"`
	Epoch   int64           `json:"epoch"`
}

// suspicion is another server's claim that names this one as its source.
type suspicion struct {
	by    state.ServerID
	epoch int64
	at    time.Time
	sure  bool // a second look said the same
}

// databaseClaim: this server uses the volume alone, for a managed database,
// on a storage other servers reach.
func databaseClaim(ns *state.NodeState, v state.VolumeSpec) bool {
	st := ns.Storage(v.Storage)
	return st != nil && shared(*st) && v.Claim != nil && v.Claim.Mode == state.ClaimExclusive && v.Claim.Database
}

// TakenOver returns the volumes whose containers have to go. vols are the
// Docker volumes of this server.
func (m *Manager) TakenOver(ns *state.NodeState, vols []docker.Volume) []Taken {
	have := map[state.HostName]docker.Volume{}
	for _, v := range vols {
		have[state.HostName(v.Name)] = v
	}
	here := func(name state.HostName, id state.VolumeID, on state.StorageID) bool {
		v, ok := have[name]
		return ok && v.Storage() == on && v.Labels[names.LabelVolume] == string(id)
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	m.rememberClaims(ns, have)
	var out []Taken
	// From the dashboard: signed, newer and about this server (checked when
	// it arrived).
	for _, t := range ns.TakenOver {
		had, ok := m.held[t.Name]
		st := ns.Storage(t.Storage)
		switch {
		case !ok || had.Volume != t.Volume || had.Storage != t.Storage || t.Epoch <= had.Epoch:
		case t.By == m.o.Server || st == nil || !shared(*st) || !here(t.Name, t.Volume, t.Storage):
		case slices.ContainsFunc(ns.Volumes, func(v state.VolumeSpec) bool { return v.ID == t.Volume || v.Name == t.Name }):
		default:
			out = append(out, Taken{VolumeTakeover: t, Way: state.TakeoverByDashboard})
		}
	}
	// From the storage, when the dashboard can't be reached.
	for _, v := range ns.Volumes {
		if !databaseClaim(ns, v) || !here(v.Name, v.ID, v.Storage) {
			continue
		}
		e := m.entries[v.Storage]
		if e == nil || e.state != state.StorageReady || m.o.Now().Sub(e.at) > takeoverFresh {
			continue
		}
		s, ok := e.taken[v.Name]
		if !ok || !s.sure || s.epoch <= m.held[v.Name].Epoch || slices.Contains(ns.GoneServers, s.by) {
			continue
		}
		out = append(out, Taken{
			VolumeTakeover: state.VolumeTakeover{Volume: v.ID, Name: v.Name, Storage: v.Storage, Epoch: s.epoch, By: s.by}, Way: state.TakeoverByStorage,
		})
	}
	return out
}

// judgeTakeovers looks for claims that name this server as their source. It
// runs after every look at a storage; sure is true when one became certain.
func (m *Manager) judgeTakeovers(e *entry) (sure bool) {
	ns := m.nodeState()
	m.mu.Lock()
	defer m.mu.Unlock()
	before := e.taken
	e.taken = nil
	if ns == nil || e.state != state.StorageReady || ns.Storage(e.spec.ID) == nil || *ns.Storage(e.spec.ID) != e.spec {
		return false
	}
	for _, v := range ns.Volumes {
		if v.Storage != e.spec.ID || !databaseClaim(ns, v) {
			continue
		}
		found := suspicion{at: m.o.Now()}
		for _, server := range slices.Sorted(maps.Keys(e.files)) {
			c := claimOn(e.files[server], string(v.Name))
			if server == m.o.Server || c == nil || slices.Contains(ns.GoneServers, server) || c.Volume != v.ID ||
				c.Mode != state.ClaimExclusive || c.TakeoverFrom != m.o.Server || c.Epoch <= v.Claim.Epoch || c.Epoch <= found.epoch {
				continue
			}
			found.by, found.epoch = server, c.Epoch
		}
		if found.by == "" {
			continue
		}
		if b, ok := before[v.Name]; ok && b.by == found.by && b.epoch == found.epoch {
			found.at, found.sure = b.at, b.sure || m.o.Now().Sub(b.at) >= takeoverAgain
			sure = sure || found.sure && !b.sure
		}
		if e.taken == nil {
			e.taken = map[state.HostName]suspicion{}
		}
		e.taken[v.Name] = found
	}
	return sure
}

// takeoverDue: the others' files have to be read again. It needs Manager.mu.
func (m *Manager) takeoverDue(ns *state.NodeState, e *entry) bool {
	age := m.o.Now().Sub(e.at)
	for _, s := range e.taken {
		if !s.sure && age >= takeoverAgain {
			return true
		}
	}
	return age >= takeoverEvery && slices.ContainsFunc(ns.Volumes, func(v state.VolumeSpec) bool {
		return v.Storage == e.spec.ID && databaseClaim(ns, v) && claimOn(e.files[m.o.Server], string(v.Name)) != nil
	})
}

func (m *Manager) isTaken(e *entry, name state.HostName) bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	return e.taken[name].sure
}

func (m *Manager) heldPath() string { return filepath.Join(m.o.Dir, "storage-claims.json") }

// rememberClaims keeps the claims this server last had for databases: once a
// volume left the desired state, nothing else says which epoch it had. It
// needs Manager.mu.
func (m *Manager) rememberClaims(ns *state.NodeState, have map[state.HostName]docker.Volume) {
	if m.held == nil {
		m.held = map[state.HostName]held{}
		b, err := os.ReadFile(m.heldPath())
		if err == nil {
			err = json.Unmarshal(b, &m.held)
		}
		if err != nil && !errors.Is(err, fs.ErrNotExist) {
			m.o.Log.Warn("the claims this server had can't be read", "err", err)
			m.held = map[state.HostName]held{}
		}
	}
	next := maps.Clone(m.held)
	declared := map[state.HostName]bool{}
	for _, v := range ns.Volumes {
		declared[v.Name] = true
		if databaseClaim(ns, v) {
			h := held{Volume: v.ID, Storage: v.Storage, Epoch: v.Claim.Epoch}
			if had := next[v.Name]; had.Volume == h.Volume && had.Storage == h.Storage {
				h.Epoch = max(h.Epoch, had.Epoch)
			}
			next[v.Name] = h
		} else {
			delete(next, v.Name)
		}
	}
	maps.DeleteFunc(next, func(n state.HostName, _ held) bool { _, ok := have[n]; return !declared[n] && !ok })
	if maps.Equal(next, m.held) {
		return
	}
	m.held = next
	b, err := json.Marshal(next)
	if err == nil {
		err = atomicfile.Write(m.heldPath(), b, 0o600)
	}
	if err != nil {
		m.o.Log.Warn("the claims this server had weren't saved", "err", err)
	}
}
