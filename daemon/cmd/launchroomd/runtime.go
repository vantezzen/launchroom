package main

import (
	"context"
	"crypto/ecdh"
	"encoding/json"
	"errors"
	"log/slog"
	"net"
	"net/netip"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	bkclient "github.com/moby/buildkit/client"
	mobyclient "github.com/moby/moby/client"

	"github.com/vantezzen/launchroom/daemon/internal/access"
	"github.com/vantezzen/launchroom/daemon/internal/ambassadord"
	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/browser"
	"github.com/vantezzen/launchroom/daemon/internal/bucketmirror"
	"github.com/vantezzen/launchroom/daemon/internal/build"
	"github.com/vantezzen/launchroom/daemon/internal/build/buildkitd"
	"github.com/vantezzen/launchroom/daemon/internal/cleanup"
	"github.com/vantezzen/launchroom/daemon/internal/clientcert"
	"github.com/vantezzen/launchroom/daemon/internal/config"
	"github.com/vantezzen/launchroom/daemon/internal/controlplane"
	"github.com/vantezzen/launchroom/daemon/internal/dbconn"
	"github.com/vantezzen/launchroom/daemon/internal/dbmaint"
	"github.com/vantezzen/launchroom/daemon/internal/dbpasswd"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/firewall"
	"github.com/vantezzen/launchroom/daemon/internal/health"
	"github.com/vantezzen/launchroom/daemon/internal/hibernate"
	"github.com/vantezzen/launchroom/daemon/internal/hostinfo"
	"github.com/vantezzen/launchroom/daemon/internal/hostinspect"
	"github.com/vantezzen/launchroom/daemon/internal/identity"
	"github.com/vantezzen/launchroom/daemon/internal/importrelay"
	"github.com/vantezzen/launchroom/daemon/internal/ingress/caddy"
	"github.com/vantezzen/launchroom/daemon/internal/inspect"
	"github.com/vantezzen/launchroom/daemon/internal/inventory"
	"github.com/vantezzen/launchroom/daemon/internal/linkprobe"
	"github.com/vantezzen/launchroom/daemon/internal/logship"
	"github.com/vantezzen/launchroom/daemon/internal/mesh"
	"github.com/vantezzen/launchroom/daemon/internal/metrics"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/nudge"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/publicip"
	"github.com/vantezzen/launchroom/daemon/internal/reconcile"
	"github.com/vantezzen/launchroom/daemon/internal/registry"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/servertest"
	"github.com/vantezzen/launchroom/daemon/internal/session"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/staticsite"
	"github.com/vantezzen/launchroom/daemon/internal/storage"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
	"github.com/vantezzen/launchroom/daemon/internal/traffic"
	"github.com/vantezzen/launchroom/daemon/internal/waf"
	"github.com/vantezzen/launchroom/daemon/internal/watchdog"
)

const (
	reconcileInterval = 30 * time.Second
	// taskShutdownGrace lets running tasks finish when launchroomd stops
	// (SIGTERM); unfinished ones are released for another attempt. Keep it
	// below the container stop timeout (deploy/daemon/compose.yml stop_grace_period).
	taskShutdownGrace = 20 * time.Second
	caddyCacheDir     = "caddy"
	taskJournalFile   = "tasks-started.json"
	buildsDir         = "builds"
)

// daemonRuntime owns the long-running loops after enrollment: reconcile,
// reports, tasks and the on-demand TLS ask endpoint.
type daemonRuntime struct {
	cfg      config.Config
	serverID state.ServerID
	client   *controlplane.Client
	store    *state.Store
	docker   docker.Client
	monitor  *health.Monitor
	// ports finds the ports a container listens on (workloads, run_once).
	ports health.PortScanner
	rec   *reconcile.Reconciler
	ask   *caddy.Ask
	log   *slog.Logger
	now   func() time.Time

	// contactOnce marks this process running and resumes a pending self-update (selfupdate.go).
	contactOnce sync.Once
	// updateDocker is the self-update Docker client (selfupdate.go).
	updateAPIOnce sync.Once
	updateDocker  *mobyclient.Client

	reconcileKick chan struct{}
	// nudged: the nudge connection is up, so new tasks are announced.
	nudged  atomic.Bool
	reports *reportTimer
	// stateKick makes the state syncer fetch now (realtime nudges).
	stateKick chan struct{}
	seq       atomic.Uint64
	// nudgeFallback is the nudge config from enrollment (docs/03 §4).
	nudgeFallback *state.NudgeConfig

	// Host health and disk cleanup (docs/04 §8).
	collector *hostinfo.Collector
	cleaner   *cleanup.Cleaner
	used      *cleanup.UsedImages
	health    atomic.Pointer[state.HostHealth]
	// Hardware facts (sent when changed/unacknowledged) and usage metrics
	// (docs/design/direction.md §7.3, §8.2).
	hardware hostinfo.HardwareTracker
	metrics  *metrics.Collector
	// traffic aggregates the edge Caddy's access log into request metrics (docs/15 §1).
	traffic *traffic.Collector
	// waf receives and aggregates the web firewall's audit records (docs/22 §6.5).
	waf *waf.Collector

	// Registry access and builds (docs/04 §5, docs/05 §6).
	tokens         *registry.Tokens
	regFwd         *registry.Forwarder // 127.0.0.1:5000 → Zot
	buildFwd       *registry.Forwarder // build network gateway:5000 → Zot (for buildkitd)
	buildkit       *buildkitd.Manager  // nil when the Docker client cannot run system ops (tests)
	builder        *build.Builder
	buildSlots     chan struct{}
	buildPreempt   chan struct{} // a waiting build asks a package scan for its slot
	planSlots      chan struct{}
	workloadMemory atomic.Pointer[[]int]
	fwdOn          bool
	buildFwdOn     bool
	// prepareBuilds starts prepareForBuilds once per process.
	prepareBuilds sync.Once
	sealingKey    *ecdh.PrivateKey
	policy        policy.Config

	// firewall is the nftables network isolation (docs/05 §1).
	firewall *firewall.Manager
	// access holds the running temporary accesses (docs/03 §12).
	access *access.Manager
	// hostRT is rootless Docker / dockerd-guard and the edge ports (D49).
	hostRT hostRuntime
	// featureSources are the optional subsystems' features, each asked at
	// every report (their local policy or host support can change).
	featureSources []func() []state.DaemonFeature

	// Mesh client and the control-plane host's mesh-side registry forwarder (docs/05 §2, §6).
	mesh            *mesh.Manager
	meshRegListener meshListener
	// Certificate storage on the mesh (control-plane host, docs/05 §5).
	certListener meshListener
	// ambassador runs lr-system-ambassador (docs/05 §3).
	ambassador    *ambassadord.Manager
	meshRefusedMu sync.Mutex
	meshRefused   []string

	// Private-network link measurements (docs/05 §2.1): the prober, the
	// server answering peers' probes and its listener on the mesh IP.
	links        *linkprobe.Prober
	linkSrv      *linkprobe.Server
	linkListener meshListener

	// ingress runs the edge Caddy; it also reads certificate state (docs/05 §5).
	ingress *caddy.Manager
	// clientCert keeps the client certificate for the dashboard (mTLS,
	// docs/03 §4.3); nil in tests without one.
	clientCert *clientcert.Manager
	// follow moves requests to the dashboard's canonical origin from the
	// NodeState once it verifies (docs/03 §4.2).
	follow *controlplane.Follower

	// publicIP detects the server's public addresses (Report.host.publicAddresses).
	publicIP *publicip.Detector
	// registryCheck checks that this server reaches the image registry (Report.host.registry).
	registryCheck *registry.ReachChecker

	// rejected is the latest NodeState the daemon refused (Report.stateRejected).
	rejected atomic.Pointer[state.Rejection]
	// networks creates, holds and removes environment networks (shared by
	// the reconciler and run_once tasks).
	networks *docker.Networks
	// logship ships runtime logs of workloads with shipLogs (runtime log retention).
	logship *logship.Manager
	// backupEngine runs backup tasks; walArchive ships WAL of workloads with
	// a walArchive (point-in-time recovery, docs/14 §10). Both nil without exec support.
	backupEngine *backup.Engine
	// aof are the append-only files being repaired or beyond repair.
	aof        aofRepairs
	walArchive *backup.WalArchiver
	// bucketMirror keeps the standby copies of Bucket services whose primary
	// runs here in sync (D160); nil without exec and volume support.
	bucketMirror *bucketmirror.Manager

	// launchroomd's own run, its self-watchdog and what it sees of Docker
	// and its reconcile passes (Report.host.daemon/docker/reconcile, docs/03 §9).
	daemonRun   *hostinfo.DaemonRun
	self        *watchdog.SelfWatch
	dockerCheck *hostinfo.DockerCheck
	passes      hostinfo.ReconcileTracker
	// hostAPI: Docker is the local Engine (not a test double), so the
	// moby client (updateAPI) reaches it too.
	hostAPI bool
	// disk is the latest disk breakdown (HostHealth.disk), measured every
	// DiskBreakdownInterval; diskAt is when, diskOf the volumes declared then.
	disk   atomic.Pointer[state.DiskBreakdown]
	diskAt time.Time
	diskOf map[state.VolumeID]state.HostName
	// watchdog watches the control plane and sends fallback notifications
	// (system.watchdog, Report.controlPlane, docs/03 §5).
	watchdog *watchdog.Watchdog
	// hib owns the hibernation groups and the wake endpoint (docs/24).
	hib *hibernate.Controller
	// static keeps the static sites the edge serves (D149); nil when the
	// static volume isn't usable here.
	static *staticsite.Manager
	// storages are the attached disks and mounts volumes live on (D170); nil
	// without the feature. storageUnavailable is why they can't be used here
	// ("" = they can, nil = not known yet).
	storages           *storage.Manager
	storageUnavailable atomic.Pointer[state.StorageUnavailable]
}

