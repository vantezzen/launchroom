// Package bucketmirror keeps the standby copies of Bucket services in sync
// (D160, NodeState.bucketMirrors): one loop per mirror on the primary's
// server, independent of the dashboard, so syncing goes on while it is
// unreachable. A pass reads the primary on its own container address with
// the keys of its own env and writes the copy on exactly the mesh address
// of the spec (the local policy floor: a mesh-published port of another
// server, nothing else). The copy runs the same storage engine with the
// same root keys, so the same keys sign both sides. Passes don't take the
// heavy-work slot of backups and imports (a long backup would hold the
// copy back); they are rate-limited instead (LR_BUCKET_MIRROR_RATE).
package bucketmirror

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net/netip"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/objectcopy"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// DefaultRate is the default cap of all mirrors of a server together.
const DefaultRate = 50 << 20

// Runtime finds a workload's container address on its environment network
// (*backup.Engine).
type Runtime interface {
	WorkloadAddress(ctx context.Context, wl state.WorkloadID) (string, netip.Addr, error)
}

// Options configures a Manager.
type Options struct {
	Runtime Runtime
	// WorkloadEnv opens a workload's env from the verified NodeState.
	WorkloadEnv func(state.WorkloadID) (map[string]secret.Secret, error)
	// AllowTarget checks a copy's address (default policy.MeshUpstream:
	// the mesh range, a mesh-published port). Tests replace it.
	AllowTarget func(state.AddrPort) (netip.AddrPort, error)
	// Rate caps the bytes per second of all mirrors together (0: DefaultRate,
	// < 0: unlimited).
	Rate int64
	// OnChange is called when a status changed in a way worth a report.
	OnChange func()
	Log      *slog.Logger
	Now      func() time.Time
	// Copy tunes the copies (part size, retries; tests).
	Copy objectcopy.Options
	// ProgressGap is how often a running pass's progress kicks a report.
	ProgressGap time.Duration
}

// Manager runs the mirrors of the current NodeState.
type Manager struct {
	o     Options
	limit *objectcopy.Limiter

	mu     sync.Mutex
	ns     *state.NodeState
	loops  map[state.ServiceInstanceID]*loop
	status map[state.ServiceInstanceID]state.BucketMirrorStatus
}

type loop struct {
	spec        state.BucketMirrorSpec
	stop        context.CancelFunc
	done        chan struct{}
	wake        chan struct{}
	idx         objectcopy.MirrorIndex
	reclaimDone bool
}

// New returns a manager; Sync starts and stops loops.
func New(o Options) *Manager {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.AllowTarget == nil {
		o.AllowTarget = policy.MeshUpstream
	}
	if o.ProgressGap <= 0 {
		o.ProgressGap = 5 * time.Second
	}
	rate := o.Rate
	if rate == 0 {
		rate = DefaultRate
	}
	o.Copy.Now = o.Now
	return &Manager{o: o, limit: objectcopy.NewLimiter(rate, o.Now), loops: map[state.ServiceInstanceID]*loop{}, status: map[state.ServiceInstanceID]state.BucketMirrorStatus{}}
}

// Sync makes the loops match the NodeState: new mirrors start, changed ones
// take the new spec (a changed reclaim or approval wakes them), removed
// ones stop.
func (m *Manager) Sync(ctx context.Context, ns *state.NodeState) {
	want := map[state.ServiceInstanceID]state.BucketMirrorSpec{}
	if ns != nil {
		for _, s := range ns.BucketMirrors {
			want[s.ID] = s
		}
	}
	m.mu.Lock()
	m.ns = ns
	var stopped []*loop
	for id, l := range m.loops {
		if _, ok := want[id]; !ok {
			l.stop()
			stopped = append(stopped, l)
			delete(m.loops, id)
			delete(m.status, id)
		}
	}
	for id, spec := range want {
		if l, ok := m.loops[id]; ok {
			old := l.spec
			l.spec = spec
			if !spec.Reclaim {
				l.reclaimDone = false
			}
			if old.Reclaim != spec.Reclaim || old.ApprovedDeletes != spec.ApprovedDeletes || old.Target != spec.Target || old.Workload != spec.Workload {
				select {
				case l.wake <- struct{}{}:
				default:
				}
			}
			continue
		}
		lctx, cancel := context.WithCancel(context.WithoutCancel(ctx))
		l := &loop{spec: spec, stop: cancel, done: make(chan struct{}), wake: make(chan struct{}, 1)}
		m.loops[id] = l
		go m.run(lctx, id, l)
	}
	m.mu.Unlock()
	for _, l := range stopped {
		<-l.done
	}
}

