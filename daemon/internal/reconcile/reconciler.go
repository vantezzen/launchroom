package reconcile

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"net/netip"
	"slices"
	"sync"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/ingress"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Defaults.
const (
	DefaultStopGrace = 10 * time.Second
	// NoProbeHealthyAfter: a workload without a probe counts as healthy after
	// running this long without exiting (docs/04 §8).
	NoProbeHealthyAfter = 10 * time.Second
	removedRetention    = 10 * time.Minute
)

// Ingress converges the system Caddy and its config (caddy.Manager); it
// resolves same-server upstreams through the reconciler's observation.
type Ingress interface {
	Sync(ctx context.Context, sys state.CaddySpec, routes []state.RouteSpec, resolve ingress.Resolver) *state.IngressStatus
}

// EnvOpener decrypts a workload's sealed env (sealed.OpenWorkloadEnv bound to the daemon key).
type EnvOpener func(spec *state.WorkloadSpec) (map[string]secret.Secret, error)

// Options configures a Reconciler.
type Options struct {
	ServerID   state.ServerID
	Docker     docker.Client
	Policy     policy.Config
	OpenEnv    EnvOpener
	EnvHashKey []byte
	// MeshIP returns this server's mesh address (for publishOnMesh; invalid =
	// not known yet). nil = no mesh.
	MeshIP func() netip.Addr
	Health *health.Monitor
	Ports  health.PortScanner
	// Ingress may be nil (no ingress management).
	Ingress   Ingress
	StopGrace time.Duration
	// OnProgress is called (non-blocking) when statuses change mid-pass.
	OnProgress func()
	// OnPullProgress is called (non-blocking) when a pull starts or moves
	// (default: OnProgress).
	OnPullProgress func()
	// PullWait is how long a pass waits for an image pull it started
	// before it goes on without the workloads that need it (default
	// DefaultPullWait); the pull goes on in the background.
	PullWait time.Duration
	// OnCrash is called (on its own goroutine) with the last lines of a
	// workload that ended without launchroomd stopping it (nil: nothing).
	OnCrash func(id state.WorkloadID, lines []string)
	// OnPullDone is called (non-blocking) when a background pull ends: the
	// workloads waiting for it can be created now. nil = none.
	OnPullDone func()
	// Networks creates and removes environment networks; run_once tasks
	// share it and hold the networks they use (nil: one of its own).
	Networks *docker.Networks
	// BeforeNetworkRemove detaches launchroom's system containers (the
	// ambassador) from an environment network about to be removed; Docker
	// refuses to remove a network with endpoints. nil = none.
	BeforeNetworkRemove func(ctx context.Context, network string) error
	// MarksFile persists what launchroomd last saw of each workload's
	// container (marks.go), so exits while it was down are reported after
	// a restart. "" = not persisted.
	MarksFile string
	// Storages checks the disks service data is on (D170); nil: services
	// with a volume on a storage don't start here.
	Storages Storages
	// Kick asks for another pass soon (non-blocking). nil = none.
	Kick func()
	// Hibernation is the hibernation controller (docs/24 §4.6); nil = none.
	Hibernation Hibernation
	// OpenHeaders opens the sealed headers of cron requests (D139); nil:
	// crons with headers are not sent.
	OpenHeaders HeaderOpener
	// Request sends cron requests (default cronrequest.Do).
	Request Requester
	// BucketSetup creates Bucket services' buckets (default SetupBuckets, D144).
	BucketSetup BucketSetup
	// MeilisearchSetup creates Meilisearch services' API keys (default SetupMeilisearch, D161).
	MeilisearchSetup MeilisearchSetup
	Log              *slog.Logger
	Now              func() time.Time
}

// Reconciler converges Docker to a NodeState. Reconcile must not be called
// concurrently; Snapshot may be called from any goroutine.
type Reconciler struct {
	o Options

	mu       sync.Mutex
	ns       *state.NodeState
	observed map[state.WorkloadID]observed
	book     map[state.WorkloadID]note
	ingress  *state.IngressStatus
	pass     time.Time
	// refused are the address upstreams the local policy refused last time (logged on change).
	refused []state.AddrPort
	// deletions are the outcomes of NodeState.deleteVolumes, by volume name:
	// after a move an old copy has the id of the volume itself (D170).
	deletions map[state.HostName]state.VolumeDeletionResult
	// emptying and emptied: deletions on a storage, by volume name (storage.go).
	emptying map[string]bool
	emptied  map[string]state.VolumeDeletionResult
	// restarts are the waits of the restarts launchroomd does itself, by container id.
	restarts map[string]restartBook
	// unanswered are the workloads Docker left without an answer (dockerSlow).
	unanswered map[state.WorkloadID]slowCall
	// marks and events: container lifecycle (lifecycle.go, D68).
	marks  map[state.WorkloadID]mark
	events eventLog
	// boot is when this reconciler started: containers that started or
	// exited before it are not reported as new events.
	boot time.Time
	// pulls are the image pulls in flight, by image (pulls.go): a pull runs
	// in the background, so one stuck download never holds back the rest
	// of the desired state (D68); AbandonPulls cancels the unneeded ones.
	pulls map[state.ImageRef]*bgPull
	// pullFailed are the images whose last pull failed, until one succeeds.
	pullFailed map[state.ImageRef]*failedPull
	// early are pulls of images built here that no desired state asked for
	// yet (PullEarly).
	early map[state.ImageRef]*bgPull
	// slow is the work beside the pass, by what it is about (remote.go).
	slow       map[string]*besideWork
	remoteWait time.Duration
	// kills are the takeovers whose event isn't delivered yet (takeover.go).
	kills []killRecord
	// watchers wait for each workload container's next exit (exitwatch.go);
	// stopping are the containers launchroomd stopped itself, by id.
	watchers map[string]*exitWatcher
	stopping map[string]time.Time
	// marksSaved is the last persisted marks file; marksWrite serialises writes.
	marksSaved []byte
	marksWrite sync.Mutex
	// images are the configs of the images in use (digest-pinned, so they
	// never change); host is this server's platform (observe.go).
	images map[state.ImageRef]docker.ImageConfig
	host   *hostPlatform
	// passHealth: how the last passes went and whether Docker answered.
	passHealth passHealth
	// cron: the "Request a path" crons (cronrequest.go, D139).
	cron cronBook
	// bucketBook: the Bucket service step (buckets.go, D144).
	bucketBook bucketBook
	// meiliBook: the Meilisearch keys step (meilisearch.go, D161).
	meiliBook meiliBook
	// holds: workloads a task keeps stopped (hold.go, D161).
	holds holdBook
	// staticSites receives NodeState.staticSites every pass (D149); nil:
	// no static sites on this server.
	staticSites func([]state.StaticSiteSpec)
}