func newRuntime(ctx context.Context, cfg config.Config, id *identity.Identity, serverID state.ServerID,
	client *controlplane.Client, store *state.Store, log *slog.Logger, d deps,
) (*daemonRuntime, error) {
	rt := &daemonRuntime{
		cfg: cfg, serverID: serverID, client: client, store: store, log: log, now: d.now,
		reconcileKick: make(chan struct{}, 1), reports: newReportTimer(), stateKick: make(chan struct{}, 1), ask: &caddy.Ask{},
	}
	if rt.now == nil {
		rt.now = time.Now
	}
	if rt.ports = d.ports; rt.ports == nil {
		rt.ports = health.ProcScanner{}
	}
	rt.hostAPI = d.docker == nil
	rt.setupSelf()
	// Report sequence numbers must keep increasing across restarts (the
	// dashboard drops older ones), so they start from the clock.
	rt.seq.Store(uint64(max(rt.now().UnixMicro(), 1))) //nolint:gosec // positive

	rt.follow = controlplane.NewFollower(controlplane.FollowOptions{
		Client: client, DataDir: cfg.DataDir, Off: cfg.ControlPlaneFollowOff, Now: rt.now,
		Log: log.With("component", "controlplane"),
		// The forward-auth allow-list and the realtime endpoints follow the
		// adopted origin: re-render Caddy and report now.
		OnChange: func() {
			rt.kickReconcile()
			rt.kickReport()
			if rt.clientCert != nil {
				rt.clientCert.Kick() // an https origin may need a certificate now
			}
		},
	})
	rt.follow.Load()
	rt.tokens = registry.NewTokens(client)
	newDocker := d.docker
	if newDocker == nil {
		newDocker = func(s state.ServerID) (docker.Client, error) {
			return docker.NewEngine(docker.EngineOptions{
				ServerID: string(s), UserAgent: "launchroomd/" + version,
				// Pulls from the launchroom registry get a short-lived, repository-scoped token.
				Auth: rt.tokens.PullAuth(registry.DefaultAddress),
				// Mirror warm-up before pulls (docs/04 §11 "Pulls").
				Warm: rt.tokens.Warm(registry.DefaultAddress, nil, nil),
			})
		}
	}
	dc, err := newDocker(serverID)
	if err != nil {
		return nil, err
	}
	rt.docker = dc

	admin := d.caddyAdmin
	if admin == nil {
		admin = caddy.NewAdminClient(caddy.DefaultAdminListen)
	}
	pol := policy.DefaultConfig()
	pol.LocalUpstreams = cfg.AllowedLocalUpstreams
	pol.CertStorageAddrs = cfg.CertStorageAllow
	for comp, digests := range cfg.SystemImageDigests {
		pol.SystemImageDigests[comp] = append(pol.SystemImageDigests[comp], digests...)
	}
	rt.policy = pol
	priv := id.SealingPrivateKey()
	rt.ask.Reach = caddy.NewReachability(string(serverID), id.SignMessage, rt.now)
	rt.publicIP = publicip.New(publicip.Options{
		Off: cfg.PublicIPDetectOff, Configured: cfg.PublicIPs, OnChange: rt.kickReport, Now: rt.now,
		Log: log.With("component", "publicip"),
	})
	rt.registryCheck = registry.NewReachChecker(rt.now, rt.kickReport)
	rt.traffic = traffic.New(traffic.Options{OnMinute: rt.reportLater, Now: rt.now, Log: log.With("component", "traffic")})
	rt.waf = waf.New(waf.Options{OnWindow: rt.reportLater, Now: rt.now, Log: log.With("component", "waf")})
	rt.setupHibernation(admin)
	rt.setupStatic(ctx, dc)
	var staticSites caddy.StaticSites
	if rt.static != nil {
		staticSites = rt.static
	}
	ingress := caddy.NewManager(caddy.ManagerOptions{
		ServerID: string(serverID), Docker: dc, Admin: admin, Policy: pol, Ask: rt.ask,
		CacheDir: filepath.Join(cfg.DataDir, caddyCacheDir), Log: log.With("component", "ingress"),
		Spec: func() *state.IngressSpec {
			if cur := store.Current(); cur != nil {
				return cur.State.Ingress
			}
			return nil
		},
		OpenSecret: func(s state.Sealed, purpose state.IngressSecretPurpose) (map[string]secret.Secret, error) {
			return sealed.OpenIngressSecret(s, priv, serverID, purpose)
		},
		ForwardAuthOrigins: func() []string {
			return forwardAuthOrigins(cfg.ControlPlaneURL, rt.follow.Adopted(), cfg.AllowedLocalUpstreams)
		},
		WafLogAddress: cfg.WafLogAddr.String(),
		WafDropped:    rt.waf.Dropped,
		ProcRoot:      "/proc",
		Wake:          rt.hib,
		WakeURL:       "http://" + cfg.WakeAddr.String(),
		StandbyPorts:  [2]int{cfg.StandbyHTTPPort, cfg.StandbyHTTPSPort},
		Static:        staticSites,
		Render: caddy.Options{
			AdminListen: caddy.DefaultAdminListen, AskURL: "http://" + cfg.AskAddr.String() + caddy.AskPath,
			HTTPPort: 80, HTTPSPort: 443, RedirectHTTPSPort: cfg.HTTPSRedirectPort,
			ForwardAuthOrigins: forwardAuthOrigins(cfg.ControlPlaneURL, nil, cfg.AllowedLocalUpstreams),
			AccessLogAddress:   cfg.AccessLogAddr.String(),
			ReachabilityDial:   reachabilityDial(cfg.AskAddr),
			CloudflareRanges:   cfg.CloudflareIPs,
		},
	})
	rt.access = newAccessManager(rt)
	rt.addFeatures(rt.accessFeatures)
	rt.firewall = firewall.New(firewall.Options{
		Mode: firewall.Mode(cfg.Firewall), Backend: d.firewall, Networks: dc.ListNetworks,
		BuildNetwork: names.BuildkitNetwork, BuildGateway: cfg.BuildSubnet.Addr().Next(), RegistryPort: buildkitd.RegistryPort,
		AllowPrivate: cfg.FirewallAllowPrivate, MeshInterface: mesh.Interface, Log: log.With("component", "firewall"), Now: rt.now,
		AmbassadorNetwork: names.AmbassadorNetwork, Mesh: rt.meshRules, Access: rt.access.Rules, NetworkStorages: rt.blockedStorages,
		ImportNetwork: names.ImportNetwork, ImportGateway: cfg.ImportSubnet.Addr().Next(), ImportRelayPort: importrelay.Port,
		BrowserNetwork: names.BrowserNetwork, BrowserGateway: browser.Gateway(cfg.BrowserSubnet).Addr(), BrowserProxyPort: browser.ProxyPort,
		SavedFile: filepath.Join(cfg.DataDir, "firewall.json"),
	})
	// Docker itself refuses to put a container on a launchroom network while
	// the firewall can't cover it (fail closed, docs/05 §1).
	isolator, ok := dc.(docker.Isolator)
	if !ok {
		return nil, errors.New("the Docker client cannot enforce network isolation")
	}
	isolator.SetIsolation(rt.firewall.Sync)
	rt.networks = docker.NewNetworks(dc, serverID)
	rt.ingress = ingress
	rt.addFeatures(ingress.Features)
	rt.addFeatures(rt.hibernationFeatures)
	rt.addFeatures(rt.hostInspectionFeatures)
	rt.addFeatures(rt.screenshotFeatures)
	rt.monitor = health.NewMonitor(ctx, health.MonitorOptions{
		// The report first: a deployment waits for "healthy", and a pass can
		// take seconds on a busy server.
		OnChange: func() { rt.kickReport(); rt.kickReconcile() },
		OnProbe:  rt.reportLater, // attempts and the last error of a starting app
	})
	rt.sealingKey = priv
	rt.setupStorages()
	recStorages := reconcile.Storages(nil)
	if rt.storages != nil {
		recStorages = rt.storages
	}
	rt.rec = reconcile.New(reconcile.Options{
		ServerID: serverID, Docker: dc, Policy: pol, Health: rt.monitor, Ports: rt.ports, Ingress: ingress,
		EnvHashKey: docker.EnvHashKey(priv.Bytes()),
		OpenEnv: func(s *state.WorkloadSpec) (map[string]secret.Secret, error) {
			return sealed.OpenWorkloadEnv(s.Env, priv, serverID, s.ID)
		},
		OpenHeaders: func(s *state.CronRequestSpec) (map[string]secret.Secret, error) {
			return sealed.OpenCronRequestHeaders(*s.Headers, priv, serverID, s.ID)
		},
		OnProgress:     rt.kickReport,
		OnPullProgress: rt.reportLater,
		OnPullDone:     rt.kickReconcile,
		OnCrash:        rt.repairAOF,
		MeshIP:         rt.meshIP,
		BeforeNetworkRemove: func(ctx context.Context, network string) error {
			if rt.ambassador == nil {
				return nil
			}
			return rt.ambassador.Detach(ctx, network)
		},
		Networks: rt.networks,
		// Exits while launchroomd was down are reported once (docs/03 §9).
		MarksFile:   filepath.Join(cfg.DataDir, "lifecycle.json"),
		Hibernation: rt.hib,
		Storages:    recStorages,
		Kick:        rt.kickReconcile,
		Log:         log.With("component", "reconcile"),
	})
	if rt.static != nil {
		rt.rec.SetStaticSites(rt.static.SetSites)
	}
	rt.hib.SetRuntime(rt.rec)
	rt.logship = logship.New(logship.Options{
		Docker: dc, Client: client, Dir: filepath.Join(cfg.DataDir, "logship"), Log: log.With("component", "logship"), Now: rt.now,
	})
	rt.setupBuilds(ctx, dc, pol)
	rt.setupMesh(dc, pol, priv)
	rt.setupLinkProbe(id)
	rt.setupHealth(dc)
	rt.setupBackups()
	rt.setupWatchdog(priv)
	return rt, nil
}