// Wake starts a mirror's next pass now (when it isn't running one).
func (m *Manager) Wake(id state.ServiceInstanceID) {
	m.mu.Lock()
	defer m.mu.Unlock()
	if l, ok := m.loops[id]; ok {
		select {
		case l.wake <- struct{}{}:
		default:
		}
	}
}

// Stop stops every loop and waits for them.
func (m *Manager) Stop(ctx context.Context) { m.Sync(ctx, nil) }

// Status returns every mirror's state, sorted by id.
func (m *Manager) Status() []state.BucketMirrorStatus {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := make([]state.BucketMirrorStatus, 0, len(m.status))
	for _, s := range m.status {
		out = append(out, s)
	}
	slices.SortFunc(out, func(a, b state.BucketMirrorStatus) int { return strings.Compare(string(a.ID), string(b.ID)) })
	return out
}

func (m *Manager) run(ctx context.Context, id state.ServiceInstanceID, l *loop) {
	defer close(l.done)
	for {
		m.mu.Lock()
		spec := l.spec
		m.mu.Unlock()
		m.pass(ctx, id, l, spec)
		select {
		case <-ctx.Done():
			return
		case <-l.wake:
		case <-time.After(spec.Interval.Std()):
		}
	}
}

// update changes a mirror's status under the lock (when it still runs).
func (m *Manager) update(id state.ServiceInstanceID, l *loop, fn func(s *state.BucketMirrorStatus)) {
	m.mu.Lock()
	if m.loops[id] != l {
		m.mu.Unlock()
		return
	}
	s, ok := m.status[id]
	if !ok {
		s = state.BucketMirrorStatus{ID: id}
	}
	fn(&s)
	m.status[id] = s
	m.mu.Unlock()
}

func (m *Manager) changed() {
	if m.o.OnChange != nil {
		m.o.OnChange()
	}
}

func (m *Manager) pass(ctx context.Context, id state.ServiceInstanceID, l *loop, spec state.BucketMirrorSpec) {
	start := m.o.Now().UTC()
	m.update(id, l, func(s *state.BucketMirrorStatus) { s.State = state.BucketMirrorSyncing })
	m.changed()
	m.mu.Lock()
	reclaim := spec.Reclaim && !l.reclaimDone
	m.mu.Unlock()
	in, err := m.sides(ctx, spec)
	var res objectcopy.MirrorResult
	if err == nil {
		in.Reclaim = reclaim
		in.ApprovedDeletes = spec.ApprovedDeletes
		mo := m.o.Copy
		mo.Limit = m.limit
		mirror := objectcopy.NewMirror(mo)
		var kickMu sync.Mutex
		var lastKick time.Time
		mirror.OnProgress = func(p objectcopy.MirrorProgress) {
			m.update(id, l, func(s *state.BucketMirrorStatus) {
				s.Objects, s.Bytes, s.ObjectsBehind, s.BytesBehind = p.Objects, p.Bytes, p.ObjectsBehind, p.BytesBehind
			})
			kickMu.Lock()
			now := m.o.Now()
			kick := now.Sub(lastKick) >= m.o.ProgressGap
			if kick {
				lastKick = now
			}
			kickMu.Unlock()
			if kick {
				m.changed()
			}
		}
		var idx objectcopy.MirrorIndex
		res, idx, err = mirror.Pass(ctx, in, l.idx)
		if err == nil {
			l.idx = idx
		}
	}
	if ctx.Err() != nil {
		return // stopped: the status left with the mirror
	}
	end := m.o.Now().UTC()
	if err == nil && !res.Complete() {
		err = fmt.Errorf("%d files couldn't be copied (first: %s); the next pass tries again", res.Failed, res.FirstFailure)
	}
	if reclaim && err == nil {
		m.mu.Lock()
		l.reclaimDone = true
		m.mu.Unlock()
	}
	m.update(id, l, func(s *state.BucketMirrorStatus) {
		s.LastPassAt = &end
		if err == nil || res.Objects > 0 || res.CopyObjects > 0 {
			s.Objects, s.Bytes = res.Objects, res.Bytes
			s.ObjectsBehind, s.BytesBehind = res.ObjectsBehind, res.BytesBehind
			s.PendingDeletes, s.Guard = res.PendingDeletes, res.Guard
		}
		if reclaim && l.reclaimDone {
			s.ReclaimedAt, s.Reclaimed = &end, res.Reclaimed
		}
		if !spec.Reclaim {
			s.ReclaimedAt, s.Reclaimed = nil, 0
		}
		if err != nil {
			s.State = state.BucketMirrorFailing
			s.Error = state.Clip(oneLine(err.Error()), 1024)
			if s.ErrorSince == nil {
				s.ErrorSince = &end
			}
			return
		}
		s.State = state.BucketMirrorIdle
		s.Error, s.ErrorSince = "", nil
		s.LastSyncedAt = &start
	})
	if err != nil {
		m.o.Log.Warn("bucket mirror pass failed", "mirror", id, "copy", spec.TargetServer, "err", err)
	} else if res.Copied > 0 || res.Deleted > 0 || res.Guard || res.Reclaimed > 0 {
		m.o.Log.Info("bucket mirror pass", "mirror", id, "copy", spec.TargetServer, "copied", res.Copied, "bytes", res.CopiedBytes, "deleted", res.Deleted, "heldBack", res.PendingDeletes, "guard", res.Guard, "reclaimed", res.Reclaimed)
	}
	m.changed()
}