// SetStaticSites makes every pass hand NodeState.staticSites to f before
// the ingress is synced (D149). Call it before the first pass.
func (r *Reconciler) SetStaticSites(f func([]state.StaticSiteSpec)) { r.staticSites = f }

type observed struct {
	c        docker.Container
	ip       netip.Addr // primary network IP
	ports    []health.Listener
	portsErr bool
	// issue is set while the container is clearly misconfigured (D68).
	issue *state.WorkloadIssue
	// at is when the container was inspected.
	at time.Time
}

// note is the daemon's own knowledge about a workload that Docker can't tell:
// in-flight pulls, failures, recent removals.
type note struct {
	phase   state.WorkloadPhase // pulling, failed, removed
	message string
	pull    *state.PullProgress // while pulling, once launchroomd knows more than "started"
	at      time.Time
	// failure classifies a failed note (WorkloadStatus.failure).
	failure state.WorkloadFailureCode
	// claimedBy is the server a storage_claimed one waits for.
	claimedBy state.ServerID
}

// New returns a Reconciler.
func New(o Options) *Reconciler {
	if o.StopGrace <= 0 {
		o.StopGrace = DefaultStopGrace
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Networks == nil {
		o.Networks = docker.NewNetworks(o.Docker, o.ServerID)
	}
	if o.Ports == nil {
		o.Ports = health.ProcScanner{}
	}
	if o.OnProgress == nil {
		o.OnProgress = func() {}
	}
	if o.OnPullProgress == nil {
		o.OnPullProgress = o.OnProgress
	}
	if o.OnPullDone == nil {
		o.OnPullDone = func() {}
	}
	if o.PullWait <= 0 {
		o.PullWait = DefaultPullWait
	}
	r := &Reconciler{
		o: o, observed: map[state.WorkloadID]observed{}, book: map[state.WorkloadID]note{}, deletions: map[state.HostName]state.VolumeDeletionResult{},
		emptying: map[string]bool{}, emptied: map[string]state.VolumeDeletionResult{}, restarts: map[string]restartBook{}, unanswered: map[state.WorkloadID]slowCall{},
		marks: map[state.WorkloadID]mark{}, boot: o.Now(), pulls: map[state.ImageRef]*bgPull{}, early: map[state.ImageRef]*bgPull{}, pullFailed: map[state.ImageRef]*failedPull{},
		watchers: map[string]*exitWatcher{}, slow: map[string]*besideWork{}, remoteWait: defaultRemoteWait, stopping: map[string]time.Time{}, images: map[state.ImageRef]docker.ImageConfig{},
	}
	r.loadMarks()
	r.loadKills()
	return r
}

func (r *Reconciler) setNote(id state.WorkloadID, phase state.WorkloadPhase, msg string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.book[id] = note{phase: phase, message: state.Clip(msg, state.MaxStatusLen), at: r.o.Now()}
}

// setFailure records why a workload's container can't be pulled, created
// or started (a failed note with its typed code).
func (r *Reconciler) setFailure(id state.WorkloadID, msg string, code state.WorkloadFailureCode) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.book[id] = note{phase: state.PhaseFailed, message: state.Clip(msg, state.MaxStatusLen), at: r.o.Now(), failure: code}
}

// replacing forgets the observation of a container launchroomd is about to
// replace (its spec changed, its mesh port isn't bound), so the workload is
// reported as pending until the new container is observed, never as the old
// one's exit: a rollout must not fail on a replacement launchroomd made
// itself (a re-render after the server reported the image's facts used to
// stop a starting container that way).
func (r *Reconciler) replacing(id state.WorkloadID, container string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if o, ok := r.observed[id]; ok && o.c.ID == container {
		delete(r.observed, id)
	}
	r.book[id] = note{phase: state.PhasePending, message: "replacing the container: its settings changed", at: r.o.Now()}
}

// observedContainer reports whether the workload has a container (last observation).
func (r *Reconciler) observedContainer(id state.WorkloadID) (docker.Container, bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	o, ok := r.observed[id]
	return o.c, ok
}

// clearFailure drops a failure note (the workload is waiting, not failing).
func (r *Reconciler) clearFailure(id state.WorkloadID) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if n, ok := r.book[id]; ok && n.phase == state.PhaseFailed {
		delete(r.book, id)
	}
}

func (r *Reconciler) clearNote(id state.WorkloadID) {
	r.mu.Lock()
	defer r.mu.Unlock()
	delete(r.book, id)
}