// setupWatchdog creates the control-plane watchdog. It idles until the
// NodeState turns it on (system.watchdog); the host owner can still turn it
// down locally ($LR_WATCHDOG, validated by config).
func (rt *daemonRuntime) setupWatchdog(priv *ecdh.PrivateKey) {
	mode, err := watchdog.ParseMode(rt.cfg.Watchdog)
	if err != nil {
		rt.log.Warn("the watchdog setting is invalid; it only notifies", "err", err)
		mode = watchdog.ModeNotify
	}
	var engine watchdog.Engine
	if rt.hostAPI {
		if api := rt.updateAPI(); api != nil { // DOCKER_HOST: dockerd-guard where it runs
			engine = watchdog.NewEngine(api)
		}
	}
	readyURL := ""
	if len(rt.cfg.AllowedLocalUpstreams) > 0 { // the control-plane host's dashboard (127.0.0.1:8000)
		readyURL = "http://" + rt.cfg.AllowedLocalUpstreams[0].String() + "/up/ready"
	}
	rt.watchdog = watchdog.New(watchdog.Options{
		Engine: engine, ReadyURL: readyURL, Mode: mode, DataDir: rt.cfg.DataDir,
		DashboardHost: rt.cfg.ControlPlaneURL.Hostname(),
		Spec: func() *state.WatchdogSpec {
			if cur := rt.store.Current(); cur != nil {
				return cur.State.System.Watchdog
			}
			return nil
		},
		Open: func(s state.Sealed) (map[string]secret.Secret, error) {
			return sealed.OpenIngressSecret(s, priv, rt.serverID, state.IngressSecretFallbackChannel)
		},
		LastContact: rt.client.LastAccepted,
		Now:         rt.now, Log: rt.log.With("component", "watchdog"), OnChange: rt.kickReport,
	})
}

// setupBuilds prepares the registry forwarders, the buildkitd manager and the
// build pipeline. buildkitd itself only runs when the NodeState enables it.
func (rt *daemonRuntime) setupBuilds(ctx context.Context, dc docker.Client, pol policy.Config) {
	rt.regFwd = registry.NewForwarder(registry.DefaultAddress, "", rt.log.With("component", "registry"))
	ops, ok := dc.(docker.SystemOps)
	if !ok {
		return
	}
	// Builds and plans each get their own slots: a plan (clone + Railpack
	// planning in launchroomd) never waits behind a long build, and the task
	// runner leases no more than the free slots (D59).
	rt.buildSlots = make(chan struct{}, max(1, rt.cfg.BuildSlots))
	rt.buildPreempt = make(chan struct{})
	rt.planSlots = make(chan struct{}, planSlots)
	rt.buildkit = buildkitd.New(buildkitd.Options{
		ServerID: string(rt.serverID), Docker: dc, Ops: ops, Policy: pol, Subnet: rt.cfg.BuildSubnet,
		Measure:   rt.measureBuildHost,
		Overrides: buildkitd.Overrides{MemoryMB: rt.cfg.BuildkitMemoryMB, CPUs: rt.cfg.BuildkitCPUs},
		Busy:      func() bool { return len(rt.buildSlots) > 0 },
		GC:        buildkitd.GC{MaxUsedSpace: "60GB", ReservedSpace: "10GB", MinFreeSpace: "15%"},
		Log:       rt.log.With("component", "buildkitd"),
	})
	go rt.buildkit.KeepSmall(ctx, rt.buildSlots)
	gw := netip.AddrPortFrom(rt.buildkit.Gateway(), buildkitd.RegistryPort)
	rt.buildFwd = registry.NewForwarder(gw.String(), "", rt.log.With("component", "registry-build"))
	rt.builder = build.New(build.Options{
		BuildKit:         rt.buildkit.WaitClient,
		Tokens:           rt.tokens,
		RegistryHost:     buildkitd.RegistryHost(),
		PublicRegistry:   registry.DefaultAddress,
		WorkDir:          filepath.Join(rt.cfg.DataDir, buildsDir),
		DataDir:          rt.cfg.DataDir,
		InsecureGitHosts: rt.cfg.InsecureGitHosts,
		AllowPrivateGit:  rt.cfg.FirewallAllowPrivate,
		Isolate:          rt.firewall.Sync,
		Resources:        rt.buildkit.Resources,
		// rt.cleaner is created after setupBuilds: looked up when a build
		// runs out of disk.
		FreeDisk: func(ctx context.Context) state.CleanupResult { return rt.cleaner.FreeSpace(ctx) },
		Log:      rt.log.With("component", "build"),
	})
}

// planSlots bounds concurrent plan tasks (they run in launchroomd itself).
const planSlots = 1

// inventorySlots bounds concurrent inventory tasks; each also takes a
// build slot while it runs (docs/22 §3.2, D59).
const inventorySlots = 1

// measureBuildHost is what buildkitd's limits are planned from (D59):
// launchroomd's own reading of the host, never the dashboard's. In use =
// MemTotal − MemAvailable − buildkitd's own usage; the declared workload
// limits come from the NodeState being applied.
func (rt *daemonRuntime) measureBuildHost(ctx context.Context) buildkitd.HostFacts {
	h := buildkitd.HostFacts{ControlPlane: len(rt.cfg.AllowedLocalUpstreams) > 0}
	if workloads := rt.workloadMemory.Load(); workloads != nil {
		h.WorkloadsMB = *workloads
	}
	ictx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	if info, err := rt.docker.Info(ictx); err == nil {
		h.CPUs, h.MemoryMB = info.CPUs, info.MemoryMB
	}
	m, ok := hostinfo.ReadMemInfo("/proc")
	if !ok {
		return h
	}
	if h.MemoryMB <= 0 {
		h.MemoryMB = int(m.TotalMB)
	}
	h.SwapMB = int(m.SwapTotalMB)
	inUse := int(m.TotalMB - m.AvailableMB)
	if stats, ok := rt.docker.(docker.StatsOps); ok {
		if cs, err := rt.docker.ListContainers(ictx, map[string]string{names.LabelSystem: names.SystemBuildkit}); err == nil {
			for _, c := range cs {
				if st, err := stats.ContainerStats(ictx, c.ID); err == nil && st.HasMemory {
					inUse -= int(st.MemUsedBytes >> 20)
				}
			}
		}
	}
	h.InUseMB = max(0, inUse)
	return h
}

func declaredMemory(workloads []state.WorkloadSpec) *[]int {
	limits := make([]int, 0, len(workloads))
	for _, workload := range workloads {
		limits = append(limits, workload.Resources.MemoryMB)
	}
	return &limits
}

// meshIP is this server's mesh IPv4 once the mesh client reports it AND
// the address is configured on a local interface: Docker can only bind
// published ports to it then (invalid otherwise).
func (rt *daemonRuntime) meshIP() netip.Addr {
	if rt.mesh == nil {
		return netip.Addr{}
	}
	ip := rt.mesh.IPv4()
	if !ip.IsValid() || !localAddr(ip) {
		return netip.Addr{}
	}
	return ip
}

func localAddr(ip netip.Addr) bool {
	addrs, err := net.InterfaceAddrs()
	if err != nil {
		return false
	}
	for _, a := range addrs {
		if p, err := netip.ParsePrefix(a.String()); err == nil && p.Addr().Unmap() == ip {
			return true
		}
	}
	return false
}

