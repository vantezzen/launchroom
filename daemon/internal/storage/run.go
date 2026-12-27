package storage

import (
	"bytes"
	"cmp"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"maps"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Tools runs the storage helpers (docs/09 §6.7).
type Tools interface {
	// Run runs a helper to its end and returns its result. The container is
	// gone when Run returns, also after a cancel.
	Run(ctx context.Context, h storagevol.Helper, progress func(state.CopyProgress)) (storagevol.Line, error)
	// Upload writes a tar into a storage through the setup helper, which is
	// never started.
	Upload(ctx context.Context, h storagevol.Helper, tar []byte) error
	// Attached runs a helper that prints or takes a list of files and returns
	// its result: in is the list it takes (or nil), each gets every line
	// before the result.
	Attached(ctx context.Context, h storagevol.Helper, in io.Reader, each func(storagevol.Line) error) (storagevol.Line, error)
	// Sweep removes helpers no running call belongs to.
	Sweep(ctx context.Context)
	// SweepProbes removes only probes that were left behind.
	SweepProbes(ctx context.Context)
}

// HelperDocker is what the helpers need from Docker (docker.Engine).
type HelperDocker interface {
	docker.Client
	HelperOutput(ctx context.Context, id string, fn func(line []byte)) error
	HelperAttached(ctx context.Context, id string, in io.Reader, fn func(line []byte) error) error
	CopyAsRoot(ctx context.Context, id, dst string, tar io.Reader) error
}

const removeTimeout = 30 * time.Second

// probeLeftover is how long a probe of somebody else has to be there before it
// counts as left behind. dockerd-guard runs its own for 20 s and has 10 s more
// to remove them.
const probeLeftover = 3 * time.Minute

// Runner is Tools over Docker.
type Runner struct {
	Docker HelperDocker
	Server state.ServerID
	// Digest is the pinned digest of the storage tools image ("" = none).
	Digest string
	Log    *slog.Logger
	// LeftoverAfter replaces probeLeftover (tests).
	LeftoverAfter time.Duration

	mu     sync.Mutex
	active map[string]bool
	pull   sync.Mutex
	failed pullFailure // under pull
	sweep  sync.Mutex
	// probes: when this launchroomd first saw a probe it didn't start, under
	// sweep. Not Docker's creation time: that is the server's clock, which can
	// jump, and this only counts time that passed.
	probes map[string]time.Time
}

// pullRetry: every check of every disk needs the image, so a registry that
// refuses isn't asked again at once.
const pullRetry = 30 * time.Second

type pullFailure struct {
	at  time.Time
	err error
}

// ErrNoImage means this build has no storage tools image.
var ErrNoImage = errors.New("this launchroomd has no storage tools image")

func (r *Runner) image(ctx context.Context) (state.ImageRef, error) {
	if r.Digest == "" {
		return "", ErrNoImage
	}
	ref := names.StorageToolsImage + "@" + r.Digest
	r.pull.Lock()
	defer r.pull.Unlock()
	ok, err := r.Docker.ImagePresent(ctx, ref)
	if err != nil {
		return "", err
	}
	if !ok {
		if r.failed.err != nil && time.Since(r.failed.at) < pullRetry {
			return "", r.failed.err
		}
		if err := r.Docker.PullImage(ctx, ref); err != nil {
			err = fmt.Errorf("launchroom's storage tools can't be downloaded: %w", err)
			if ctx.Err() == nil {
				r.failed = pullFailure{at: time.Now(), err: err}
			}
			return "", err
		}
	}
	return state.ImageRef(ref), nil
}

// Prepare pulls the image, so the first check doesn't time out on it.
func (r *Runner) Prepare(ctx context.Context) error {
	_, err := r.image(ctx)
	return err
}

// create makes the helper's container; remove deletes it.
func (r *Runner) create(ctx context.Context, h storagevol.Helper) (id string, remove func(), err error) {
	if h.Image, err = r.image(ctx); err != nil {
		return "", nil, err
	}
	h.Server = r.Server
	cfg, hc, err := h.Container()
	if err != nil {
		return "", nil, err
	}
	name := h.NewName()
	r.mu.Lock()
	if r.active == nil {
		r.active = map[string]bool{}
	}
	r.active[name] = true
	r.mu.Unlock()
	done := func() {
		r.mu.Lock()
		delete(r.active, name)
		r.mu.Unlock()
	}
	id, err = r.Docker.CreateContainer(ctx, &docker.ContainerCreate{Name: name, Config: cfg, HostConfig: hc})
	if err != nil {
		done()
		return "", nil, err
	}
	return id, func() {
		defer done()
		limit := removeTimeout
		if ctx.Err() != nil && h.Command.Verb == storagevol.VerbProbe {
			limit = hungRemove // it hangs, and Docker removes it when it can
		}
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), limit)
		defer cancel()
		if err := r.Docker.RemoveContainer(rctx, id); err != nil && !errors.Is(err, docker.ErrNotFound) {
			r.Log.Warn("storage helper not removed", "container", name, "err", err)
		}
	}, nil
}