// Reconcile runs one level-triggered pass for ns. Errors are recorded per
// workload and in the returned error (for logging); the next pass retries.
func (r *Reconciler) Reconcile(ctx context.Context, ns *state.NodeState) error {
	now := r.o.Now()
	r.mu.Lock()
	r.ns, r.pass = ns, now
	r.mu.Unlock()

	r.beginPass()
	if r.o.Hibernation != nil {
		r.o.Hibernation.SetNodeState(ns)
	}
	desired, creates := r.desired(ctx, ns)
	actual, err := r.observe(ctx, desired)
	if err != nil {
		return r.endPass(fmt.Errorf("reconcile: observe: %w", err), true)
	}
	if r.o.Storages != nil {
		desired.Outdated = map[string]bool{}
		for _, v := range actual.Volumes {
			desired.Outdated[v.Name] = r.o.Storages.Outdated(v)
		}
	}
	r.settleKills(actual)
	kills := r.takenOver(ns, &desired, &actual)
	killErr := r.killAll(ctx, kills) // before anything that takes its time
	plan := Diff(desired, actual, now, r.o.StopGrace)
	for id, reason := range plan.Blocked {
		r.setNote(id, state.PhaseFailed, reason)
	}
	for id, gate := range plan.Waiting {
		r.storageWaiting(id, gate)
	}
	for _, at := range plan.Later {
		r.again(at, now)
	}
	r.unrouteLeaving(ctx, ns, plan)
	applyErr := errors.Join(killErr, r.apply(ctx, ns, plan, creates))
	if err := r.deleteVolumes(ctx, ns); err != nil {
		applyErr = errors.Join(applyErr, err)
	}

	if err := r.refresh(ctx, ns); err != nil {
		return r.endPass(errors.Join(applyErr, fmt.Errorf("reconcile: refresh: %w", err)), true)
	}
	r.syncHealth(ns) //nolint:contextcheck // probes run on the monitor's own long-lived context
	r.liveness(ctx, ns)
	r.buckets(ctx, ns)
	r.meilisearch(ctx, ns)
	if r.staticSites != nil {
		r.staticSites(ns.StaticSites)
	}
	if r.o.Ingress != nil {
		st := r.o.Ingress.Sync(ctx, ns.System.Caddy, r.routes(ns), r.resolve)
		r.mu.Lock()
		r.ingress = st
		r.mu.Unlock()
	}
	if r.o.Hibernation != nil {
		r.o.Hibernation.Observed(r.hibernationFacts(), r.resolve)
	}
	r.saveMarks()
	return r.endPass(applyErr, false)
}

// unrouteLeaving takes workloads this pass stops or removes out of the routes
// before they stop (zero-downtime rollouts, docs/04 §8): the ingress is synced
// with the new routes minus those workloads first. Otherwise a NodeState that
// both switches traffic and ends a drain (applied late, e.g. after a missed
// nudge) would stop the old container while Caddy still sends requests to it.
func (r *Reconciler) unrouteLeaving(ctx context.Context, ns *state.NodeState, plan Plan) {
	if r.o.Ingress == nil {
		return
	}
	leaving := map[state.WorkloadID]bool{}
	for _, a := range plan.Actions {
		if (a.Kind == StopContainer || a.Kind == RemoveContainer) && a.Workload != "" {
			leaving[a.Workload] = true
		}
	}
	if len(leaving) == 0 {
		return
	}
	st := r.o.Ingress.Sync(ctx, ns.System.Caddy, r.routes(ns), func(id state.WorkloadID) (ingress.Endpoint, bool) {
		if leaving[id] {
			return ingress.Endpoint{}, false
		}
		return r.resolve(id)
	})
	r.mu.Lock()
	r.ingress = st
	r.mu.Unlock()
}

// routes are the NodeState routes minus address upstreams the local policy
// refuses (docs/03 §8): only the mesh range and LR_ALLOWED_LOCAL_UPSTREAMS,
// in the route's own upstreams and in every path rule's.
func (r *Reconciler) routes(ns *state.NodeState) []state.RouteSpec {
	routes, refused := policy.FilterRouteUpstreams(ns.Routes, r.o.Policy)
	if !slices.Equal(refused, r.refused) {
		if len(refused) > 0 {
			r.o.Log.Warn("local policy refused route address upstreams (not in the mesh range or LR_ALLOWED_LOCAL_UPSTREAMS)", "addresses", refused)
		}
		r.refused = refused
	}
	return routes
}

// desired builds container specs (policy-checked, env opened) for every workload.
func (r *Reconciler) desired(ctx context.Context, ns *state.NodeState) (Desired, map[state.WorkloadID]*docker.ContainerCreate) {
	d := Desired{Networks: ns.Networks, Volumes: ns.Volumes, Skipped: map[state.WorkloadID]string{}}
	creates := map[state.WorkloadID]*docker.ContainerCreate{}
	nets := make(map[state.NetworkID]state.HostName, len(ns.Networks))
	for _, n := range ns.Networks {
		nets[n.ID] = n.Name
	}
	vols := docker.VolumeRefs(ns)
	meshIP := netip.Addr{}
	if r.o.MeshIP != nil {
		meshIP = r.o.MeshIP()
	}
	asleep := r.suppressed()
	d.VolumeGates = r.gates(ns)
	d.Storages = map[state.StorageID]*state.StorageSpec{}
	for i := range ns.Storages {
		d.Storages[ns.Storages[i].ID] = &ns.Storages[i]
	}
	for i := range ns.Workloads {
		spec := ns.Workloads[i]
		if spec.PublishOnMesh != nil && !meshIP.IsValid() {
			// Docker can only bind the mesh IP once tailscale0 has it. The
			// existing container (if any) is left as it is, so a daemon
			// restart never recreates it; launchroomd reconciles again as
			// soon as the mesh address is known (docs/05 §3).
			d.Skipped[spec.ID] = "waiting for this server's mesh address"
			r.clearFailure(spec.ID)
			// Reported, so the rollout says what it waits for (D68).
			if _, running := r.observedContainer(spec.ID); !running {
				r.setNote(spec.ID, state.PhasePending, "waiting for this server's private network address")
			}
			continue
		}
		cc, err := r.build(ctx, ns.ServerID, &spec, nets, vols, meshIP)
		if err != nil {
			d.Skipped[spec.ID] = err.Error()
			r.setNote(spec.ID, state.PhaseFailed, err.Error())
			r.o.Log.Warn("workload cannot be created", "workload", spec.ID, "err", err)
			continue
		}
		hash, err := docker.SpecHash(cc, r.o.EnvHashKey)
		if err != nil {
			d.Skipped[spec.ID] = err.Error()
			continue
		}
		cc.Config.Labels[names.LabelSpecHash] = hash
		creates[spec.ID] = cc
		r.mu.Lock()
		if n, ok := r.book[spec.ID]; ok && (n.phase == state.PhaseFailed || n.waitsForStorage()) && gateOf(&spec, d.VolumeGates) == nil && !r.busyLocked(spec.ID) {
			delete(r.book, spec.ID) // re-evaluated by this pass
		}
		r.mu.Unlock()
		dw := DesiredWorkload{Spec: spec, Hash: hash, Hibernating: asleep[spec.ID], Held: r.holds.is(spec.ID),
			Gate: gateOf(&spec, d.VolumeGates), OwnRestart: ownRestart(ns, &spec)}
		dw.RestartAt = func(c docker.Container) (time.Time, bool) {
			r.mu.Lock()
			ours := r.stoppedByUsLocked(c.ID, c.FinishedAt)
			r.mu.Unlock()
			return r.restartAt(c), wantsRestart(c, spec.Restart, ours)
		}
		if spec.PublishOnMesh != nil {
			for _, port := range spec.PublishOnMesh.Ports() {
				dw.MeshBindings = append(dw.MeshBindings, netip.AddrPortFrom(meshIP, uint16(port))) //nolint:gosec // validated mesh port range
			}
		}
		d.Workloads = append(d.Workloads, dw)
	}
	return d, creates
}