// syncSystem converges the mesh, the ambassador, the registry forwarders and
// buildkitd to the NodeState.
func (rt *daemonRuntime) syncSystem(ctx context.Context, ns *state.NodeState) {
	rt.syncMesh(ctx, ns)
	rt.syncAmbassador(ctx, ns)
	upstream := rt.syncRegistry(ctx, ns)
	if rt.buildkit == nil {
		return
	}
	rt.workloadMemory.Store(declaredMemory(ns.Workloads))
	if err := rt.buildkit.Sync(ctx, ns.System.Buildkit); err != nil && ctx.Err() == nil {
		rt.log.Warn("buildkitd not converged", "err", err)
	}
	// Cover the build network right after buildkitd (re)created it; errors
	// are logged and reported by the manager.
	_ = rt.firewall.Sync(ctx)
	if !rt.buildkit.Enabled() {
		rt.setBuildPlatforms(nil)
		rt.setBuilds(buildkitd.Capability(ns.System.Buildkit.Enabled, rt.buildkit.Userns(), false, rt.buildkit.Resources()))
		return
	}
	// What this builder can build, emulated platforms included (D53);
	// asked once per buildkitd container, retried on the next pass.
	pctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	p := rt.buildkit.Platforms(pctx)
	if p != nil {
		rt.setBuildPlatforms(p)
	}
	cancel()
	rt.setBuilds(buildkitd.Capability(true, rt.buildkit.Userns(), p != nil, rt.buildkit.Resources()))
	buildUp := upstream
	if buildUp == "" {
		buildUp = registry.DefaultAddress // Zot itself listens on 127.0.0.1:5000 (control-plane host)
	}
	rt.buildFwd.SetUpstream(buildUp)
	if !rt.buildFwdOn {
		rt.buildFwdOn = rt.serveForwarder(ctx, rt.buildFwd, "build registry forwarder")
	}
	if len(p) > 0 && rt.buildFwdOn {
		rt.prepareBuilds.Do(func() { go rt.prepareForBuilds(ctx) })
	}
}

// prepareForBuilds downloads the build images in the background, once
// the server had a moment to start its own services and workloads. A failure
// only means that the first build downloads them itself.
func (rt *daemonRuntime) prepareForBuilds(ctx context.Context) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Minute)
	defer cancel()
	select {
	case <-ctx.Done():
		return
	case <-time.After(prepareDelay):
	}
	start := rt.now()
	if err := rt.builder.Prepare(ctx); err != nil {
		rt.log.Info("build images not downloaded ahead", "err", err)
		return
	}
	rt.log.Info("ready to build", "seconds", rt.now().Sub(start).Round(time.Second).Seconds())
}

const prepareDelay = 20 * time.Second

// syncRegistry points the 127.0.0.1:5000 registry forwarder at the
// NodeState's registry (or the configured upstream) and starts it. It runs
// before the reconciler too: the first state that brings workloads to a
// server can be the one that names its registry (a server that just joined,
// or the target of a move, docs/14 §13), and their pulls must not race the
// forwarder. Returns the upstream ("" = none).
func (rt *daemonRuntime) syncRegistry(ctx context.Context, ns *state.NodeState) string {
	upstream := string(ns.System.Registry.ForwardTo)
	if upstream == "" {
		upstream = rt.cfg.RegistryUpstream
	}
	rt.regFwd.SetUpstream(upstream)
	if upstream != "" && !rt.fwdOn {
		rt.fwdOn = rt.serveForwarder(ctx, rt.regFwd, "registry forwarder")
	}
	return upstream
}

func (rt *daemonRuntime) serveForwarder(ctx context.Context, f *registry.Forwarder, name string) bool {
	var lc net.ListenConfig
	l, err := lc.Listen(ctx, "tcp", f.Addr())
	if err != nil {
		rt.log.Warn(name+" cannot listen; retrying on the next pass", "addr", f.Addr(), "err", err)
		return false
	}
	rt.log.Info(name+" listening", "addr", f.Addr(), "upstream", f.Upstream())
	go func() {
		if err := f.ServeListener(ctx, l); err != nil {
			rt.log.Error(name+" stopped", "err", err)
		}
	}()
	return true
}

func (rt *daemonRuntime) addFeatures(f func() []state.DaemonFeature) {
	rt.featureSources = append(rt.featureSources, f)
}

// features is SupportedFeatures plus what the optional subsystems offer now.
func (rt *daemonRuntime) features() []state.DaemonFeature {
	out := slices.Clone(state.SupportedFeatures)
	for _, f := range rt.featureSources {
		out = append(out, f()...)
	}
	return out
}

func (rt *daemonRuntime) kickReconcile() { notify(rt.reconcileKick) }

// kickReport reports now: a deployment, a wake or a person waits for it.
func (rt *daemonRuntime) kickReport() { rt.reports.now() }

// reportLater reports soon: only what the dashboard shows changed.
func (rt *daemonRuntime) reportLater() { rt.reports.later() }

// newState runs after a newer NodeState was accepted: a pull the running
// pass waits for is abandoned when no workload of the new state needs its
// image (a held or cancelled one, docs/14 §12.5), so the new state applies
// now; then the reconciler runs.
func (rt *daemonRuntime) newState() {
	if cur := rt.store.Current(); cur != nil {
		if rt.storages != nil {
			rt.storages.NodeStateChanged()
		}
		rt.rec.AbandonPulls(cur.State)
	}
	rt.kickReconcile()
}

func notify(ch chan struct{}) {
	select {
	case ch <- struct{}{}:
	default:
	}
}

// run starts every loop, runs sync in the foreground and waits for all loops
// after ctx is cancelled. Workload containers keep running when the daemon stops.
func (rt *daemonRuntime) run(ctx context.Context, syncState func(context.Context) error, taskInterval time.Duration) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	var wg sync.WaitGroup
	start := func(f func()) {
		wg.Add(1)
		go func() { defer wg.Done(); f() }()
	}
	if rt.publicIP != nil {
		start(func() { rt.publicIP.Run(ctx) })
	}
	start(func() {
		if err := rt.ask.Serve(ctx, rt.cfg.AskAddr.String()); err != nil {
			rt.log.Error("on-demand TLS ask endpoint failed", "err", err, "addr", rt.cfg.AskAddr.String())
		}
	})
	// Isolation first: existing containers are covered before anything else
	// runs (errors are logged and reported; workloads wait for it).
	_ = rt.firewall.Sync(ctx)
	start(func() { rt.reconcileLoop(ctx) })
	start(func() { rt.scheduleLoop(ctx) })
	start(func() { rt.hib.Run(ctx) })
	if rt.static != nil {
		start(func() { rt.static.Run(ctx) })
	}
	start(func() {
		if err := rt.hib.Serve(ctx, rt.cfg.WakeAddr); err != nil {
			rt.log.Error("hibernation wake endpoint failed", "err", err, "addr", rt.cfg.WakeAddr.String())
		}
	})
	start(func() { rt.reportLoop(ctx) })
	handlers := rt.handlers() //nolint:contextcheck // an early download outlives the build task that starts it
	journal := rt.taskJournal()
	var buildRunners []*tasks.Runner
	for _, pool := range []struct {
		typ   state.TaskType
		slots int
	}{{state.TaskBuild, max(1, rt.cfg.BuildSlots)}, {state.TaskPlan, planSlots}, {state.TaskInventory, inventorySlots}} {
		if handler, ok := handlers[pool.typ]; ok {
			buildRunners = append(buildRunners, tasks.New(tasks.Options{
				Client: rt.client, Interval: taskInterval, Announced: rt.nudged.Load, Log: rt.log.With("component", "tasks", "type", pool.typ),
				Handlers: map[state.TaskType]tasks.Handler{pool.typ: handler}, MaxConcurrent: pool.slots,
				ShutdownGrace: taskShutdownGrace, Journal: journal,
			}))
			delete(handlers, pool.typ)
		}
	}
	runner := tasks.New(tasks.Options{
		Client: rt.client, Interval: taskInterval, Announced: rt.nudged.Load, Log: rt.log.With("component", "tasks"),
		Handlers: handlers, ShutdownGrace: taskShutdownGrace, Journal: journal,
	})
	start(func() { runner.Run(ctx) })
	runners := []*tasks.Runner{runner}
	for _, r := range buildRunners {
		start(func() { r.Run(ctx) })
		runners = append(runners, r)
	}
	if sessions := rt.sessionRunner(taskInterval, journal); sessions != nil {
		start(func() { sessions.Run(ctx) })
		runners = append(runners, sessions)
	}
	if accesses := rt.accessRunner(taskInterval, journal); accesses != nil {
		start(func() { accesses.Run(ctx) })
		runners = append(runners, accesses)
	}
	start(func() { rt.nudges(ctx, runners...) })
	start(func() { rt.healthLoop(ctx) })
	start(func() { rt.metrics.Run(ctx) })
	if d, ok := rt.docker.(dbconn.Docker); ok {
		connections := dbconn.New(dbconn.Options{
			Docker: d, State: rt.verifiedState, Env: rt.workloadEnv, Record: rt.metrics.AddConnections, Log: rt.log.With("component", "dbconn"),
		})
		start(func() { connections.Run(ctx) })
	}
	start(func() { rt.traffic.Run(ctx) })
	start(func() {
		// Request metrics are optional: without the listener Caddy drops
		// its access lines (soft_start) and everything else runs as usual.
		if err := rt.traffic.Serve(ctx, rt.cfg.AccessLogAddr.String()); err != nil {
			rt.log.Warn("access log listener failed; no request metrics", "err", err, "addr", rt.cfg.AccessLogAddr.String())
		}
	})
	start(func() { rt.waf.Run(ctx) })
	start(func() {
		// Without the listener Coraza's writes fail fast on the refused
		// loopback connection; blocking keeps working (docs/22 §6.6).
		if err := rt.waf.Serve(ctx, rt.cfg.WafLogAddr.String()); err != nil {
			rt.log.Warn("web firewall record listener failed; no firewall events", "err", err, "addr", rt.cfg.WafLogAddr.String())
		}
	})
	start(func() { rt.links.Run(ctx, rt.reportLater) })
	start(func() { rt.ingress.RunCertificates(ctx, 0) })
	start(func() { rt.follow.Run(ctx) })
	if rt.clientCert != nil {
		start(func() { rt.clientCert.Run(ctx) })
	}
	start(func() { rt.runtimeLoop(ctx) })
	if rt.storages != nil {
		start(func() { rt.storages.Run(ctx) })
	}
	start(func() { rt.watchLoop(ctx) })
	start(func() { rt.registryCheck.Run(ctx) })
	start(func() { rt.self.Run(ctx) })
	start(func() { rt.dockerCheck.Run(ctx) })
	start(func() { rt.watchdog.Run(ctx) })
	rt.kickReconcile()

	err := syncState(ctx)
	cancel()
	wg.Wait()
	if rt.walArchive != nil {
		rt.walArchive.Stop(ctx)
	}
	if rt.bucketMirror != nil {
		rt.bucketMirror.Stop(ctx)
	}
	rt.monitor.Close()
	rt.rec.StopWatchers()
	if rt.daemonRun != nil && (err == nil || errors.Is(err, context.Canceled)) {
		rt.daemonRun.Stop() // a clean shutdown: the next run reports nothing
	}
	return err
}

