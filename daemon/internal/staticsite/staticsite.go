// Package staticsite keeps the static sites an edge serves without a
// container (D149, docs/05 §4.3): it copies each site's build output out of
// its image into the static volume, adds compressed copies, reports how far
// it got and deletes the sites NodeState no longer lists.
//
// The static volume (names.StaticVolume) is mounted in launchroomd's own
// container (Options.Dir, LR_STATIC_DIR) and read-only in Caddy's
// (names.CaddyStaticMount). Files are read from the image through a
// container that is created and never started (dockerd-guard's static
// helper class): the Engine API's archive endpoint streams the folder, the
// way volume backups read a volume (D31).
//
// Layout of the volume:
//
//	.volume-id           random token: Caddy's mount is checked against it
//	sites/<id>/files/    the site, served by Caddy
//	sites/<id>/site.json what was copied (id, image, root, counts)
//	tmp/<id>-<n>/        a copy in progress, renamed into sites/ when done
package staticsite

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/moby/moby/api/types/container"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Docker is what the manager needs of the Engine.
type Docker interface {
	ListContainers(ctx context.Context, labels map[string]string) ([]docker.Container, error)
	CreateContainer(ctx context.Context, cc *docker.ContainerCreate) (string, error)
	RemoveContainer(ctx context.Context, id string) error
	CreateVolume(ctx context.Context, v docker.VolumeCreate) error
	ImagePresent(ctx context.Context, ref string) (bool, error)
	PullImage(ctx context.Context, ref string) error
	StreamFromContainer(ctx context.Context, id, src string) (io.ReadCloser, error)
}

// Defaults.
const (
	// DefaultDir is where the install's compose file mounts the static
	// volume in launchroomd's container.
	DefaultDir = "/static"
	// MinFreeMB is the disk a copy leaves free; it stops below it.
	MinFreeMB = 512
	// copyTimeout bounds one site's pull and copy.
	copyTimeout = 15 * time.Minute
	// unlistedGrace keeps a site that left NodeState that long, so Caddy
	// has loaded the routes without it before its files go.
	unlistedGrace = 2 * time.Minute
	// retryFirst and retryMax are the backoff of a failed copy.
	retryFirst = 30 * time.Second
	retryMax   = 30 * time.Minute
	tokenFile  = ".volume-id"
	metaFile   = "site.json"
)

// Options configures a Manager.
type Options struct {
	ServerID string
	Docker   Docker
	// Dir is the static volume as launchroomd sees it ("" = DefaultDir).
	Dir string
	// FreeMB returns the free disk of the filesystem holding path (ok=false:
	// unknown, the copy goes on and the limits still apply).
	FreeMB func(path string) (int64, bool)
	// OnChange is called (non-blocking) when a site became ready or failed:
	// routes and the report should follow.
	OnChange func()
	// Grace is how long a site that left NodeState is kept (default 2 min).
	Grace time.Duration
	Log   *slog.Logger
	Now   func() time.Time
}

// site is the manager's view of one site.
type site struct {
	spec     state.StaticSiteSpec
	status   state.StaticSiteStatus
	attempts int
	nextTry  time.Time
	// unlisted is when the site left NodeState (zero: listed).
	unlisted time.Time
}

// Manager keeps the static sites of the current NodeState on disk.
type Manager struct {
	o     Options
	token string

	mu    sync.Mutex
	sites map[state.StaticSiteID]*site
	// listed: SetSites was called at least once (nothing is deleted before:
	// launchroomd may start before it has a NodeState).
	listed bool
	kick   chan struct{}
}

// meta is site.json.
type meta struct {
	ID          state.StaticSiteID  `json:"id"`
	Image       state.ImageRef      `json:"image"`
	Root        state.ContainerPath `json:"root"`
	Files       int                 `json:"files"`
	Bytes       int64               `json:"bytes"`
	ExtractedAt time.Time           `json:"extractedAt"`
}