func (r *Reconciler) build(ctx context.Context, server state.ServerID, spec *state.WorkloadSpec, nets map[state.NetworkID]state.HostName, vols map[state.VolumeID]docker.VolumeRef, meshIP netip.Addr) (*docker.ContainerCreate, error) {
	if err := policy.Check(*spec, r.o.Policy); err != nil {
		return nil, err
	}
	if r.o.OpenEnv == nil {
		return nil, errors.New("no env opener configured")
	}
	env, err := r.o.OpenEnv(spec)
	if err != nil {
		return nil, fmt.Errorf("cannot open env: %w", err)
	}
	// An image whose entrypoint must be PID 1 (s6-overlay): read from the
	// pulled image (cached); an image not pulled yet isn't created yet either.
	img, known := r.imageConfig(ctx, spec.Image)
	return docker.BuildContainer(docker.WorkloadInput{
		ServerID: server, Spec: *spec, Env: env, Networks: nets, Volumes: vols, MeshIP: meshIP,
		OwnInit: known && img.OwnInit(),
	}, r.o.Policy)
}

func (r *Reconciler) observe(ctx context.Context, d Desired) (Actual, error) {
	var a Actual
	var err error
	nets, err := r.o.Docker.ListNetworks(ctx)
	if err != nil {
		return a, err
	}
	for _, n := range nets {
		// System networks (lr-system-build) belong to their system container manager.
		if n.Labels[names.LabelSystem] == "" {
			a.Networks = append(a.Networks, n)
		}
	}
	if a.Volumes, err = r.o.Docker.ListVolumes(ctx); err != nil {
		return a, err
	}
	cs, err := r.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return a, err
	}
	// Networks a run_once container is attached to stay (the task may run in
	// an environment network this server has no workloads in yet).
	taskNets := map[string]bool{}
	for _, c := range cs {
		if c.Kind() == docker.KindWorkload {
			a.Containers = append(a.Containers, c)
		} else {
			a.Helpers = append(a.Helpers, c)
		}
		if c.Labels[names.LabelTask] != "" {
			for name := range c.Networks {
				taskNets[name] = true
			}
		}
	}
	for _, n := range d.Networks {
		delete(taskNets, string(n.Name)) // desired anyway
	}
	// Networks a run_once task holds right now (it may have created one
	// and not attached its container yet) are not removal candidates.
	for _, n := range a.Networks {
		if r.o.Networks.Held(n.Name) {
			taskNets[n.Name] = true
		}
	}
	if len(taskNets) > 0 {
		a.Networks = slices.DeleteFunc(a.Networks, func(n docker.Network) bool { return taskNets[n.Name] })
	}
	a.Images = map[state.ImageRef]bool{}
	for _, w := range d.Workloads {
		a.Images[w.Spec.Image] = false
	}
	refs := slices.Collect(maps.Keys(a.Images))
	present, errs := make([]bool, len(refs)), make([]error, len(refs))
	var wg sync.WaitGroup
	for i, ref := range refs {
		wg.Go(func() { present[i], errs[i] = r.o.Docker.ImagePresent(ctx, string(ref)) })
	}
	wg.Wait()
	for i, ref := range refs {
		a.Images[ref] = present[i]
	}
	if err := errors.Join(errs...); err != nil {
		return a, err
	}
	return a, nil
}