// Self-watchdog deadlines (docs/03 §9): how long one unit of a loop's work
// may take before launchroomd counts itself as stuck and restarts.
const (
	reconcileDeadline = 20 * time.Minute
	reportDeadline    = 5 * time.Minute
	watchDeadline     = 5 * time.Minute
	healthDeadline    = 30 * time.Minute
)

// setupSelf records this run (unclean previous exits, crash output, boot
// time), creates the self-watchdog and the Docker reachability check.
func (rt *daemonRuntime) setupSelf() {
	run, err := hostinfo.StartRun(rt.cfg.DataDir, "/proc", rt.now())
	if err != nil {
		rt.log.Warn("could not record this run; restarts and crashes are not reported", "err", err)
	} else {
		rt.daemonRun = run
		if p := run.Status().PreviousExit; p != nil {
			rt.log.Warn("the previous launchroomd run ended without a clean shutdown", "lastSeen", p.At, "crashed", p.Panic != "")
		}
	}
	rt.self = watchdog.NewSelfWatch(watchdog.SelfWatchOptions{
		File: filepath.Join(rt.cfg.DataDir, hostinfo.HeartbeatFile), Now: rt.now, Log: rt.log.With("component", "selfwatch"),
		OnStall: func(note []byte) {
			if rt.daemonRun != nil {
				rt.daemonRun.WriteCrash(note)
			}
		},
	})
	ping := func(ctx context.Context) error { _, err := rt.docker.Info(ctx); return err }
	if rt.hostAPI {
		ping = func(ctx context.Context) error {
			api := rt.updateAPI()
			if api == nil {
				_, err := rt.docker.Info(ctx)
				return err
			}
			_, err := api.Ping(ctx, mobyclient.PingOptions{})
			return err
		}
	}
	rt.dockerCheck = hostinfo.NewDockerCheck(ping, rt.now, rt.kickReport)
}

// nudges keeps the realtime nudge subscription (docs/03 §4): "state.changed"
// fetches the desired state now, "task.available"/"logs.requested" lease now,
// "task.cancelled" heartbeats running tasks now (they learn of it at once).
// After every (re)subscription both happen once, since nudges sent while
// disconnected are lost. Polling continues regardless.
func (rt *daemonRuntime) nudges(ctx context.Context, runners ...*tasks.Runner) {
	nudge.Run(ctx, nudge.Options{
		CP: rt.client, ControlPlaneURL: rt.cfg.ControlPlaneURL, ControlPlaneBase: rt.client.ActiveBase,
		ServerID: rt.serverID, Fallback: rt.nudgeFallback,
		DaemonVersion: version, Log: rt.log.With("component", "nudge"),
		OnEvent: func(event string) {
			rt.log.Info("nudge received", "event", event)
			switch event {
			case state.NudgeStateChanged:
				notify(rt.stateKick)
			case state.NudgeTaskAvailable, state.NudgeLogsRequested:
				for _, r := range runners {
					r.Kick()
				}
			case state.NudgeTaskCancelled:
				for _, r := range runners {
					r.HeartbeatAll()
				}
			}
		},
		OnLost: func() { rt.setNudged(false, runners) },
		OnSubscribed: func() {
			notify(rt.stateKick)
			rt.setNudged(true, runners)
		},
	})
}

// setNudged records whether the nudge connection is up. Every runner leases
// once when it comes up, since nudges in between are lost, and once when it
// drops, which also ends the long wait between two polls.
func (rt *daemonRuntime) setNudged(up bool, runners []*tasks.Runner) {
	if was := rt.nudged.Swap(up); !up && !was {
		return // another failed attempt to connect
	}
	for _, r := range runners {
		r.Kick()
	}
}

func (rt *daemonRuntime) reconcileLoop(ctx context.Context) {
	reported := "" // the last pass result that was reported at once
	wait := controlplane.Jitter(reconcileInterval)
	for {
		select {
		case <-ctx.Done():
			return
		case <-rt.reconcileKick:
		case <-time.After(wait):
		}
		wait = controlplane.Jitter(reconcileInterval)
		cur := rt.store.Current()
		if cur == nil {
			continue
		}
		meshIP := rt.meshIP()
		rt.follow.Want(cur.State.System.ControlPlane.URL)
		rt.traffic.SetRoutes(cur.State.Routes)
		rt.waf.SetRoutes(cur.State.Routes)
		rt.syncRegistry(ctx, cur.State)
		// Repair drift (rules flushed or edited by something else) every
		// pass; containers joining a network check it again themselves.
		_ = rt.firewall.Sync(ctx)
		end := rt.self.Begin("a reconcile pass", reconcileDeadline)
		err := rt.rec.Reconcile(ctx, cur.State)
		if ctx.Err() == nil {
			rt.passes.Pass(rt.now(), err)
			rt.dockerCheck.ObservePass(err)
		}
		if err != nil && ctx.Err() == nil {
			rt.log.Warn("reconcile pass incomplete", "version", cur.State.Version, "err", err)
		}
		if docker.IsUnreachable(err) && rt.dockerBack(ctx, wait) {
			// After a boot every container has a new address, and Caddy
			// learns them from this pass (D194).
			end()
			wait = 0
			continue
		}
		rt.sweepAccessRoles(ctx)
		rt.sweepAccessHelpers(ctx)
		rt.syncSystem(ctx, cur.State)
		rt.logship.Sync(ctx, cur.State)
		if rt.walArchive != nil {
			rt.walArchive.Sync(ctx, cur.State)
		}
		if rt.bucketMirror != nil {
			rt.bucketMirror.Sync(ctx, cur.State)
		}
		end()
		if rt.meshIP() != meshIP {
			// The mesh address appeared or changed: publish mesh ports and
			// update the firewall right away (docs/05 §3).
			rt.log.Info("mesh address changed; reconciling again", "from", meshIP, "to", rt.meshIP())
			_ = rt.firewall.Sync(ctx)
			rt.kickReconcile()
		}
		// A pass that changed nothing has only new times to tell.
		if result := rt.passResult(err); result != reported || len(rt.rec.PendingEvents()) > 0 {
			reported = result
			rt.kickReport()
		} else {
			rt.reportLater()
		}
	}
}

// dockerBack waits until Docker answers again, at most limit.
func (rt *daemonRuntime) dockerBack(ctx context.Context, limit time.Duration) bool {
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	for {
		if _, err := rt.docker.ListNetworks(ctx); err == nil {
			return true
		}
		select {
		case <-ctx.Done():
			return false
		case <-time.After(500 * time.Millisecond):
		}
	}
}

// passResult is what a reconcile pass can change in a report.
func (rt *daemonRuntime) passResult(err error) string {
	version, workloads, ingress := rt.rec.Snapshot()
	return passFingerprint(err, version, workloads, ingress, rt.rec.VolumeDeletions())
}