// New prepares the static volume: it creates the volume when launchroomd
// runs beside its Docker daemon (dev, tests; the install's compose file
// creates it otherwise), writes the volume token once, removes copies an
// earlier run left unfinished and picks up the sites already on disk. It
// returns an error when the folder is unusable: then there are no static
// sites on this server (the feature edgeStatic is not announced).
func New(ctx context.Context, o Options) (*Manager, error) {
	if o.Dir == "" {
		o.Dir = DefaultDir
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Grace <= 0 {
		o.Grace = unlistedGrace
	}
	if _, err := os.Stat(o.Dir); errors.Is(err, os.ErrNotExist) && o.Docker != nil {
		labels := docker.ManagedLabels(o.ServerID)
		labels[names.LabelVolume] = "static"
		if err := o.Docker.CreateVolume(ctx, docker.VolumeCreate{Name: names.StaticVolume, Labels: labels}); err != nil {
			return nil, fmt.Errorf("staticsite: create the static volume: %w", err)
		}
	}
	for _, d := range []string{"sites", "tmp"} {
		if err := os.MkdirAll(filepath.Join(o.Dir, d), 0o755); err != nil { //nolint:gosec // Caddy reads it
			return nil, fmt.Errorf("staticsite: %w", err)
		}
	}
	token, err := readOrWriteToken(filepath.Join(o.Dir, tokenFile))
	if err != nil {
		return nil, fmt.Errorf("staticsite: %w", err)
	}
	tmp := filepath.Join(o.Dir, "tmp")
	if entries, err := os.ReadDir(tmp); err == nil {
		for _, e := range entries {
			_ = os.RemoveAll(filepath.Join(tmp, e.Name()))
		}
	}
	m := &Manager{o: o, token: token, sites: map[state.StaticSiteID]*site{}, kick: make(chan struct{}, 1)}
	m.scan()
	return m, nil
}

func readOrWriteToken(p string) (string, error) {
	if raw, err := os.ReadFile(p); err == nil { //nolint:gosec // our own file
		if t := strings.TrimSpace(string(raw)); len(t) == 32 {
			return t, nil
		}
	}
	b := make([]byte, 16)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	t := hex.EncodeToString(b)
	if err := os.WriteFile(p, []byte(t+"\n"), 0o644); err != nil { //nolint:gosec // Caddy reads it through its mount
		return "", err
	}
	return t, nil
}

// scan picks up the sites a previous run finished.
func (m *Manager) scan() {
	entries, err := os.ReadDir(filepath.Join(m.o.Dir, "sites"))
	if err != nil {
		return
	}
	for _, e := range entries {
		id := state.StaticSiteID(e.Name())
		md, ok := m.readMeta(id)
		if !ok {
			_ = os.RemoveAll(filepath.Join(m.o.Dir, "sites", e.Name()))
			continue
		}
		m.sites[id] = &site{
			spec:   state.StaticSiteSpec{ID: id, Image: md.Image, Root: md.Root},
			status: state.StaticSiteStatus{ID: id, State: state.StaticSiteReady, Files: md.Files, Bytes: md.Bytes},
		}
	}
}

func (m *Manager) readMeta(id state.StaticSiteID) (meta, bool) {
	if id.Validate() != nil {
		return meta{}, false
	}
	raw, err := os.ReadFile(filepath.Join(m.o.Dir, "sites", string(id), metaFile)) //nolint:gosec // id is validated
	if err != nil {
		return meta{}, false
	}
	var md meta
	if json.Unmarshal(raw, &md) != nil || md.ID != id || state.StaticSiteIDFor(md.Image, md.Root) != id {
		return meta{}, false
	}
	return md, true
}

// Token is the volume token Caddy's mount must show (CaddyStaticMount/.volume-id).
func (m *Manager) Token() string { return m.token }

// TokenFile is the token's path inside Caddy's container.
const TokenFile = names.CaddyStaticMount + "/" + tokenFile

// Root is the folder Caddy serves a ready site from ("", false: not ready).
func (m *Manager) Root(id state.StaticSiteID) (string, bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.sites[id]
	if !ok || s.status.State != state.StaticSiteReady {
		return "", false
	}
	return path.Join(names.CaddyStaticMount, "sites", string(id), "files"), true
}

// SetSites makes specs the sites to keep (NodeState.staticSites; already
// validated). New ones are copied in the background; sites that left the
// list are deleted after a grace period.
func (m *Manager) SetSites(specs []state.StaticSiteSpec) {
	now := m.o.Now()
	m.mu.Lock()
	want := make(map[state.StaticSiteID]bool, len(specs))
	for _, sp := range specs {
		want[sp.ID] = true
		s, ok := m.sites[sp.ID]
		if !ok {
			m.sites[sp.ID] = &site{spec: sp, status: state.StaticSiteStatus{ID: sp.ID, State: state.StaticSitePending}}
			continue
		}
		s.spec.Service = sp.Service
		s.unlisted = time.Time{}
	}
	for id, s := range m.sites {
		if !want[id] && s.unlisted.IsZero() {
			s.unlisted = now
		}
	}
	m.listed = true
	m.mu.Unlock()
	m.Kick()
}

// Kick wakes the worker.
func (m *Manager) Kick() {
	select {
	case m.kick <- struct{}{}:
	default:
	}
}

// Status is Report.staticSites: the listed sites, sorted by id.
func (m *Manager) Status() []state.StaticSiteStatus {
	m.mu.Lock()
	defer m.mu.Unlock()
	var out []state.StaticSiteStatus
	for _, s := range m.sites {
		if s.unlisted.IsZero() && m.listed {
			out = append(out, s.status)
		}
	}
	slices.SortFunc(out, func(a, b state.StaticSiteStatus) int { return strings.Compare(string(a.ID), string(b.ID)) })
	return out
}

// Run copies pending sites one at a time and deletes unlisted ones until
// ctx ends.
func (m *Manager) Run(ctx context.Context) {
	m.sweepHelpers(ctx)
	t := time.NewTicker(10 * time.Second)
	defer t.Stop()
	for {
		m.collect()
		for ctx.Err() == nil {
			sp, ok := m.next()
			if !ok {
				break
			}
			m.copy(ctx, sp)
		}
		select {
		case <-ctx.Done():
			return
		case <-m.kick:
		case <-t.C:
		}
	}
}

// next is the next site due for a copy.
func (m *Manager) next() (state.StaticSiteSpec, bool) {
	now := m.o.Now()
	m.mu.Lock()
	defer m.mu.Unlock()
	var ids []state.StaticSiteID
	for id, s := range m.sites {
		if s.unlisted.IsZero() && s.status.State != state.StaticSiteReady && !now.Before(s.nextTry) {
			ids = append(ids, id)
		}
	}
	if len(ids) == 0 {
		return state.StaticSiteSpec{}, false
	}
	slices.Sort(ids)
	return m.sites[ids[0]].spec, true
}

// collect deletes the sites unlisted for longer than the grace period.
func (m *Manager) collect() {
	now := m.o.Now()
	m.mu.Lock()
	var gone []state.StaticSiteID
	for id, s := range m.sites {
		if m.listed && !s.unlisted.IsZero() && now.Sub(s.unlisted) >= m.o.Grace {
			gone = append(gone, id)
			delete(m.sites, id)
		}
	}
	m.mu.Unlock()
	for _, id := range gone {
		if err := os.RemoveAll(filepath.Join(m.o.Dir, "sites", string(id))); err != nil {
			m.o.Log.Warn("could not delete a static site's files", "site", id, "err", err)
			continue
		}
		m.o.Log.Info("deleted a static site's files", "site", id)
	}
}

// copy pulls and copies one site and records the outcome.
func (m *Manager) copy(ctx context.Context, sp state.StaticSiteSpec) {
	ctx, cancel := context.WithTimeout(ctx, copyTimeout)
	defer cancel()
	start := m.o.Now()
	c, err := m.extract(ctx, sp)
	m.mu.Lock()
	s, ok := m.sites[sp.ID]
	if !ok {
		m.mu.Unlock()
		return
	}
	if err != nil {
		s.attempts++
		wait := retryFirst << min(s.attempts-1, 6)
		s.nextTry = m.o.Now().Add(min(wait, retryMax))
		f := failureOf(err)
		s.status = state.StaticSiteStatus{ID: sp.ID, State: state.StaticSiteFailed, Failure: f, Message: state.Clip(message(f, err), 1024)}
		m.mu.Unlock()
		m.o.Log.Warn("static site not copied", "site", sp.ID, "service", sp.Service, "failure", f, "err", err, "retryIn", min(wait, retryMax))
	} else {
		s.attempts = 0
		s.status = state.StaticSiteStatus{ID: sp.ID, State: state.StaticSiteReady, Files: c.Files, Bytes: c.Bytes}
		m.mu.Unlock()
		m.o.Log.Info("static site copied", "site", sp.ID, "service", sp.Service, "files", c.Files, "bytes", c.Bytes,
			"skipped", c.Skipped, "took", m.o.Now().Sub(start).Round(time.Millisecond))
	}
	if m.o.OnChange != nil {
		m.o.OnChange()
	}
}

// extract does the work of one copy.
func (m *Manager) extract(ctx context.Context, sp state.StaticSiteSpec) (counts, error) {
	if state.StaticSiteIDFor(sp.Image, sp.Root) != sp.ID {
		return counts{}, errors.New("the site id doesn't match its image and folder")
	}
	if err := m.free(); err != nil {
		return counts{}, err
	}
	present, err := m.o.Docker.ImagePresent(ctx, string(sp.Image))
	if err != nil {
		return counts{}, imageError{err}
	}
	if !present {
		if err := m.o.Docker.PullImage(ctx, string(sp.Image)); err != nil {
			return counts{}, imageError{err}
		}
	}
	labels := docker.ManagedLabels(m.o.ServerID)
	labels[names.LabelHelper] = names.HelperStatic
	hc := policy.BaseHostConfig()
	hc.NetworkMode = "none"
	id, err := m.o.Docker.CreateContainer(ctx, &docker.ContainerCreate{
		Name:       names.StaticHelper(),
		Config:     &container.Config{Image: string(sp.Image), Labels: labels, NetworkDisabled: true},
		HostConfig: hc,
	})
	if err != nil {
		return counts{}, imageError{err}
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		_ = m.o.Docker.RemoveContainer(rctx, id)
	}()
	rc, err := m.o.Docker.StreamFromContainer(ctx, id, string(sp.Root))
	if err != nil {
		if errors.Is(err, docker.ErrNotFound) {
			return counts{}, errNoRoot
		}
		return counts{}, imageError{err}
	}
	defer func() { _ = rc.Close() }()

	staging, err := os.MkdirTemp(filepath.Join(m.o.Dir, "tmp"), string(sp.ID)+"-")
	if err != nil {
		return counts{}, err
	}
	keep := false
	defer func() {
		if !keep {
			_ = os.RemoveAll(staging)
		}
	}()
	files := filepath.Join(staging, "files")
	if err := os.Mkdir(files, 0o755); err != nil { //nolint:gosec // Caddy reads it
		return counts{}, err
	}
	lim := limits{MaxBytes: state.MaxStaticSiteBytes, MaxFiles: state.MaxStaticSiteFiles, Free: m.free}
	c, err := extract(rc, files, lim)
	if err != nil {
		return c, err
	}
	if err := precompress(files, &c, lim); err != nil {
		return c, err
	}
	raw, err := json.Marshal(meta{ID: sp.ID, Image: sp.Image, Root: sp.Root, Files: c.Files, Bytes: c.Bytes, ExtractedAt: m.o.Now().UTC()})
	if err != nil {
		return c, err
	}
	if err := os.WriteFile(filepath.Join(staging, metaFile), raw, 0o644); err != nil { //nolint:gosec // see above
		return c, err
	}
	final := filepath.Join(m.o.Dir, "sites", string(sp.ID))
	_ = os.RemoveAll(final)
	if err := os.Rename(staging, final); err != nil {
		return c, err
	}
	keep = true
	return c, nil
}

// free fails with errDisk when less than MinFreeMB is left.
func (m *Manager) free() error {
	if m.o.FreeMB == nil {
		return nil
	}
	if mb, ok := m.o.FreeMB(m.o.Dir); ok && mb < MinFreeMB {
		return errDisk
	}
	return nil
}

// sweepHelpers removes helpers an interrupted copy left behind.
func (m *Manager) sweepHelpers(ctx context.Context) {
	cs, err := m.o.Docker.ListContainers(ctx, map[string]string{names.LabelHelper: names.HelperStatic})
	if err != nil {
		return
	}
	for _, c := range cs {
		_ = m.o.Docker.RemoveContainer(ctx, c.ID)
	}
}

// imageError marks a failure to get at the image's files.
type imageError struct{ err error }

func (e imageError) Error() string { return e.err.Error() }
func (e imageError) Unwrap() error { return e.err }

func failureOf(err error) state.StaticSiteFailure {
	var ie imageError
	switch {
	case errors.Is(err, errTooLarge):
		return state.StaticFailureTooLarge
	case errors.Is(err, errTooManyFiles):
		return state.StaticFailureTooManyFiles
	case errors.Is(err, errDisk):
		return state.StaticFailureDisk
	case errors.Is(err, errNoRoot):
		return state.StaticFailureNoRoot
	case errors.As(err, &ie):
		return state.StaticFailureImage
	}
	return state.StaticFailureInternal
}

// message is Report.staticSites[].message: the cause for people (no
// paths of this server beyond the site's own folder).
func message(f state.StaticSiteFailure, err error) string {
	switch f {
	case state.StaticFailureTooLarge, state.StaticFailureTooManyFiles, state.StaticFailureDisk, state.StaticFailureNoRoot:
		s := err.Error()
		return strings.ToUpper(s[:1]) + s[1:] + "."
	}
	return err.Error()
}