func (r *Reconciler) apply(ctx context.Context, ns *state.NodeState, p Plan, creates map[state.WorkloadID]*docker.ContainerCreate) error {
	var errs errorList // the work on network storages adds to it from beside
	failedPull := map[state.ImageRef]error{}
	pending := map[state.ImageRef]bool{}
	// A volume that could not be created (e.g. an unmanaged volume of that
	// name exists) must not be mounted: Docker would mount whatever has the name.
	failedVolume := map[string]error{}
	fail := func(a Action, err error) {
		if a.Remote && noAnswer(err) {
			r.o.Log.Warn("network storage doesn't answer", "action", a.String(), "err", err)
			if err = errRemoteWaits; !a.Undesired && a.Workload != "" {
				r.storageWaiting(a.Workload, err)
			}
		}
		errs.add(fmt.Errorf("%s: %w", a, err))
		r.passError(a, err)
		r.o.Log.Warn("reconcile action failed", "action", a.String(), "err", err)
	}
	deployments := make(map[state.WorkloadID]state.DeploymentID, len(ns.Workloads))
	for i := range ns.Workloads {
		deployments[ns.Workloads[i].ID] = ns.Workloads[i].Deployment
	}
	event := func(a Action, kind state.WorkloadEventKind, msg string) {
		r.emit(state.WorkloadEvent{Workload: a.Workload, Deployment: deployments[a.Workload], Kind: kind, Reason: a.Why, Message: msg})
	}
	// failed records a typed create/start failure: the workload's note and
	// a create_failed event.
	failed := func(a Action, msg string, code state.WorkloadFailureCode) {
		r.setFailure(a.Workload, msg, code)
		r.emit(state.WorkloadEvent{Workload: a.Workload, Deployment: deployments[a.Workload], Kind: state.EventCreateFailed, Message: msg, Code: code})
	}
	specs := make(map[state.WorkloadID]*state.WorkloadSpec, len(ns.Workloads))
	for i := range ns.Workloads {
		specs[ns.Workloads[i].ID] = &ns.Workloads[i]
	}
	// Fail closed but wait: Docker refuses to create or start a container
	// while the firewall can't be applied (docker.ErrNotIsolated). That is a
	// host condition (reported in the host status), retried every pass; the
	// workload isn't broken, so it must not fail its deployment.
	notIsolated := func(a Action, err error) bool {
		if !errors.Is(err, docker.ErrNotIsolated) {
			return false
		}
		errs.add(err)
		r.passErrorCode(state.ReconcileNotIsolated, a, err)
		r.setNote(a.Workload, state.PhasePending, "waiting: "+err.Error())
		return true
	}
	// do carries out one step of a workload. It returns false when the steps
	// after it need another look at what is there.
	do := func(ctx context.Context, a Action) bool {
		switch a.Kind {
		case RemoveContainer:
			if a.Workload != "" && !a.Undesired && (a.Why == state.ReasonSpecChanged || a.Why == state.ReasonPortNotBound) {
				r.replacing(a.Workload, a.ContainerID)
			}
			out, err := r.removeContainer(ctx, a)
			if err != nil {
				fail(a, err)
				return false
			}
			if a.Workload != "" {
				r.emit(state.WorkloadEvent{Workload: a.Workload, Deployment: deployments[a.Workload], Kind: state.EventRemoved, Reason: a.Why, Output: out})
			}
			if a.Undesired {
				r.setNote(a.Workload, state.PhaseRemoved, "")
			}
		case CreateWorkload:
			if pending[a.Image] {
				return true // still pulling in the background; reported as pulling
			}
			if err, ok := failedPull[a.Image]; ok {
				r.setFailure(a.Workload, "pull failed: "+err.Error(), docker.PullFailure(err))
				return false
			}
			if err := mountsFailedVolume(creates[a.Workload], failedVolume); err != nil {
				if r.storageWaiting(a.Workload, err) {
					return false
				}
				r.setFailure(a.Workload, err.Error(), state.FailureMountFailed)
				return false
			}
			if msg := r.wrongPlatform(ctx, a.Image); msg != "" {
				failed(a, msg, state.FailureWrongPlatform)
				return false
			}
			if err := r.createAndStart(ctx, ns, creates[a.Workload], specs[a.Workload], !a.CreateOnly); err != nil {
				if notIsolated(a, err) || r.storageWaiting(a.Workload, err) || r.remoteWaiting(a, err) || r.dockerSlow(ctx, a, err) {
					return false
				}
				failed(a, err.Error(), docker.StartFailure(err))
				fail(a, err)
				return false
			}
			event(a, state.EventCreated, "")
			r.clearNote(a.Workload)
			r.answered(a.Workload)
			if a.Hibernating && r.o.Hibernation != nil {
				r.o.Hibernation.Created(a.Workload)
			}
		case StartContainer:
			if r.unfinishedCreate(a.Workload) {
				if _, err := r.removeContainer(ctx, a); err != nil {
					fail(a, err)
					return false
				}
				r.createRemoved(a.Workload)
				r.kick() // the next pass creates it completely
				return false
			}
			err := r.storageReady(ctx, ns, specs[a.Workload])
			if err == nil {
				err = r.o.Docker.StartContainer(ctx, a.ContainerID)
			}
			if err != nil {
				if notIsolated(a, err) || r.storageWaiting(a.Workload, err) || r.remoteWaiting(a, err) || r.dockerSlow(ctx, a, err) {
					return false
				}
				failed(a, "start: "+err.Error(), docker.StartFailure(err))
				fail(a, err)
				return false
			}
			r.restarted(a.ContainerID)
			r.clearNote(a.Workload)
			r.answered(a.Workload)
		case StopContainer:
			r.markStopping(a.ContainerID)
			if err := r.o.Docker.StopContainer(ctx, a.ContainerID, a.Grace); err != nil {
				fail(a, err)
				return false
			}
			r.emit(state.WorkloadEvent{
				Workload: a.Workload, Deployment: deployments[a.Workload], Kind: state.EventStopped, Reason: a.Why,
				Output: r.lastRun(ctx, a.ContainerID),
			})
		}
		return true
	}
	remote := r.remotePass(p, fail)
	volumesDone := false
	var pulls *passPulls // set by the first pull
	for _, a := range p.Actions {
		if ctx.Err() != nil {
			errs.add(ctx.Err())
			return errs.join()
		}
		r.o.Log.Info("reconcile", "action", string(a.Kind), "target", a.String())
		if !volumesDone && !a.Undesired && a.Kind != CreateNetwork && a.Kind != CreateVolume {
			remote.volumesDone(ctx, failedVolume)
			volumesDone = true
		}
		if a.Remote && a.Workload != "" {
			remote.run(ctx, a, do)
			continue
		}
		switch a.Kind {
		case CreateNetwork:
			if err := r.o.Networks.Ensure(ctx, a.Network); err != nil {
				fail(a, err)
			}
		case CreateVolume:
			if a.Remote {
				remote.volume(ctx, a)
				continue
			}
			if err := r.createVolume(ctx, a); err != nil {
				failedVolume[string(a.Volume.Name)] = err
				fail(a, err)
			}
		case PullImage:
			if pulls == nil {
				pulls = r.startPulls(ctx, p)
			}
			switch done, err := r.pull(a.Image, pulls); {
			case !done:
				pending[a.Image] = true
			case err != nil:
				failedPull[a.Image] = err
				fail(a, err)
			}
		case RemoveContainer, CreateWorkload, StartContainer, StopContainer:
			do(ctx, a)
		case RemoveNetwork:
			remote.finish(ctx) // their containers are in it
			removed, err := r.o.Networks.RemoveUnlessHeld(a.NetworkName, func() error {
				if r.o.BeforeNetworkRemove != nil {
					if err := r.o.BeforeNetworkRemove(ctx, a.NetworkName); err != nil {
						return err
					}
				}
				return r.o.Docker.RemoveNetwork(ctx, a.NetworkID)
			})
			if err != nil {
				fail(a, err)
			} else if !removed {
				r.o.Log.Info("network kept: a one-off task uses it", "network", a.NetworkName)
			}
		}
	}
	remote.volumesDone(ctx, failedVolume)
	remote.finish(ctx)
	return errs.join()
}