// watchLoop looks at starting workloads every couple of seconds (D68):
// crashes, restarts and port issues reach the dashboard within seconds, and
// their output is shipped from the first line (logship startup followers).
func (rt *daemonRuntime) watchLoop(ctx context.Context) {
	tick := time.NewTicker(watchInterval)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
		end := rt.self.Begin("watching starting workloads", watchDeadline)
		if rt.rec.Watch(ctx) {
			rt.kickReport()
		}
		rt.logship.SyncStartup(ctx, rt.startupFollowed())
		end()
	}
}

const watchInterval = 2 * time.Second

// scheduleLoop starts scheduled workloads (cron services) at every due
// minute, a second after the minute begins; works offline like the reconciler.
func (rt *daemonRuntime) scheduleLoop(ctx context.Context) {
	for {
		now := time.Now()
		wait := now.Truncate(time.Minute).Add(time.Minute + time.Second).Sub(now)
		select {
		case <-ctx.Done():
			return
		case <-time.After(wait):
		}
		if rt.rec.RunDue(ctx, time.Now()) {
			rt.kickReconcile()
		}
	}
}

func (rt *daemonRuntime) reportLoop(ctx context.Context) {
	for rt.reports.wait(ctx) {
		end := rt.self.Begin("sending a report", reportDeadline)
		rep := rt.buildReport(ctx)
		if rep == nil {
			end()
			continue
		}
		err := rt.client.Report(ctx, rep)
		end()
		if err != nil {
			if ctx.Err() == nil {
				rt.log.Warn("sending report failed", "err", err, "seq", rep.Seq)
			}
			continue
		}
		// Accepted: these minutes, events and facts are delivered.
		rt.rec.AckEvents(rep.Events)
		rt.hib.AckEvents(rep.HibernationEvents)
		rt.metrics.Ack(rep.Metrics)
		if rep.Metrics != nil {
			rt.traffic.Ack(rep.Metrics.Requests)
			rt.traffic.AckAnalytics(rep.Metrics.Analytics)
			rt.waf.Ack(rep.Metrics.Waf)
		}
		if rep.Host != nil {
			rt.hardware.Ack(rep.Host.Hardware, rt.now())
			rt.client.AckRefusal(rep.Host.LastRefusal)
			if rt.daemonRun != nil {
				rt.daemonRun.Ack(rep.Host.Daemon)
			}
		}
		rt.watchdog.Ack(rep.ControlPlane)
	}
}

func (rt *daemonRuntime) buildReport(ctx context.Context) *state.Report {
	version, workloads, ingress := rt.rec.Snapshot()
	rejected := rt.rejected.Load()
	if version == 0 && rejected == nil {
		return nil
	}
	storages := rt.storageReport(ctx) // before the features: it settles one of them
	return &state.Report{
		TypeMeta:        state.NewTypeMeta(state.KindReport),
		ServerID:        rt.serverID,
		ObservedAt:      rt.now().UTC(),
		Seq:             rt.seq.Add(1),
		Full:            true, // reports are always complete snapshots
		AppliedVersion:  version,
		Workloads:       workloads,
		Host:            rt.hostStatus(ctx),
		Ingress:         ingress,
		StateRejected:   rejected,
		VolumeDeletions: rt.rec.VolumeDeletions(),
		Metrics:         rt.pendingMetrics(),
		WalArchives:     rt.walArchiveStatus(),
		Events:          rt.rec.PendingEvents(),
		ControlPlane:    rt.watchdog.Pending(),
		// Only groups of NodeState.hibernation: a dashboard that never
		// rendered one never sees these (docs/24 §9).
		Hibernation:       rt.hib.Status(),
		HibernationEvents: rt.hib.PendingEvents(),
		StaticSites:       rt.staticStatus(),
		BucketMirrors:     rt.bucketMirrorStatus(),
		Storage:           storages,
	}
}

// setupStatic prepares the static volume (D149). Without it (another
// Docker client, an unusable folder) the edge serves no static sites and
// the feature edgeStatic stays off.
func (rt *daemonRuntime) setupStatic(ctx context.Context, dc docker.Client) {
	sd, ok := dc.(staticsite.Docker)
	if !ok {
		return
	}
	m, err := staticsite.New(ctx, staticsite.Options{
		ServerID: string(rt.serverID), Docker: sd, Dir: rt.cfg.StaticDir,
		FreeMB: func(p string) (int64, bool) {
			fs, ok := hostinfo.Filesystem(p)
			return fs.FreeMB, ok
		},
		OnChange: func() {
			rt.kickReconcile()
			rt.kickReport()
		},
		Log: rt.log.With("component", "static"), Now: rt.now,
	})
	if err != nil {
		rt.log.Info("static sites are off on this server", "dir", rt.cfg.StaticDir, "err", err)
		return
	}
	rt.static = m
}

// staticStatus is Report.staticSites.
func (rt *daemonRuntime) staticStatus() []state.StaticSiteStatus {
	if rt.static == nil {
		return nil
	}
	return rt.static.Status()
}

// pendingMetrics merges the undelivered usage minutes, request minutes,
// analytics windows and firewall windows.
func (rt *daemonRuntime) pendingMetrics() *state.ReportMetrics {
	m := rt.metrics.Pending()
	reqs := rt.traffic.Pending()
	an := rt.traffic.PendingAnalytics()
	fw := rt.waf.Pending()
	if len(reqs) == 0 && len(an) == 0 && len(fw) == 0 {
		return m
	}
	if m == nil {
		m = &state.ReportMetrics{Host: []state.HostMetricSample{}, Workloads: []state.WorkloadMetricSample{}}
	}
	if over := len(reqs) - state.MaxRequestMetricSamples; over > 0 {
		reqs = reqs[over:]
	}
	if over := len(an) - state.MaxAnalyticsSamples; over > 0 {
		an = an[over:]
	}
	if over := len(fw) - state.MaxWafSamples; over > 0 {
		fw = fw[over:]
	}
	m.Requests = reqs
	m.Analytics = an
	m.Waf = fw
	return m
}

func (rt *daemonRuntime) hostStatus(ctx context.Context) *state.HostStatus {
	h := &state.HostStatus{CPUs: max(1, min(runtime.NumCPU(), 4096)), DaemonVersion: state.Semver(version)}
	ictx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	if info, err := rt.docker.Info(ictx); err == nil {
		if info.CPUs > 0 {
			h.CPUs = min(info.CPUs, 4096)
		}
		h.MemoryMB = max(info.MemoryMB, 0)
		if v := state.Label(info.Version); v.Validate() == nil {
			h.DockerVersion = v
		}
	}
	if fs, ok := hostinfo.Filesystem(rt.cfg.DataDir); ok {
		h.DiskTotalMB, h.DiskFreeMB = fs.TotalMB, fs.FreeMB
	}
	h.Health = withMemoryNow(rt.health.Load(), rt.collector.Memory(), rt.now())
	h.Mesh = rt.mesh.Status()
	h.Hardware = rt.hardware.ForReport(rt.now())
	h.Links = rt.links.Snapshot()
	h.Features = rt.features()
	h.ControlPlane = rt.follow.Status()
	h.Runtime = rt.runtimeStatus(h)
	if rt.publicIP != nil {
		h.PublicAddresses = rt.publicIP.Snapshot()
		if p := h.PublicAddresses; p != nil {
			if a, err := netip.ParseAddr(string(p.IPv4)); err == nil {
				p.BehindNat = hostinfo.BehindNAT(a)
			}
		}
	}
	if rt.registryCheck != nil {
		h.Registry = rt.registryCheck.Snapshot()
	}
	h.Docker = rt.dockerCheck.Snapshot()
	h.Reconcile = rt.passes.Snapshot()
	if rt.daemonRun != nil {
		h.Daemon = rt.daemonRun.Status()
	}
	h.LastRefusal = rt.client.LastRefusal()
	return h
}

// Host health and cleanup cadence (docs/04 §8).
const (
	healthInterval       = 5 * time.Minute
	cleanupFirstAfter    = 15 * time.Minute
	cleanupInterval      = 24 * time.Hour
	cleanupPressureGap   = 30 * time.Minute
	diskPressurePercent  = 85
	buildkitQueryTimeout = 2 * time.Minute
)

func (rt *daemonRuntime) setupHealth(dc docker.Client) {
	host, _ := dc.(docker.HostOps)
	rt.used = cleanup.NewUsedImages(filepath.Join(rt.cfg.DataDir, "used-images.json"), rt.now, rt.log.With("component", "cleanup"))
	rt.cleaner = cleanup.New(cleanup.Options{
		Used:   rt.used,
		Docker: dc, Host: host, RegistryPrefix: registry.DefaultAddress + "/",
		DesiredImages: rt.desiredImages, PruneBuildCache: rt.buildCachePrune,
		LeftoverPrefixes: []string{session.RecoveryPrefix},
		Log:              rt.log.With("component", "cleanup"), Now: rt.now,
	})
	rt.collector = hostinfo.New(hostinfo.Options{
		DataDir: rt.cfg.DataDir, Docker: host, BuildCacheMB: rt.buildCacheMB, ClockSkew: rt.client.ClockSkew, Now: rt.now,
		Building: func() bool { return len(rt.buildSlots) > 0 },
		LastCleanup: func() time.Time {
			if last := rt.cleaner.Last(); last != nil {
				return last.At
			}
			return time.Time{}
		},
	})
	stats, _ := dc.(docker.StatsOps)
	own, _ := dc.(docker.OwnOps)
	rt.metrics = metrics.New(metrics.Options{
		Disk: hostinfo.DockerDisk(host, rt.cfg.DataDir), Containers: dc, Stats: stats, Own: own,
		OnMinute: rt.reportLater, Now: rt.now, Log: rt.log.With("component", "metrics"),
	})
}