// Run implements Tools.
func (r *Runner) Run(ctx context.Context, h storagevol.Helper, progress func(state.CopyProgress)) (storagevol.Line, error) {
	id, remove, err := r.create(ctx, h)
	if err != nil {
		return storagevol.Line{}, err
	}
	defer remove()
	if err := r.Docker.StartContainer(ctx, id); err != nil {
		return storagevol.Line{}, err
	}
	var last []byte
	if err := r.Docker.HelperOutput(ctx, id, func(line []byte) {
		if len(bytes.TrimSpace(line)) == 0 {
			return
		}
		if l, err := storagevol.ParseLine(line); err == nil && l.Progress != nil {
			if progress != nil {
				progress(*l.Progress)
			}
			return
		}
		last = bytes.Clone(line)
	}); err != nil {
		return storagevol.Line{}, err
	}
	l, err := storagevol.LastLine(last)
	if errors.Is(err, storagevol.ErrNoResult) {
		if c, ierr := r.Docker.InspectContainer(ctx, id); ierr == nil {
			err = fmt.Errorf("%w (exit %d, out of memory: %t)", err, c.ExitCode, c.OOMKilled)
		}
	}
	return l, err
}

// Attached implements Tools.
func (r *Runner) Attached(ctx context.Context, h storagevol.Helper, in io.Reader, each func(storagevol.Line) error) (storagevol.Line, error) {
	id, remove, err := r.create(ctx, h)
	if err != nil {
		return storagevol.Line{}, err
	}
	defer remove()
	var done *storagevol.Line
	if err := r.Docker.HelperAttached(ctx, id, in, func(line []byte) error {
		l, err := storagevol.ParseLine(line)
		switch {
		case err != nil || done != nil:
			return storagevol.ErrNoResult
		case l.Error != "":
			return errors.New(l.Error)
		case l.Attributes != nil || l.Verified != nil:
			done = &l
			return nil
		}
		return each(l)
	}); err != nil {
		return storagevol.Line{}, err
	}
	if done == nil {
		// The list may be cut off anywhere: it counts only with its end.
		return storagevol.Line{}, storagevol.ErrNoResult
	}
	return *done, nil
}

// Upload implements Tools.
func (r *Runner) Upload(ctx context.Context, h storagevol.Helper, tar []byte) error {
	id, remove, err := r.create(ctx, h)
	if err != nil {
		return err
	}
	defer remove()
	return r.Docker.CopyAsRoot(ctx, id, storagevol.Root, bytes.NewReader(tar))
}

// Sweep implements Tools: helpers a launchroomd that was killed left behind.
// A copy among them would go on writing without anyone watching it.
func (r *Runner) Sweep(ctx context.Context) { r.remove(ctx, isHelper) }

// SweepProbes implements Tools. The guard removes its probes itself, unless it
// was killed or Docker took too long to create one. Such a container keeps the
// storage's volume from being removed.
func (r *Runner) SweepProbes(ctx context.Context) { r.remove(ctx, isProbe) }

func (r *Runner) remove(ctx context.Context, which func(docker.Container) bool) {
	// One at a time: who sweeps next relies on the helpers being gone.
	r.sweep.Lock()
	defer r.sweep.Unlock()
	cs, err := r.Docker.ListContainers(ctx, nil)
	if err != nil {
		r.Log.Warn("storage helpers", "err", err)
		return
	}
	r.mu.Lock()
	active := maps.Clone(r.active)
	r.mu.Unlock()
	leftover := r.leftover(cs)
	for _, c := range cs {
		if !which(c) || active[c.Name] || isProbe(c) && !leftover[c.ID] {
			continue
		}
		if err := r.Docker.RemoveContainer(ctx, c.ID); err != nil && !errors.Is(err, docker.ErrNotFound) {
			r.Log.Warn("leftover storage helper not removed", "container", c.Name, "err", err)
		}
	}
}

// leftover are the probes that are there for longer than anybody uses one.
func (r *Runner) leftover(cs []docker.Container) map[string]bool {
	seen, old := map[string]time.Time{}, map[string]bool{}
	for _, c := range cs {
		if !isProbe(c) || !names.ReStorageProbe.MatchString(c.Name) {
			continue
		}
		at, ok := r.probes[c.ID]
		if !ok {
			at = time.Now()
		}
		seen[c.ID] = at
		old[c.ID] = time.Since(at) >= cmp.Or(r.LeftoverAfter, probeLeftover)
	}
	r.probes = seen
	return old
}

func isProbe(c docker.Container) bool {
	return c.Labels[names.LabelHelper] == names.HelperStorageProbe
}

func isHelper(c docker.Container) bool {
	switch c.Labels[names.LabelHelper] {
	case names.HelperStorageProbe, names.HelperStorageSetup, names.HelperStorageFormat, names.HelperStorageIdentify, names.HelperStorageData:
		return true
	}
	return false
}