func mountsFailedVolume(cc *docker.ContainerCreate, failed map[string]error) error {
	if cc == nil || cc.HostConfig == nil {
		return nil
	}
	for _, m := range cc.HostConfig.Mounts {
		if err, ok := failed[m.Source]; ok {
			return fmt.Errorf("volume %s could not be created: %w", m.Source, err)
		}
	}
	return nil
}

func (r *Reconciler) markPulling(p Plan, image state.ImageRef) {
	for _, a := range p.Actions {
		if a.Kind == CreateWorkload && a.Image == image {
			r.mu.Lock()
			n, ok := r.book[a.Workload]
			r.mu.Unlock()
			if ok && n.phase == state.PhasePulling {
				continue // a background pull from an earlier pass: keep its progress
			}
			r.setNote(a.Workload, state.PhasePulling, "pulling "+string(image))
		}
	}
	r.o.OnPullProgress()
}

// pullProgress records an in-flight pull's progress on the workloads waiting
// for the image and reports it (docs/04 §11 "Pulls").
func (r *Reconciler) pullProgress(image state.ImageRef, pp docker.PullProgress) {
	prog := &state.PullProgress{
		Stage: state.PullStage(pp.Stage), DownloadedBytes: max(pp.Downloaded, 0), TotalBytes: max(pp.Total, 0),
	}
	if prog.Stage.Validate() != nil {
		return
	}
	r.mu.Lock()
	for _, id := range r.waitingFor(image) {
		if n, ok := r.book[id]; ok && n.phase == state.PhasePulling {
			// UpdatedAt moves only with the pull (D68): a stuck pull keeps its time.
			at := r.o.Now().UTC()
			if prev := n.pull; prev != nil && prev.UpdatedAt != nil && prev.Stage == prog.Stage && prev.DownloadedBytes == prog.DownloadedBytes && prev.TotalBytes == prog.TotalBytes {
				at = *prev.UpdatedAt
			}
			p := *prog
			p.UpdatedAt = &at
			n.pull = &p
			r.book[id] = n
		}
	}
	r.mu.Unlock()
	r.o.OnPullProgress()
}

// removeContainer stops and removes a container; a workload container's
// last lines are read in between (the removed event carries them, D68:
// logs survive a replacement even without runtime log retention).
func (r *Reconciler) removeContainer(ctx context.Context, a Action) ([]state.LogLine, error) {
	r.markStopping(a.ContainerID)
	if a.Grace > 0 {
		if err := r.o.Docker.StopContainer(ctx, a.ContainerID, a.Grace); err != nil && !errors.Is(err, docker.ErrNotFound) {
			return nil, err
		}
	}
	var out []state.LogLine
	if a.Workload != "" {
		out = r.lastRun(ctx, a.ContainerID)
	}
	if err := r.o.Docker.RemoveContainer(ctx, a.ContainerID); err != nil && !errors.Is(err, docker.ErrNotFound) {
		return nil, err
	}
	return out, nil
}

// lastRun returns the last lines of a container's last run (best effort).
func (r *Reconciler) lastRun(ctx context.Context, id string) []state.LogLine {
	c, err := r.o.Docker.InspectContainer(ctx, id)
	if err != nil {
		return nil
	}
	b := runBounds{since: c.StartedAt}
	if !c.Running() && !c.FinishedAt.Before(c.StartedAt) {
		b.until = c.FinishedAt
	}
	return r.tailRun(ctx, id, b)
}

// createAndStart creates and (unless start is false) starts a workload
// container through the network owner, which re-ensures its networks when
// Docker does not find one.
func (r *Reconciler) createAndStart(ctx context.Context, ns *state.NodeState, cc *docker.ContainerCreate, spec *state.WorkloadSpec, start bool) error {
	if cc == nil {
		return errors.New("no container spec")
	}
	if err := r.storageReady(ctx, ns, spec); err != nil {
		return err
	}
	var nets []state.NetworkSpec
	if cc.Networking != nil {
		for _, n := range ns.Networks {
			if _, attached := cc.Networking.EndpointsConfig[string(n.Name)]; attached {
				nets = append(nets, n)
			}
		}
	}
	id, err := r.o.Networks.CreateContainer(ctx, cc, nets)
	if errors.Is(err, context.DeadlineExceeded) {
		return fmt.Errorf("create: %w: %w", errCreateUnfinished, err)
	}
	if err != nil {
		return fmt.Errorf("create: %w", err)
	}
	// After the create (Docker copied the image's folder into an empty
	// volume then), before the first start.
	if err := r.initOwners(ctx, cc, spec); err != nil {
		r.passErrorCode(state.ReconcileVolume, Action{Kind: CreateWorkload, Workload: spec.ID}, err)
		r.o.Log.Warn("could not give a new volume to the image's user", "container", cc.Name, "err", err)
	}
	if !start {
		return nil
	}
	if err := r.o.Networks.StartContainer(ctx, id, nets); err != nil {
		return fmt.Errorf("start: %w", err)
	}
	return nil
}