// collectHardware refreshes the hardware facts (at start and with every
// health snapshot); a change is sent with the next report.
func (rt *daemonRuntime) collectHardware(ctx context.Context) {
	h := hostinfo.Hardware(ctx, hostinfo.HardwareOptions{
		Engine: rt.docker.Info, Timezone: rt.cfg.HostTimezone, Kernel: hostinfo.KernelRelease, HostModel: rt.cfg.HostModel,
	})
	if h == nil {
		return
	}
	if raw, err := json.Marshal(h); err == nil && len(raw) > maxHardwareBytes {
		rt.log.Warn("hardware facts are unexpectedly large; not reporting them", "bytes", len(raw))
		return
	}
	rt.hardware.Set(h)
}

// maxHardwareBytes bounds the hardware facts (well above the ~0.5 KB seen in practice).
const maxHardwareBytes = 2048

// desiredImages are the images of the current NodeState (never cleaned up).
func (rt *daemonRuntime) desiredImages() []string {
	cur := rt.store.Current()
	if cur == nil {
		return nil
	}
	out := make([]string, 0, len(cur.State.Workloads)+2)
	for _, w := range cur.State.Workloads {
		out = append(out, string(w.Image))
	}
	for _, sys := range []state.SystemContainer{cur.State.System.Caddy.SystemContainer, cur.State.System.Buildkit} {
		if sys.Image != "" {
			out = append(out, string(sys.Image))
		}
	}
	if img := cur.State.System.Tailscale.Image; img != "" {
		out = append(out, string(img))
	}
	return out
}

// buildCachePrune prunes the BuildKit cache by age while keeping keepBytes
// (never --all), when this server runs buildkitd.
func (rt *daemonRuntime) buildCachePrune(context.Context) cleanup.BuildCachePrune {
	if rt.buildkit == nil || !rt.buildkit.Enabled() {
		return nil
	}
	return func(ctx context.Context, keepDuration time.Duration, keepBytes int64) (int64, error) {
		ctx, cancel := context.WithTimeout(ctx, buildkitQueryTimeout)
		defer cancel()
		c, err := rt.buildkit.Client(ctx)
		if err != nil {
			return 0, err
		}
		defer func() { _ = c.Close() }()
		ch := make(chan bkclient.UsageInfo)
		var freed int64
		done := make(chan struct{})
		go func() {
			defer close(done)
			for u := range ch {
				freed += u.Size
			}
		}()
		err = c.Prune(ctx, ch, bkclient.WithKeepOpt(keepDuration, keepBytes, 0, 0))
		close(ch)
		<-done
		return freed, err
	}
}

// buildCacheMB is the size of the BuildKit cache (ok=false without buildkitd).
func (rt *daemonRuntime) buildCacheMB(ctx context.Context) (int64, bool) {
	if rt.buildkit == nil || !rt.buildkit.Enabled() {
		return 0, false
	}
	ctx, cancel := context.WithTimeout(ctx, buildkitQueryTimeout)
	defer cancel()
	c, err := rt.buildkit.Client(ctx)
	if err != nil {
		return 0, false
	}
	defer func() { _ = c.Close() }()
	usage, err := c.DiskUsage(ctx)
	if err != nil {
		return 0, false
	}
	var total int64
	for _, u := range usage {
		total += max(u.Size, 0)
	}
	return total >> 20, true
}

// healthLoop collects host health every few minutes and runs the disk
// cleanup on schedule (daily) and under disk pressure (≥ 85 % used).
func (rt *daemonRuntime) healthLoop(ctx context.Context) {
	nextCleanup := rt.now().Add(controlplane.Jitter(cleanupFirstAfter))
	var lastCleanup time.Time
	wait := 10 * time.Second // first snapshot soon after start
	rt.collectHardware(ctx)
	for {
		if sleep(ctx, wait) != nil {
			return
		}
		wait = controlplane.Jitter(healthInterval)
		end := rt.self.Begin("the host health check", healthDeadline)
		rt.collectHardware(ctx)
		rt.measureDisk(ctx)
		h := rt.collectHealth(ctx)
		now := rt.now()
		trigger := state.CleanupTrigger("")
		switch {
		case !now.Before(nextCleanup) && len(rt.buildSlots) == 0: // a build needs the CPU and disk now
			trigger = state.CleanupScheduled
			nextCleanup = now.Add(controlplane.Jitter(cleanupInterval))
		case diskPressure(h) && now.Sub(lastCleanup) >= cleanupPressureGap:
			trigger = state.CleanupDiskPressure
		}
		if trigger == "" {
			end()
			continue
		}
		rt.cleaner.Run(ctx, trigger)
		lastCleanup = rt.now()
		rt.collectHealth(ctx)
		end()
	}
}

// newVolumeGap: a volume that is new since the last measurement is measured
// after this long. Moving one needs its size.
const newVolumeGap = 2 * time.Minute

func diskDue(since time.Duration, declared, measured map[state.VolumeID]state.HostName) bool {
	if measured == nil || since >= hostinfo.DiskBreakdownInterval {
		return true
	}
	if since < newVolumeGap {
		return false
	}
	for id, name := range declared {
		if measured[id] != name {
			return true
		}
	}
	return false
}

// volumeSizer measures volumes with the storage helper.
type volumeSizer struct {
	docker.Client
	*storage.Manager
}

// measureDisk measures the disk breakdown when it is due and no build runs:
// this server's volumes by size, and the WAL backlog.
func (rt *daemonRuntime) measureDisk(ctx context.Context) {
	now := rt.now()
	declared := map[state.VolumeID]state.HostName{}
	if cur := rt.store.Current(); cur != nil {
		for _, v := range cur.State.Volumes {
			declared[v.ID] = v.Name
		}
	}
	if rt.storages == nil || len(rt.buildSlots) > 0 || !diskDue(now.Sub(rt.diskAt), declared, rt.diskOf) {
		return
	}
	rt.diskAt, rt.diskOf = now, declared
	in := hostinfo.DiskBreakdownInput{Now: now, WalPendingSegments: -1, Declared: declared, Before: rt.disk.Load(), Log: rt.log}
	if st := rt.walArchiveStatus(); len(st) > 0 {
		in.WalPendingSegments = 0
		for _, s := range st {
			in.WalPendingSegments += s.PendingSegments
		}
	}
	if d := hostinfo.DiskBreakdown(ctx, volumeSizer{rt.docker, rt.storages}, string(rt.serverID), in); d != nil {
		rt.disk.Store(d)
	}
}

func (rt *daemonRuntime) collectHealth(ctx context.Context) *state.HostHealth {
	h := rt.collector.Collect(ctx)
	h.Cleanup = rt.cleaner.Last()
	h.Disk = rt.withStorageVolumes(rt.disk.Load())
	h.Firewall = rt.firewall.Status()
	// Read-only, from the host's process list (D164).
	h.Hardening = hostinfo.Hardening(ctx, hostinfo.HardeningOptions{Engine: rt.docker.Info, Mac: rt.cfg.HostOS == state.HostDarwin})
	if err := (&state.Report{TypeMeta: state.NewTypeMeta(state.KindReport), ServerID: rt.serverID, ObservedAt: h.CollectedAt, Seq: 1,
		Host: &state.HostStatus{CPUs: 1, DaemonVersion: state.Semver(version), Health: h}}).Validate(); err != nil {
		rt.log.Warn("host health snapshot is invalid; not reporting it", "err", err)
		return h
	}
	rt.health.Store(h)
	rt.reportLater()
	return h
}

// withMemoryNow is the health snapshot with the memory read for this report:
// the snapshot is minutes old, and the dashboard places services by what is
// free (docs/04 §7). The snapshot itself stays as it is.
func withMemoryNow(h *state.HostHealth, m *state.MemoryUsage, now time.Time) *state.HostHealth {
	if h == nil || m == nil {
		return h
	}
	now = now.UTC()
	m.MeasuredAt = &now
	fresh := *h
	fresh.Memory = m
	return &fresh
}

// diskPressure reports whether Docker's filesystem (or the data dir's, when
// Docker's root is not visible) is at least 85 % full, in space or inodes.
func diskPressure(h *state.HostHealth) bool {
	fs := h.DockerDisk
	if fs == nil {
		fs = h.DataDisk
	}
	if fs == nil {
		return false
	}
	space := fs.TotalMB > 0 && (fs.TotalMB-fs.FreeMB)*100 >= diskPressurePercent*fs.TotalMB
	inodes := fs.InodesTotal > 0 && (fs.InodesTotal-fs.InodesFree)*100 >= diskPressurePercent*fs.InodesTotal
	return space || inodes
}