// sides resolves the primary and the copy of a spec.
func (m *Manager) sides(ctx context.Context, spec state.BucketMirrorSpec) (objectcopy.MirrorInput, error) {
	m.mu.Lock()
	ns := m.ns
	m.mu.Unlock()
	var w *state.WorkloadSpec
	if ns != nil {
		w = ns.Workload(spec.Workload)
	}
	if w == nil || w.Buckets == nil {
		return objectcopy.MirrorInput{}, errors.New("the bucket isn't in this server's desired state")
	}
	b := w.Buckets
	if m.o.Runtime == nil || m.o.WorkloadEnv == nil {
		return objectcopy.MirrorInput{}, errors.New("this server can't reach workloads")
	}
	env, err := m.o.WorkloadEnv(w.ID)
	if err != nil {
		return objectcopy.MirrorInput{}, fmt.Errorf("the bucket's environment: %w", err)
	}
	access, secretKey := env[string(b.AccessKeyEnv)], env[string(b.SecretKeyEnv)]
	if access.IsZero() || secretKey.IsZero() {
		return objectcopy.MirrorInput{}, fmt.Errorf("the bucket has no %s or %s", b.AccessKeyEnv, b.SecretKeyEnv)
	}
	_, ip, err := m.o.Runtime.WorkloadAddress(ctx, w.ID)
	if err != nil {
		return objectcopy.MirrorInput{}, fmt.Errorf("the bucket isn't running on this server: %w", err)
	}
	primary, err := client(netip.AddrPortFrom(ip, uint16(b.Port)), string(b.Region), access, secretKey) //nolint:gosec // validated 1-65535
	if err != nil {
		return objectcopy.MirrorInput{}, err
	}
	ap, err := m.o.AllowTarget(spec.Target)
	if err != nil {
		return objectcopy.MirrorInput{}, fmt.Errorf("the copy's address is refused: %w", err)
	}
	cp, err := client(ap, string(b.Region), access, secretKey)
	if err != nil {
		return objectcopy.MirrorInput{}, err
	}
	names := make([]string, 0, len(b.Buckets))
	for _, bk := range b.Buckets {
		names = append(names, string(bk.Name))
	}
	in := objectcopy.MirrorInput{Primary: primary, Copy: cp, Buckets: names, Region: string(b.Region)}
	// One cheap request first, so an unreachable copy reads as such.
	if len(names) > 0 {
		if err := cp.HeadBucket(ctx, names[0]); err != nil && !s3.IsNotFound(err) {
			return in, fmt.Errorf("can't reach the copy on %s: %w", spec.TargetServer, err)
		}
	}
	return in, nil
}

// client is an S3 client that only ever dials ap: plain http, on the
// environment network (the primary) or the encrypted mesh (the copy).
func client(ap netip.AddrPort, region string, access, secretKey secret.Secret) (*s3.Client, error) {
	return s3.New(s3.Config{Endpoint: "http://" + ap.String(), Region: region, PathStyle: true, Access: access, Secret: secretKey, Transport: s3.WorkloadTransport(ap)})
}

func oneLine(s string) string {
	s = strings.Join(strings.Fields(s), " ")
	if s == "" {
		return "failed"
	}
	return s
}