// refresh re-lists workload containers and records IPs and listening ports.
func (r *Reconciler) refresh(ctx context.Context, ns *state.NodeState) error {
	cs, err := r.o.Docker.ListContainers(ctx, nil)
	if err != nil {
		return err
	}
	nets := make(map[state.NetworkID]string, len(ns.Networks))
	for _, n := range ns.Networks {
		nets[n.ID] = string(n.Name)
	}
	specs := map[state.WorkloadID]*state.WorkloadSpec{}
	for i := range ns.Workloads {
		specs[ns.Workloads[i].ID] = &ns.Workloads[i]
	}
	obs := map[state.WorkloadID]observed{}
	at := r.o.Now()
	for id, c := range docker.WorkloadContainers(cs) {
		r.mu.Lock()
		if prev, ok := r.observed[id]; ok && c.NoAnswer && prev.c.ID == c.ID {
			r.mu.Unlock()
			prev.c.NoAnswer = true
			obs[id] = prev // what was seen last, with its time
			continue
		}
		r.countRestartsLocked(&c)
		r.mu.Unlock()
		o := observed{c: c, at: at}
		if spec := specs[id]; spec != nil && len(spec.Networks) > 0 {
			o.ip = c.Networks[nets[spec.Networks[0].Network]]
		}
		if c.Running() && c.Pid > 0 {
			ls, err := r.o.Ports.Listeners(c.Pid)
			if err != nil {
				o.portsErr = true
			} else {
				o.ports = ls
			}
		}
		obs[id] = o
	}
	now := r.o.Now()
	r.mu.Lock()
	var exits []exitTail
	for id, o := range obs {
		spec := specs[id]
		var dep state.DeploymentID
		if spec != nil {
			dep = spec.Deployment
		}
		if o.c.NoAnswer {
			continue // its last start and exit aren't known
		}
		exits = append(exits, r.trackLocked(id, dep, o.c)...)
		if spec != nil {
			probe := r.probeLocked(spec)
			r.probeEventsLocked(spec, probe, o.c.Running())
			o.issue = r.issueLocked(spec, o, probe)
			obs[id] = o
		}
	}
	for id := range r.marks {
		if _, seen := obs[id]; !seen && specs[id] == nil {
			delete(r.marks, id) // the container is gone and the workload left
		}
	}
	for id := range r.unanswered {
		if specs[id] == nil {
			delete(r.unanswered, id)
		}
	}
	r.observed = obs
	r.passHealth.lastObserved = at
	r.syncWatchersLocked(ctx, obs)
	r.pruneStoppingLocked(now)
	for cid := range r.restarts {
		if !slices.ContainsFunc(cs, func(c docker.Container) bool { return c.ID == cid }) {
			delete(r.restarts, cid)
		}
	}
	r.mu.Unlock()
	r.finishExits(ctx, exits)
	r.learnImages(ctx, ns)
	r.mu.Lock()
	defer r.mu.Unlock()
	for id, n := range r.book {
		if _, desired := specs[id]; !desired && n.phase != state.PhaseRemoved {
			delete(r.book, id)
		}
		if n.phase == state.PhaseRemoved && (now.Sub(n.at) > removedRetention || specs[id] != nil) {
			delete(r.book, id)
		}
	}
	return nil
}

func (r *Reconciler) syncHealth(ns *state.NodeState) {
	if r.o.Health == nil {
		return
	}
	r.mu.Lock()
	var targets []health.Target
	for i := range ns.Workloads {
		s := &ns.Workloads[i]
		o, ok := r.observed[s.ID]
		if !ok || s.Health == nil || s.Port == nil || !o.c.Running() || !o.ip.IsValid() {
			continue
		}
		targets = append(targets, health.Target{
			Workload: s.ID, ContainerID: o.c.ID, Spec: *s.Health, StartedAt: o.c.StartedAt,
			Addr: netip.AddrPortFrom(o.ip, uint16(s.Health.ProbePort(*s.Port))), //nolint:gosec // validated 1-65535
		})
	}
	r.mu.Unlock()
	r.o.Health.Sync(targets)
}

// resolve is the ingress resolver over the last observation.
func (r *Reconciler) resolve(id state.WorkloadID) (ingress.Endpoint, bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	o, ok := r.observed[id]
	if !ok || r.ns == nil {
		return ingress.Endpoint{}, false
	}
	spec := r.ns.Workload(id)
	if spec == nil {
		return ingress.Endpoint{}, false
	}
	return ingress.Endpoint{
		Addr: o.ip, Serving: spec.Role == state.RoleServing, Ready: r.readyLocked(spec, o),
		// Fail open (HEAL-10): with no ready replica the edge routes to
		// running ones, never to stopped, restarting or paused ones.
		Running: o.c.State == docker.StateRunning,
	}, true
}

func (r *Reconciler) readyLocked(spec *state.WorkloadSpec, o observed) bool {
	if !o.c.Running() {
		return false
	}
	if spec.Health == nil {
		return true
	}
	if r.o.Health == nil {
		return false
	}
	st, ok := r.o.Health.Status(spec.ID)
	return ok && st.State == state.ProbePassing
}

// Snapshot returns the observed status of every desired (and recently
// removed) workload, plus the ingress status and the NodeState version.
func (r *Reconciler) Snapshot() (version int64, workloads []state.WorkloadStatus, ingress *state.IngressStatus) {
	asleep := r.suppressed()
	r.mu.Lock()
	defer r.mu.Unlock()
	now := r.o.Now().UTC()
	if r.ns == nil {
		return 0, []state.WorkloadStatus{}, nil
	}
	out := []state.WorkloadStatus{}
	seen := map[state.WorkloadID]bool{}
	for i := range r.ns.Workloads {
		s := &r.ns.Workloads[i]
		seen[s.ID] = true
		var probe *health.Status
		if r.o.Health != nil && s.Health != nil {
			if st, ok := r.o.Health.Status(s.ID); ok {
				probe = &st
			}
		}
		o, has := r.observed[s.ID]
		var op *observed
		if has {
			op = &o
		}
		n, hasNote := r.book[s.ID]
		var np *note
		if hasNote {
			np = &n
		}
		ws := statusOf(s, op, np, probe, now)
		// Only what was actually seen is new: while Docker can't be
		// observed, the status keeps the time of the last observation.
		ws.ObservedAt = r.observedAtLocked(op)
		ws.Image = r.imageFactsLocked(s.Image)
		if ws.Failure == nil {
			ws.Failure = r.startFailureLocked(s.ID, op, now)
		}
		if ws.Issue == nil && s.Buckets != nil {
			ws.Issue = r.bucketIssue(s.ID, now)
		}
		if ws.Issue == nil && s.Meilisearch != nil {
			ws.Issue = r.meiliIssue(s.ID, now)
		}
		if asleep[s.ID] && op != nil && s.Role == state.RoleServing {
			hibernatingPhase(&ws, op.c)
		}
		if r.holds.is(s.ID) && (op == nil || !op.c.Running()) {
			// A task loads data into it (D161): starting, not exited.
			ws.Phase, ws.Message, ws.ExitCode, ws.Failure = state.PhaseStarting, "loading data", nil, nil
		}
		out = append(out, ws)
	}
	for id, n := range r.book {
		if !seen[id] && n.phase == state.PhaseRemoved {
			out = append(out, state.WorkloadStatus{ID: id, Phase: state.PhaseRemoved, ObservedAt: n.at.UTC()})
		}
	}
	out = append(out, r.cronStatusesLocked(now)...)
	slices.SortFunc(out, func(a, b state.WorkloadStatus) int {
		if a.ID < b.ID {
			return -1
		}
		if a.ID > b.ID {
			return 1
		}
		return 0
	})
	return r.ns.Version, out, r.ingress
}