func (rt *daemonRuntime) handlers() map[state.TaskType]tasks.Handler {
	h := map[state.TaskType]tasks.Handler{
		state.TaskLogs: logship.TaskHandler(rt.docker, rt.client),
		state.TaskRunOnce: tasks.RunOnceHandler(tasks.RunOnceOptions{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Docker: rt.docker, Client: rt.client,
			Policy: rt.policy, Forget: rt.tokens.Forget, ImageUsed: rt.used.Mark, Networks: rt.networks,
			Ports: rt.ports, NodeState: rt.verifiedState, VolumeReady: rt.volumeReady(),
		}),
	}
	if rt.builder != nil {
		h[state.TaskBuild] = build.Handler(build.HandlerOptions{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Builder: rt.builder, Client: rt.client,
			Slots: rt.buildSlots, Preempt: rt.buildPreempt, Forget: rt.tokens.Forget,
			Before: func(ctx context.Context) { rt.buildkit.BeforeBuild(ctx, rt.buildSlots) },
			Built:  func(image state.ImageRef) { rt.rec.PullEarly(context.Background(), image) },
		})
		h[state.TaskPlan] = build.Handler(build.HandlerOptions{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Builder: rt.builder, Client: rt.client,
			Slots: rt.planSlots, Forget: rt.tokens.Forget,
		})
		h[state.TaskInventory] = inventory.Handler(inventory.Options{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, BuildKit: rt.buildkit.WaitClient, Tokens: rt.tokens,
			RegistryHost: buildkitd.RegistryHost(), PublicRegistry: registry.DefaultAddress,
			WorkDir: filepath.Join(rt.cfg.DataDir, buildsDir), InsecureGitHosts: rt.cfg.InsecureGitHosts,
			AllowPrivateGit: rt.cfg.FirewallAllowPrivate,
			Slots:           rt.buildSlots, Preempt: rt.buildPreempt, Isolate: rt.firewall.Sync, Forget: rt.tokens.Forget,
			Log: rt.log.With("component", "inventory"), Now: rt.now,
		})
	}
	rt.addBackupHandlers(h)
	rt.addUpdateHandler(h)
	h[state.TaskCleanup] = rt.cleanupTask
	h[state.TaskCertRetry] = rt.certRetryTask
	h[state.TaskCronRequest] = rt.cronRequestTask
	h[state.TaskServerTest] = servertest.New(servertest.Options{
		Dir: rt.cfg.DataDir, Free: freeBytes, Now: rt.now, Log: rt.log.With("component", "servertest"),
	}).Handler()
	rt.addStorageHandlers(h)
	if d, ok := rt.docker.(dbmaint.Docker); ok {
		h[state.TaskDbMaintenance] = dbmaint.Handler(dbmaint.Options{
			Docker: d, Env: rt.workloadEnv, HostFree: rt.databaseFree, Now: rt.now, Log: rt.log.With("component", "dbmaint"),
		})
	}
	if d, ok := rt.docker.(dbpasswd.Docker); ok {
		h[state.TaskDbPassword] = dbpasswd.Handler(dbpasswd.Options{
			ServerID: rt.serverID, SealingKey: rt.sealingKey, Docker: d, Env: rt.workloadEnv, Log: rt.log.With("component", "dbpasswd"),
		})
	}
	if d, ok := rt.docker.(inspect.Docker); ok {
		h[state.TaskInspectContainer] = inspect.Handler(inspect.Options{
			Docker: d, Workload: rt.workloadSpec, Now: rt.now,
			Env: func(s *state.WorkloadSpec) (map[string]secret.Secret, error) {
				return sealed.OpenWorkloadEnv(s.Env, rt.sealingKey, rt.serverID, s.ID)
			},
		})
	}
	if d, ok := rt.docker.(docker.ForeignOps); ok {
		h[state.TaskHostInspection] = hostinspect.Handler(hostinspect.Options{Docker: d, Log: rt.log.With("component", "hostinspect"), Now: rt.now})
	}
	rt.addScreenshotHandler(h)
	rt.addHibernationHandlers(h)
	return h
}

// freeBytes is the free space of dir's filesystem (the server test's disk part).
func freeBytes(dir string) (int64, bool) {
	fs, ok := hostinfo.Filesystem(dir)
	return fs.FreeMB << 20, ok
}

// cleanupTask frees disk now ("Free space now", task cleanup): the
// disk-pressure cleanup with trigger manual, then a fresh health snapshot.
func (rt *daemonRuntime) cleanupTask(ctx context.Context, _ state.Task) (state.TaskResults, error) {
	res := rt.cleaner.Run(ctx, state.CleanupManual)
	if ctx.Err() != nil {
		return state.TaskResults{}, ctx.Err()
	}
	rt.collectHealth(ctx)
	rt.kickReport() // someone waits for the free space
	return state.TaskResults{Cleanup: &res}, nil
}

// certRetryTask tries obtaining certificates for the task's hosts again
// now (task cert_retry); the outcome shows in the certificate statuses.
func (rt *daemonRuntime) certRetryTask(ctx context.Context, t state.Task) (state.TaskResults, error) {
	spec, ok := t.Spec.(*state.CertRetrySpec)
	if !ok {
		return state.TaskResults{}, errors.New("cert_retry: unexpected spec")
	}
	started, err := rt.ingress.RetryCertificates(ctx, context.WithoutCancel(ctx), spec.Hosts)
	if err != nil {
		return state.TaskResults{}, err
	}
	rt.log.Info("certificate retry started", "hosts", started)
	rt.kickReport()
	return state.TaskResults{}, nil
}

// cronRequestTask sends a cron's request now (task cron_request, Run now,
// D139) and reports how it went; the schedule goes on unchanged.
func (rt *daemonRuntime) cronRequestTask(ctx context.Context, t state.Task) (state.TaskResults, error) {
	spec, ok := t.Spec.(*state.CronRequestTaskSpec)
	if !ok {
		return state.TaskResults{}, errors.New("cron_request: unexpected spec")
	}
	res, err := rt.rec.RunCronRequestNow(ctx, spec.Workload)
	if err != nil {
		return state.TaskResults{}, err
	}
	rt.kickReport()
	return state.TaskResults{CronRequest: &res}, nil
}

// verifiedState is the verified NodeState (nil before the first one).
func (rt *daemonRuntime) verifiedState() *state.NodeState {
	if cur := rt.store.Current(); cur != nil {
		return cur.State
	}
	return nil
}

// workloadSpec is a workload of the verified NodeState (nil when absent).
func (rt *daemonRuntime) workloadSpec(id state.WorkloadID) *state.WorkloadSpec {
	cur := rt.store.Current()
	if cur == nil {
		return nil
	}
	return cur.State.Workload(id)
}

// forwardAuthOrigins are the origins protected routes may use for forward auth
// (local policy floor, docs/03 §8): the configured control-plane URL's
// origin, the adopted canonical origin once it verified (docs/03 §4.2; never
// an unverified pushed one) and http://<ip:port> of every allowed local
// upstream (the control-plane host's dashboard on 127.0.0.1:8000). Ports are
// always explicit.
func forwardAuthOrigins(cp, adopted *url.URL, local []netip.AddrPort) []string {
	var out []string
	for _, u := range []*url.URL{cp, adopted} {
		if o := explicitOrigin(u); o != "" && !slices.Contains(out, o) {
			out = append(out, o)
		}
	}
	for _, ap := range local {
		out = append(out, "http://"+ap.String())
	}
	return out
}

// explicitOrigin is "scheme://host:port" with the port always present ("" for
// anything but http(s) with a host).
func explicitOrigin(u *url.URL) string {
	if u == nil || (u.Scheme != "http" && u.Scheme != "https") || u.Hostname() == "" {
		return ""
	}
	port := u.Port()
	if port == "" {
		port = "80"
		if u.Scheme == "https" {
			port = "443"
		}
	}
	return u.Scheme + "://" + net.JoinHostPort(strings.ToLower(u.Hostname()), port)
}

// reachabilityDial is where Caddy proxies the reachability check: the ask
// server's fixed loopback address (none when it listens on a random port).
func reachabilityDial(ask netip.AddrPort) string {
	if ask.Port() == 0 {
		return ""
	}
	return ask.String()
}

// taskJournal opens the record of started task attempts shared by every
// runner (docs/03 §7.1). A corrupt file is moved aside and a new one
// started: the record is a second line of defence behind the bound
// response signatures, and no task could run while it is unreadable.
func (rt *daemonRuntime) taskJournal() *tasks.Journal {
	path := filepath.Join(rt.cfg.DataDir, taskJournalFile)
	j, err := tasks.OpenJournal(path, rt.now)
	if err == nil {
		return j
	}
	rt.log.Error("task journal unreadable; starting a new one", "err", err)
	if rerr := os.Rename(path, path+".corrupt"); rerr != nil {
		rt.log.Error("could not move the task journal aside", "err", rerr)
	}
	if j, err = tasks.OpenJournal(path, rt.now); err != nil {
		rt.log.Error("task journal unusable; started tasks are remembered in memory only", "err", err)
		j, _ = tasks.OpenJournal("", rt.now)
	}
	return j
}