// observedAtLocked is when a workload's state was last seen: its container's
// inspection, else the last successful pass (r.mu held).
func (r *Reconciler) observedAtLocked(o *observed) time.Time {
	switch {
	case o != nil && !o.at.IsZero():
		return o.at.UTC()
	case !r.passHealth.lastObserved.IsZero():
		return r.passHealth.lastObserved.UTC()
	case r.passHealth.status == nil:
		return r.o.Now().UTC() // no pass ended yet: nothing is stale
	}
	return r.boot.UTC()
}

// statusOf derives the reported phase of one desired workload. It is pure.
func statusOf(s *state.WorkloadSpec, o *observed, n *note, probe *health.Status, now time.Time) state.WorkloadStatus {
	ws := state.WorkloadStatus{ID: s.ID, ObservedAt: now}
	if probe != nil {
		ps := &state.ProbeStatus{
			State: probe.State, ConsecutiveFailures: probe.ConsecutiveFailures, LastError: state.Clip(probe.LastError, state.MaxStatusLen), Attempts: probe.Attempts,
			Body: state.Clip(probe.Body, state.MaxProbeBody), Hint: probe.Hint,
		}
		if !probe.LastCheckedAt.IsZero() {
			t := probe.LastCheckedAt.UTC()
			ps.LastCheckedAt = &t
		}
		ws.Health = ps
	}
	if o == nil {
		switch {
		case n != nil && (n.phase == state.PhasePulling || n.phase == state.PhaseFailed || n.phase == state.PhasePending):
			ws.Phase, ws.Message = n.phase, n.message
			ws.Failure = n.failureStatus()
			if n.phase == state.PhasePulling && n.pull != nil {
				pp := *n.pull
				ws.Pull = &pp
			}
		case s.Role == state.RoleDraining:
			ws.Phase = state.PhaseRemoved
		default:
			ws.Phase = state.PhasePending
		}
		return ws
	}
	c := o.c
	if len(c.ID) == 64 {
		ws.ContainerID = c.ID
	}
	if o.issue != nil {
		is := *o.issue
		ws.Issue = &is
	}
	ws.RestartCount = max(c.RestartCount, 0)
	if !c.StartedAt.IsZero() {
		t := c.StartedAt.UTC()
		ws.StartedAt = &t
	}
	if o.ports != nil {
		ws.DetectedPorts = make([]state.Port, 0, len(o.ports))
		for _, l := range o.ports {
			if len(ws.DetectedPorts) < 32 {
				ws.DetectedPorts = append(ws.DetectedPorts, state.Port(l.Port))
			}
		}
	}
	hint := func() string {
		if s.Port == nil || o.ports == nil {
			return ""
		}
		code, msg := health.Hint(int(*s.Port), o.ports)
		ws.PortHint = code
		return msg
	}

	if s.Role == state.RoleServing && (n == nil || n.phase != state.PhaseFailed && !n.waitsForStorage() || c.Running()) {
		if phase, msg, ok := modeOf(s).status(c, &ws); ok {
			ws.Phase, ws.Message = phase, state.Clip(msg, state.MaxStatusLen)
			return ws
		}
	}
	switch {
	case n != nil && (n.phase == state.PhaseFailed || n.waitsForStorage()) && !c.Running():
		ws.Phase, ws.Message = n.phase, n.message
		ws.Failure = n.failureStatus()
	case s.Role == state.RoleDraining:
		if c.Running() {
			ws.Phase = state.PhaseDraining
		} else {
			ws.Phase, ws.Message = state.PhaseExited, "drained"
		}
	case c.State == docker.StateRunning:
		switch {
		case s.Health != nil && probe != nil && probe.State == state.ProbePassing:
			ws.Phase = state.PhaseHealthy
		case s.Health != nil && probe != nil && probe.State == state.ProbeFailing:
			ws.Phase = state.PhaseUnhealthy
			ws.Message = joinMsg("health check failing: "+probe.LastError, hint())
		case s.Health != nil:
			ws.Phase = state.PhaseStarting
			if probe != nil && probe.LastError != "" {
				ws.Message = joinMsg("waiting for health check: "+probe.LastError, hint())
			}
		case now.Sub(c.StartedAt) >= NoProbeHealthyAfter:
			ws.Phase = state.PhaseHealthy
		default:
			ws.Phase = state.PhaseStarting
		}
	case c.State == docker.StateRestarting:
		ws.Phase, ws.Message = state.PhaseUnhealthy, fmt.Sprintf("restarting after exit code %d", c.ExitCode)
	case c.State == docker.StateCreated:
		ws.Phase = state.PhaseStarting
	case c.State == docker.StatePaused:
		ws.Phase, ws.Message = state.PhaseUnhealthy, "paused"
	case c.State == docker.StateRemoving:
		ws.Phase = state.PhaseRemoved
	default: // exited, dead
		ws.Phase = state.PhaseExited
		code := c.ExitCode
		ws.ExitCode = &code
		if c.OOMKilled {
			ws.Message = "killed: out of memory (raise the memory limit)"
		}
	}
	ws.Message = state.Clip(ws.Message, state.MaxStatusLen)
	return ws
}

// waitsForStorage: the workload is fine and starts when its disk is there.
func (n *note) waitsForStorage() bool { return n.phase == state.PhasePending && n.failure != "" }

// failureStatus is the typed failure of a failed note, or of one that waits
// for its disk (nil: none).
func (n *note) failureStatus() *state.WorkloadFailure {
	if n == nil || (n.phase != state.PhaseFailed && !n.waitsForStorage()) || n.failure == "" {
		return nil
	}
	return &state.WorkloadFailure{Code: n.failure, Message: state.Clip(n.message, 1024), At: n.at.UTC(), ClaimedBy: n.claimedBy}
}

func joinMsg(a, b string) string {
	if b == "" {
		return a
	}
	return a + "; " + b
}
