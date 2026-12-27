package guard

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/netip"
	"path"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/mount"

	"github.com/vantezzen/launchroom/daemon/internal/browser"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// class is the kind of container a create request asks for. Each class has
// its own field allow-list and checks; anything that is not one of
// launchroom's system containers is a workload and gets the full policy
// floor (policy.CheckContainer).
type class int

const (
	classWorkload class = iota + 1
	classCaddy
	classTailscale
	classBuildkit
	classAmbassador
	classVolumeHelper
	classAccessHelper
	classUpdater
	// classForeignRead is the never-started helper that mounts another
	// platform's volume read-only for a same-host copy (D142).
	classForeignRead
	// classStaticRead is the never-started helper a static site's files are
	// read from: an app image, no network, no mounts (D149).
	classStaticRead
	// classBrowser is the site preview browser (D166): the pinned browser
	// image, launchroomd's exact flags, only the browser network.
	classBrowser
	// The storage helpers (D170, storage.go): the pinned tools image with
	// exactly the container internal/storagevol builds.
	classStorageProbe
	classStorageSetup
	classStorageFormat
	classStorageIdentify
	classStorageData
)

const (
	accessHelperMaxSleep = 5 * 60 * 60
	dockerSocket         = "/var/run/docker.sock"
	tunDevice            = "/dev/net/tun"
	unprivilegedPortsCtl = "net.ipv4.ip_unprivileged_port_start"
)

var (
	reNumericUser  = regexp.MustCompile(`^[0-9]{1,10}:[0-9]{1,10}$`)
	reSleepSeconds = regexp.MustCompile(`^[1-9][0-9]{0,4}$`)
	reLocalImage   = regexp.MustCompile(`^lr-[a-z0-9][a-z0-9-]{0,62}:[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$`)
	reUser         = regexp.MustCompile(`^[a-z_][a-z0-9_-]{0,31}$|^[0-9]{1,10}(:[0-9]{1,10})?$`)
	reGroup        = regexp.MustCompile(`^[0-9]{1,10}$`)
	reExtraHost    = regexp.MustCompile(`^[a-z0-9][a-z0-9.-]{0,252}:[0-9a-f.:]{2,45}$`)
)

func reflect0(v any) reflect.Value { return reflect.Indirect(reflect.ValueOf(v)) }

func classify(name string, labels map[string]string) class {
	if cls, ok := storageClasses[labels[names.LabelHelper]]; ok && labels[names.LabelRole] != names.RoleUpdater {
		return cls
	}
	switch {
	case labels[names.LabelRole] == names.RoleUpdater:
		return classUpdater
	case labels[names.LabelHelper] == names.HelperVolume:
		return classVolumeHelper
	case labels[names.LabelHelper] == "access":
		return classAccessHelper
	case labels[names.LabelHelper] == names.HelperForeignRead:
		return classForeignRead
	case labels[names.LabelHelper] == names.HelperStatic:
		return classStaticRead
	case labels[names.LabelHelper] == names.HelperBrowser:
		return classBrowser
	}
	switch name {
	case names.CaddyContainer:
		return classCaddy
	case names.TailscaleContainer:
		return classTailscale
	case names.BuildkitContainer:
		return classBuildkit
	case names.AmbassadorContainer:
		return classAmbassador
	}
	return classWorkload
}

// Fields every class may set (the moby structs' Go field names; embedded
// structs such as Resources are flattened). Everything else must be zero.
var (
	baseConfigFields = []string{"Image", "Entrypoint", "Cmd", "Env", "Labels", "User", "ExposedPorts", "StopSignal", "StopTimeout", "NetworkDisabled"}
	baseHostFields   = []string{"NetworkMode", "RestartPolicy", "CapDrop", "CapAdd", "SecurityOpt", "Init", "NanoCPUs", "Memory", "MemorySwap", "PidsLimit", "CPUShares", "LogConfig", "Mounts", "PortBindings"}
	endpointFields   = []string{"Aliases", "GwPriority"}
)

// systemShape describes one of launchroom's system containers.
type systemShape struct {
	// component is the policy.SystemImageDigests key ("" = a local lr- image).
	component string
	name      string
	labelKind string // launchroom.system value
	// network is "host" or the managed network the container runs on.
	network     string
	capAdd      []string
	capDropAll  bool
	securityOpt []string
	// securityOptAlt is the one other exact set allowed (nil = none).
	securityOptAlt []string
	volumes        []string
	extraHost      []string // extra HostConfig fields
	// putRoots are where archive uploads may write ("" = none).
	putRoots []string
	// exec is the allowed argv prefix for execs (nil = no exec at all).
	exec []string
	// execExact requires the argv to equal exec.
	execExact bool
	// The process: Entrypoint and Cmd must equal these exactly (nil = the
	// image's own), User must be one of users ("" = the image's own user)
	// and Env must pass env (nil = no Env at all). Without these a
	// digest-pinned image could still run any argv as root (HOST-2).
	entrypoint, cmd []string
	users           []string
	env             func([]string) error
}

var shapes = map[class]systemShape{
	classCaddy: {
		component: names.SystemCaddy, name: names.CaddyContainer, labelKind: names.SystemCaddy, network: "host",
		capAdd: []string{"NET_BIND_SERVICE"}, capDropAll: true, securityOpt: []string{policy.NoNewPrivileges},
		volumes: []string{names.CaddyDataVolume, names.CaddyConfigVolume, names.StaticVolume}, putRoots: []string{"/data"},
		// caddy.ContainerSpec: the image's entrypoint, its admin API on loopback.
		cmd: []string{"caddy", "run", "--resume"}, users: []string{""}, env: caddyEnv,
	},
	classTailscale: {
		component: names.SystemTailscale, name: names.TailscaleContainer, labelKind: names.SystemTailscale, network: "host",
		capAdd: []string{"NET_ADMIN", "NET_RAW"}, capDropAll: true, securityOpt: []string{policy.NoNewPrivileges},
		volumes: []string{names.TailscaleStateVolume}, extraHost: []string{"Devices"}, exec: []string{"tailscale"},
		// mesh.ContainerSpec: kernel-mode tailscaled with its fixed paths.
		entrypoint: []string{"tailscaled"},
		cmd: []string{
			"--state=/var/lib/tailscale/tailscaled.state", "--statedir=/var/lib/tailscale",
			"--socket=/var/run/tailscale/tailscaled.sock", "--tun=tailscale0",
		},
		users: []string{""},
	},
	classBuildkit: {
		component: names.SystemBuildkit, name: names.BuildkitContainer, labelKind: names.SystemBuildkit, network: names.BuildkitNetwork,
		securityOpt: []string{"seccomp=unconfined", "apparmor=unconfined"},
		// Hosts that restrict user namespaces: the installers' AppArmor
		// profile (unconfined plus userns) instead of unconfined (D58).
		securityOptAlt: []string{"seccomp=unconfined", "apparmor=" + names.BuildkitAppArmorProfile},
		volumes:        []string{names.BuildkitStateVolume},
		// Builds lose every contest for the host (D59): a block I/O weight
		// and a raised OOM score, never a lowered one.
		extraHost: []string{"MaskedPaths", "ReadonlyPaths", "ExtraHosts", "BlkioWeight", "OomScoreAdj"},
		putRoots:  []string{"/home/user/.config"}, exec: []string{"buildctl", "dial-stdio"}, execExact: true,
		// buildkitd.ContainerSpec: the rootless image's own entrypoint
		// (rootlesskit buildkitd) as its non-root user, with fixed flags.
		// The relaxed seccomp, AppArmor and /proc above are safe only for
		// that unprivileged user in its own user namespace: never root,
		// never another program.
		cmd:   []string{"--config", "/home/user/.config/buildkit/buildkitd.toml", "--oci-worker-net=host"},
		users: []string{"", "1000:1000"},
	},
	classAmbassador: {
		name: names.AmbassadorContainer, labelKind: names.SystemAmbassador, network: names.AmbassadorNetwork,
		capDropAll: true, securityOpt: []string{policy.NoNewPrivileges},
		volumes: []string{names.AmbassadorConfigVolume}, extraHost: []string{"ReadonlyRootfs", "Sysctls"}, putRoots: []string{"/config"},
		// ambassadord.ContainerSpec: the image's entrypoint as nobody.
		users: []string{"65534:65534"},
	},
}

// caddyEnv allows exactly CADDY_ADMIN set to a loopback address (Caddy
// runs with the host network: its admin API must never listen elsewhere).
func caddyEnv(env []string) error {
	if len(env) != 1 {
		return fmt.Errorf("env must be exactly CADDY_ADMIN=<loopback ip:port>")
	}
	v, ok := strings.CutPrefix(env[0], "CADDY_ADMIN=")
	ap, err := netip.ParseAddrPort(v)
	if !ok || err != nil || !ap.Addr().IsLoopback() || ap.Port() == 0 || ap.Addr().Zone() != "" {
		return fmt.Errorf("env must be exactly CADDY_ADMIN=<loopback ip:port>, got %q", state.Shorten(env[0], 64))
	}
	return nil
}

// createContainer checks POST /containers/create and forwards the
// re-encoded body.
func (s *Server) createContainer(w http.ResponseWriter, r *http.Request, q *request) error {
	var req container.CreateRequest
	if err := decodeStrict(r, &req); err != nil {
		return err
	}
	if req.Config == nil || req.HostConfig == nil {
		return deny("config and host config are required")
	}
	name := q.query.Get("name")
	if name == "" {
		return deny("containers need a generated name (lr-…)")
	}
	if err := s.checkCreate(r.Context(), name, &req); err != nil {
		return err
	}
	body, err := encode(req)
	if err != nil {
		return err
	}
	query := map[string][]string{"name": {name}}
	if p := q.query.Get("platform"); p != "" {
		query["platform"] = []string{p}
	}
	return s.forward(w, r, q, q.apiPath("/containers/create"), query, body, "application/json")
}

// checkCreate is the policy decision for one container (exported for tests
// through CheckCreate).
func (s *Server) checkCreate(ctx context.Context, name string, req *container.CreateRequest) error {
	cfg, hc := req.Config, req.HostConfig
	cls := classify(name, cfg.Labels)
	pol := s.Policy()

	cfgAllowed, hostAllowed := slices.Clone(baseConfigFields), slices.Clone(baseHostFields)
	switch cls {
	case classUpdater:
		cfgAllowed = append(cfgAllowed, "WorkingDir", "Tty")
		hostAllowed = append(hostAllowed, "GroupAdd")
	case classAccessHelper:
		hostAllowed = append(hostAllowed, "ReadonlyRootfs")
	case classBrowser:
		hostAllowed = append(hostAllowed, "ReadonlyRootfs", "Tmpfs", "OomScoreAdj")
	case classStorageProbe, classStorageSetup, classStorageFormat, classStorageIdentify, classStorageData:
		// Compared as a whole (checkStorageHelper).
		cfgAllowed = append(cfgAllowed, "OpenStdin", "StdinOnce")
		hostAllowed = append(hostAllowed, "ReadonlyRootfs", "Devices", "DeviceCgroupRules")
	case classWorkload:
		// Bounded by policy.CheckContainer (D130).
		hostAllowed = append(hostAllowed, "ShmSize", "Tmpfs")
	default:
		if sh, ok := shapes[cls]; ok {
			hostAllowed = append(hostAllowed, sh.extraHost...)
		}
	}
	if f := nonZeroOutside(reflect.ValueOf(*cfg), cfgAllowed); len(f) > 0 {
		return deny("container %s: config fields %s are not allowed", name, strings.Join(f, ", "))
	}
	if f := nonZeroOutside(reflect.ValueOf(*hc), hostAllowed); len(f) > 0 {
		return deny("container %s: host config fields %s are not allowed", name, strings.Join(f, ", "))
	}
	endpoints := map[string]bool{}
	if nc := req.NetworkingConfig; nc != nil {
		for n, ep := range nc.EndpointsConfig {
			if ep != nil {
				if f := nonZeroOutside(reflect.ValueOf(*ep), endpointFields); len(f) > 0 {
					return deny("container %s: endpoint fields %s are not allowed", name, strings.Join(f, ", "))
				}
			}
			endpoints[n] = true
		}
	}

	if cls != classUpdater {
		if !isManaged(cfg.Labels) {
			return deny("container %s must carry launchroom.managed=true and a valid launchroom.server label", name)
		}
		if !names.ReObjectName.MatchString(name) {
			return deny("container name %q is not a generated name (lr-…)", state.Shorten(name, 64))
		}
	}

	switch cls {
	case classUpdater:
		return s.checkUpdater(ctx, name, cfg, hc, endpoints)
	case classVolumeHelper:
		return s.checkVolumeHelper(ctx, name, cfg, hc, endpoints)
	case classForeignRead:
		return s.checkForeignRead(ctx, name, cfg, hc, endpoints)
	case classStaticRead:
		return checkStaticRead(name, cfg, hc, endpoints)
	case classBrowser:
		return s.checkBrowser(ctx, name, cfg, hc, endpoints, pol)
	case classAccessHelper:
		return s.checkAccessHelper(ctx, name, cfg, hc, endpoints, pol)
	case classWorkload:
		if strings.HasPrefix(name, names.SystemPrefix) {
			return deny("%s… names are reserved for launchroom's system containers", names.SystemPrefix)
		}
		if err := policy.CheckContainer(cfg, hc, pol); err != nil {
			return deny("container %s: %v", name, err)
		}
		if err := s.checkImportNetwork(ctx, string(hc.NetworkMode), cfg.Labels, endpoints); err != nil {
			return err
		}
		if err := s.checkNetworks(ctx, string(hc.NetworkMode), endpoints, false); err != nil {
			return err
		}
		return s.checkMounts(ctx, cls, hc, nil)
	case classStorageProbe, classStorageSetup, classStorageFormat, classStorageIdentify, classStorageData:
		return s.checkStorageHelper(ctx, cls, name, "", cfg, hc, endpoints)
	}
	return s.checkSystem(ctx, cls, name, cfg, hc, endpoints, pol)
}

func (s *Server) checkSystem(ctx context.Context, cls class, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool, pol policy.Config) error {
	sh := shapes[cls]
	if name != sh.name || cfg.Labels[names.LabelSystem] != sh.labelKind {
		return deny("container %s: system containers need their own name and launchroom.system label", name)
	}
	if sh.component != "" {
		if err := policy.CheckSystemImage(sh.component, state.ImageRef(cfg.Image), pol); err != nil {
			return deny("container %s: %v", name, err)
		}
	} else if !reLocalImage.MatchString(cfg.Image) {
		return deny("container %s: image %q must be launchroomd's locally built lr- image", name, state.Shorten(cfg.Image, 96))
	}
	if err := checkProcess(sh, cfg); err != nil {
		return deny("container %s: %v", name, err)
	}
	if string(hc.NetworkMode) != sh.network {
		return deny("container %s: network mode %q is not allowed (want %s)", name, hc.NetworkMode, sh.network)
	}
	if sh.network == "host" {
		if len(endpoints) > 0 || len(hc.PortBindings) > 0 {
			return deny("container %s: host-network system containers attach no networks and publish no ports", name)
		}
	} else if err := s.checkNetworks(ctx, sh.network, endpoints, true); err != nil {
		return err
	}
	if len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 {
		return deny("container %s: system containers publish no ports", name)
	}
	if sh.capDropAll && !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) {
		return deny("container %s: cap-drop ALL is required", name)
	}
	if !sh.capDropAll && len(hc.CapDrop) > 0 {
		return deny("container %s: unexpected cap-drop", name)
	}
	for _, c := range hc.CapAdd {
		if !slices.Contains(sh.capAdd, strings.TrimPrefix(strings.ToUpper(c), "CAP_")) {
			return deny("container %s: capability %s is not allowed", name, c)
		}
	}
	if !sameSet(hc.SecurityOpt, sh.securityOpt) && (sh.securityOptAlt == nil || !sameSet(hc.SecurityOpt, sh.securityOptAlt)) {
		return deny("container %s: security options %v are not allowed (want %v)", name, hc.SecurityOpt, sh.securityOpt)
	}
	if err := checkLogConfig(hc.LogConfig); err != nil {
		return deny("container %s: %v", name, err)
	}
	if hc.PidsLimit == nil || *hc.PidsLimit <= 0 || (hc.Memory <= 0 && cls != classBuildkit) {
		return deny("container %s: memory and pids limits are required", name)
	}
	if err := s.checkMounts(ctx, cls, hc, sh.volumes); err != nil {
		return err
	}
	switch cls {
	case classTailscale:
		if len(hc.Devices) != 1 || hc.Devices[0].PathOnHost != tunDevice || hc.Devices[0].PathInContainer != tunDevice || hc.Devices[0].CgroupPermissions != "rwm" {
			return deny("container %s: only %s may be mapped", name, tunDevice)
		}
	case classBuildkit:
		if len(hc.MaskedPaths) > 0 || len(hc.ReadonlyPaths) > 0 {
			return deny("container %s: masked/read-only paths may only be emptied", name)
		}
		if hc.OomScoreAdj < 0 || hc.OomScoreAdj > 1000 {
			return deny("container %s: the OOM score may only be raised (0–1000)", name)
		}
		if hc.CPUShares < 0 || hc.CPUShares > 1024 || hc.BlkioWeight != 0 && (hc.BlkioWeight < 10 || hc.BlkioWeight > 1000) {
			return deny("container %s: builds may only get a default or lower CPU weight and a valid I/O weight", name)
		}
		// Swap is bounded like memory: never unlimited (-1) on top of a limit.
		if hc.Memory > 0 && hc.MemorySwap != 0 && hc.MemorySwap < hc.Memory {
			return deny("container %s: builds may only get bounded swap", name)
		}
		for _, h := range hc.ExtraHosts {
			if !reExtraHost.MatchString(h) {
				return deny("container %s: extra host %q is not allowed", name, state.Shorten(h, 64))
			}
		}
	case classAmbassador:
		if len(hc.Sysctls) != 1 || hc.Sysctls[unprivilegedPortsCtl] != "0" {
			return deny("container %s: only %s=0 is allowed", name, unprivilegedPortsCtl)
		}
		if !hc.ReadonlyRootfs || hc.Init == nil || !*hc.Init || hc.NanoCPUs <= 0 {
			return deny("container %s: read-only root, init and a CPU limit are required", name)
		}
	}
	return nil
}

// checkProcess pins what a system container runs: its argv, user and
// environment are launchroomd's, never chosen per request.
func checkProcess(sh systemShape, cfg *container.Config) error {
	if !slices.Equal(cfg.Entrypoint, sh.entrypoint) || !slices.Equal(cfg.Cmd, sh.cmd) {
		return fmt.Errorf("entrypoint %q and command %q are not allowed (want %q and %q)",
			shortArgv(cfg.Entrypoint), shortArgv(cfg.Cmd), sh.entrypoint, sh.cmd)
	}
	if !slices.Contains(sh.users, cfg.User) {
		return fmt.Errorf("user %q is not allowed", state.Shorten(cfg.User, 32))
	}
	if sh.env == nil {
		if len(cfg.Env) > 0 {
			return fmt.Errorf("env is not allowed")
		}
		return nil
	}
	return sh.env(cfg.Env)
}

// shortArgv bounds an argv for a refusal message.
func shortArgv(argv []string) []string {
	out := make([]string, 0, min(len(argv), 8))
	for _, a := range argv[:min(len(argv), 8)] {
		out = append(out, state.Shorten(a, 64))
	}
	return out
}

// checkImportNetwork lets a database import's throwaway join the import
// relay's network (lr-system-import, D142) as a second network beside its
// environment network; it then drops it from endpoints, so every other
// network goes through checkNetworks. Nothing else may join it.
func (s *Server) checkImportNetwork(ctx context.Context, mode string, labels map[string]string, endpoints map[string]bool) error {
	if !endpoints[names.ImportNetwork] && mode != names.ImportNetwork {
		return nil
	}
	if h := labels[names.LabelHelper]; h != names.HelperImport && h != names.HelperImportCheck {
		return deny("only import throwaways join %s", names.ImportNetwork)
	}
	if mode == names.ImportNetwork {
		return deny("an import throwaway runs on its environment network and joins %s beside it", names.ImportNetwork)
	}
	info, _, err := s.inspectNetwork(ctx, nil, names.ImportNetwork)
	if err != nil {
		return err
	}
	if !isManaged(info.Labels) || info.Name != names.ImportNetwork {
		return notManaged("network", names.ImportNetwork)
	}
	delete(endpoints, names.ImportNetwork)
	return nil
}

// checkForeignRead: the helper of a same-host volume copy (D142, docs/09
// R54): the volume helper image, created and never started (the guard
// refuses the start, every exec and every upload), no network, no
// capabilities, exactly one volume mounted read-only at /data. The volume
// is another platform's: it exists, carries no launchroom label, belongs to
// no compose project of the install, uses the local driver without driver
// options (o=bind would expose a host folder). Only while the host switch
// allows volume reads.
// checkStaticRead allows the static-site helper (D149): created from an app
// image of launchroom's registry and never started (opContainerStart refuses
// it, archive uploads too), so the only thing it is good for is reading the
// image's files through the archive endpoint.
func checkStaticRead(name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool) error {
	switch {
	case !names.ReStaticHelper.MatchString(name):
		return deny("static helper name %q is not generated", state.Shorten(name, 64))
	case state.ImageRef(cfg.Image).Validate() != nil || !strings.HasPrefix(cfg.Image, state.RegistryAddress+"/apps/"):
		return deny("static helpers are created from an app image of launchroom's registry")
	case string(hc.NetworkMode) != "none" || !cfg.NetworkDisabled || len(endpoints) > 0:
		return deny("static helpers have no network")
	case !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) || len(hc.CapAdd) > 0:
		return deny("static helpers drop every capability")
	case len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 || len(cfg.Env) > 0 || cfg.User != "":
		return deny("static helpers have no ports, environment or user")
	case len(hc.Mounts) > 0:
		return deny("static helpers mount nothing")
	}
	return nil
}

// checkBrowser: the site preview browser (D166, docs/09 R63). The pinned
// browser image with exactly launchroomd's entrypoint and flags (the proxy
// flag names the browser network's gateway; the dev flag that ignores
// certificates is never accepted), as nobody, only on lr-system-browser,
// cap-drop ALL, no-new-privileges, a read-only root with one /tmp tmpfs,
// an init, bounded memory without swap, CPU, pids and a raised OOM score,
// no environment, mounts, ports or restart. Execs and uploads are refused
// (no shape).
func (s *Server) checkBrowser(ctx context.Context, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool, pol policy.Config) error {
	switch {
	case !names.ReBrowser.MatchString(name):
		return deny("browser name %q is not generated", state.Shorten(name, 64))
	case policy.CheckSystemImage(names.SystemBrowser, state.ImageRef(cfg.Image), pol) != nil:
		return deny("browsers run the pinned browser image only")
	case cfg.User != browser.User || len(cfg.Env) > 0 || cfg.NetworkDisabled:
		return deny("browsers run as %s without environment", browser.User)
	case !slices.Equal(cfg.Entrypoint, browser.Entrypoint):
		return deny("browser entrypoint %q is not allowed", shortArgv(cfg.Entrypoint))
	case string(hc.NetworkMode) != names.BrowserNetwork || len(endpoints) > 1 || len(endpoints) == 1 && !endpoints[names.BrowserNetwork]:
		return deny("browsers run on %s only", names.BrowserNetwork)
	case len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 || len(hc.Mounts) > 0:
		return deny("browsers publish no ports and mount nothing")
	case !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) || len(hc.CapAdd) > 0:
		return deny("browsers drop every capability")
	case !sameSet(hc.SecurityOpt, []string{policy.NoNewPrivileges}):
		return deny("browsers run with no-new-privileges only")
	case !hc.ReadonlyRootfs || hc.Init == nil || !*hc.Init:
		return deny("browsers need a read-only root and an init")
	case len(hc.Tmpfs) != 1 || hc.Tmpfs[browser.Tmp] != browser.TmpfsOptions:
		return deny("browsers get exactly %s as tmpfs (%s)", browser.Tmp, browser.TmpfsOptions)
	case hc.Memory <= 0 || hc.Memory > browser.MemoryBytes || hc.MemorySwap != hc.Memory:
		return deny("browsers need a memory limit of at most %d bytes without swap", browser.MemoryBytes)
	case hc.NanoCPUs <= 0 || hc.NanoCPUs > browser.NanoCPUs || hc.CPUShares < 0 || hc.CPUShares > 1024:
		return deny("browsers need a CPU limit of at most one core and a default or lower weight")
	case hc.PidsLimit == nil || *hc.PidsLimit <= 0 || *hc.PidsLimit > browser.Pids:
		return deny("browsers need a pids limit of at most %d", browser.Pids)
	case hc.OomScoreAdj < 0 || hc.OomScoreAdj > 1000:
		return deny("the OOM score may only be raised (0–1000)")
	case hc.RestartPolicy.Name != "" && hc.RestartPolicy.Name != container.RestartPolicyDisabled:
		return deny("browsers are never restarted")
	}
	if err := checkLogConfig(hc.LogConfig); err != nil {
		return deny("container %s: %v", name, err)
	}
	info, raw, err := s.inspectNetwork(ctx, nil, names.BrowserNetwork)
	if err != nil {
		return err
	}
	if !isManaged(info.Labels) || info.Name != names.BrowserNetwork {
		return notManaged("network", names.BrowserNetwork)
	}
	subnet, ok := singleSubnet(raw)
	if !ok {
		return deny("%s must have exactly one IPv4 subnet", names.BrowserNetwork)
	}
	if !browser.SameArgs(cfg.Cmd, browser.Gateway(subnet)) {
		return deny("browser flags %q are not launchroomd's", shortArgv(cfg.Cmd))
	}
	return nil
}

// singleSubnet reads the one IPv4 subnet of a network inspect answer.
func singleSubnet(raw []byte) (netip.Prefix, bool) {
	var n struct {
		IPAM struct {
			Config []struct {
				Subnet string
			}
		}
	}
	if json.Unmarshal(raw, &n) != nil || len(n.IPAM.Config) != 1 {
		return netip.Prefix{}, false
	}
	p, err := netip.ParsePrefix(n.IPAM.Config[0].Subnet)
	if err != nil || !p.Addr().Is4() || p.Masked() != p {
		return netip.Prefix{}, false
	}
	return p, true
}

func (s *Server) checkForeignRead(ctx context.Context, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool) error {
	h := s.o.HostInspection
	switch {
	case !h.Read || !h.Volumes || !s.o.Now().Before(h.Until):
		return deny("reading another platform's volumes is off on this server (LR_HOST_INSPECTION=read,volumes in the server's .env, or it expired)")
	case !names.ReForeignRead.MatchString(name):
		return deny("foreign-read helper name %q is not generated", state.Shorten(name, 64))
	case cfg.Image != names.VolumeHelperImage:
		return deny("foreign-read helpers run %s only", names.VolumeHelperImage)
	case string(hc.NetworkMode) != "none" || !cfg.NetworkDisabled || len(endpoints) > 0:
		return deny("foreign-read helpers have no network")
	case !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) || len(hc.CapAdd) > 0:
		return deny("foreign-read helpers drop every capability")
	case len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 || len(cfg.Env) > 0 || cfg.User != "":
		return deny("foreign-read helpers have no ports, environment or user")
	case len(hc.Mounts) != 1:
		return deny("foreign-read helpers mount exactly one volume")
	}
	m := hc.Mounts[0]
	switch {
	case m.Type != mount.TypeVolume || m.BindOptions != nil || m.TmpfsOptions != nil || m.ImageOptions != nil || m.VolumeOptions != nil:
		return deny("foreign-read helpers mount a named volume without options")
	case m.Target != names.HelperMount || !m.ReadOnly:
		return deny("foreign-read helpers mount their volume read-only at %s", names.HelperMount)
	case !reObject.MatchString(m.Source) || names.Managed(m.Source):
		return deny("volume %s is not another platform's", state.Shorten(m.Source, 64))
	}
	status, raw, err := s.get(ctx, nil, "/volumes/"+m.Source, nil)
	if err != nil {
		return err
	}
	if status == http.StatusNotFound {
		return notFound("volume", m.Source)
	}
	if status != http.StatusOK {
		return fmt.Errorf("docker: inspect volume %s: HTTP %d", short(m.Source), status)
	}
	var v dockerVolume
	if err := json.Unmarshal(raw, &v); err != nil {
		return fmt.Errorf("docker: inspect volume: %w", err)
	}
	switch {
	case v.Name != m.Source:
		return deny("volume %s: unexpected name", state.Shorten(m.Source, 64))
	case !s.foreignLabels(v.Labels):
		return notForeign("volume", m.Source)
	case v.Driver != "local" || len(v.Options) > 0:
		return deny("volume %s uses driver options or another driver; launchroom only copies plain local volumes", state.Shorten(m.Source, 64))
	}
	return nil
}

// checkVolumeHelper: created, never started (the guard refuses the start),
// no network, one named volume at /data.
func (s *Server) checkVolumeHelper(ctx context.Context, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool) error {
	switch {
	case !names.ReVolumeHelper.MatchString(name):
		return deny("volume helper name %q is not generated", state.Shorten(name, 64))
	case cfg.Image != names.VolumeHelperImage:
		return deny("volume helpers run %s only", names.VolumeHelperImage)
	case string(hc.NetworkMode) != "none" || !cfg.NetworkDisabled || len(endpoints) > 0:
		return deny("volume helpers have no network")
	case !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) || len(hc.CapAdd) > 0:
		return deny("volume helpers drop every capability")
	case len(hc.Mounts) != 1 || hc.Mounts[0].Target != names.HelperMount:
		return deny("volume helpers mount exactly one volume at %s", names.HelperMount)
	case len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 || len(cfg.Env) > 0 || cfg.User != "":
		return deny("volume helpers have no ports, environment or user")
	}
	return s.checkMounts(ctx, classVolumeHelper, hc, nil)
}

// checkAccessHelper: the SFTP helper of a volume access (D67, docs/09
// R39): the pinned busybox of the "files" component running `sleep <s>` as
// a numeric user, no network, cap-drop ALL, no-new-privileges, read-only
// root, an init and limits, exactly one workload volume at /data. Execs
// into it run only the SFTP file tools (checkExec).
func (s *Server) checkAccessHelper(ctx context.Context, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool, pol policy.Config) error {
	sleep := len(cfg.Cmd) == 1 && reSleepSeconds.MatchString(cfg.Cmd[0])
	if sleep {
		n := 0
		for _, c := range cfg.Cmd[0] {
			n = n*10 + int(c-'0')
		}
		sleep = n <= accessHelperMaxSleep
	}
	switch {
	case !names.ReAccessHelper.MatchString(name):
		return deny("access helper name %q is not generated", state.Shorten(name, 64))
	case state.AccessID(cfg.Labels[names.LabelAccess]).Validate() != nil:
		return deny("access helpers carry their access id")
	case policy.CheckSystemImage(names.SystemFiles, state.ImageRef(cfg.Image), pol) != nil:
		return deny("access helpers run the pinned files image only")
	case !slices.Equal(cfg.Entrypoint, []string{"sleep"}) || !sleep:
		return deny("access helpers run sleep for at most %d seconds", accessHelperMaxSleep)
	case !reNumericUser.MatchString(cfg.User):
		return deny("access helpers run as a numeric uid:gid")
	case string(hc.NetworkMode) != "none" || !cfg.NetworkDisabled || len(endpoints) > 0:
		return deny("access helpers have no network")
	case !slices.Equal(upper(hc.CapDrop), []string{"ALL"}) || len(hc.CapAdd) > 0:
		return deny("access helpers drop every capability")
	case !sameSet(hc.SecurityOpt, []string{policy.NoNewPrivileges}):
		return deny("access helpers run with no-new-privileges only")
	case !hc.ReadonlyRootfs || hc.Init == nil || !*hc.Init:
		return deny("access helpers need a read-only root and an init")
	case hc.Memory <= 0 || hc.PidsLimit == nil || *hc.PidsLimit <= 0 || hc.NanoCPUs <= 0:
		return deny("access helpers need memory, pids and CPU limits")
	case hc.RestartPolicy.Name != "" && hc.RestartPolicy.Name != container.RestartPolicyDisabled:
		return deny("access helpers are never restarted")
	case len(hc.Mounts) != 1 || hc.Mounts[0].Target != names.HelperMount:
		return deny("access helpers mount exactly one volume at %s", names.HelperMount)
	case len(hc.PortBindings) > 0 || len(cfg.ExposedPorts) > 0 || len(cfg.Env) > 0:
		return deny("access helpers have no ports or environment")
	}
	if err := checkLogConfig(hc.LogConfig); err != nil {
		return deny("container %s: %v", name, err)
	}
	return s.checkMounts(ctx, classAccessHelper, hc, nil)
}

// accessHelperTools are the only programs an exec into an access helper may
// run: the SFTP backend's file tools (internal/access/sftpfs.go).
var accessHelperTools = []string{"ls", "stat", "cat", "tail", "dd", "tee", "mkdir", "rmdir", "rm", "mv", "ln", "readlink", "chmod", "truncate"}

// checkUpdater: the self-update supervisor (internal/update). It is the
// only container with host access: the Docker socket and the install
// folder, from launchroomd's own (running, known-good) image, with the
// fixed entrypoint and one plan path inside the install folder. The guard
// refuses every exec into it and every archive call on it, so nothing but
// the image's own code ever runs there.
func (s *Server) checkUpdater(ctx context.Context, name string, cfg *container.Config, hc *container.HostConfig, endpoints map[string]bool) error {
	u := s.o.Updater
	if u == nil {
		return deny("self-update supervisors are not allowed on this server (dockerd-guard has no install folder configured)")
	}
	if !names.ReUpdater.MatchString(name) {
		return deny("supervisor name %q is not generated", state.Shorten(name, 64))
	}
	l := cfg.Labels
	if l[names.LabelManaged] != "true" || state.TaskID(l[names.LabelUpdateTask]).Validate() != nil || len(l) != 3 {
		return deny("supervisor labels must be exactly managed, role and update-task")
	}
	if !state.IsImageID(cfg.Image) {
		return deny("the supervisor runs from an image id")
	}
	images, err := u.Images(ctx)
	if err != nil {
		return deny("cannot determine launchroomd's image: %v", err)
	}
	if !slices.Contains(images, cfg.Image) {
		return deny("the supervisor must run launchroomd's current image")
	}
	if !slices.Equal(cfg.Entrypoint, []string{names.SupervisorBinary, names.SupervisorCommand}) || len(cfg.Cmd) != 1 {
		return deny("the supervisor entrypoint is fixed (%s %s <plan>)", names.SupervisorBinary, names.SupervisorCommand)
	}
	// The name, the task label and the plan path name one task: the
	// supervisor checks the plan against its own container (the task label
	// and these mounts), never the other way round (internal/update).
	task := l[names.LabelUpdateTask]
	if name != names.Updater(state.TaskID(task)) {
		return deny("supervisor name %q does not match its update task", state.Shorten(name, 64))
	}
	plan := cfg.Cmd[0]
	if plan != path.Join(u.ProjectDir, "data", "update", "tasks", task, "plan.json") &&
		plan != path.Join(u.ProjectDir, "data", "daemon", "update", "tasks", task, "plan.json") {
		return deny("supervisor plan path %q is not its task's plan in launchroomd's data folder", state.Shorten(plan, 128))
	}
	if len(cfg.Env) > 0 || cfg.User != "" || cfg.WorkingDir != "" || len(cfg.ExposedPorts) > 0 {
		return deny("the supervisor gets no environment, user, working dir or ports")
	}
	if string(hc.NetworkMode) != "none" || len(endpoints) > 0 || len(hc.PortBindings) > 0 {
		return deny("the supervisor has no network")
	}
	if len(hc.CapAdd) > 0 {
		return deny("the supervisor gets no capabilities")
	}
	for _, g := range hc.GroupAdd {
		if !reGroup.MatchString(g) {
			return deny("supervisor group %q must be numeric", state.Shorten(g, 32))
		}
	}
	want := []mount.Mount{
		{Type: mount.TypeBind, Source: u.SocketHostPath, Target: dockerSocket},
		{Type: mount.TypeBind, Source: u.ProjectDir, Target: u.ProjectDir},
	}
	if len(hc.Mounts) != len(want) {
		return deny("the supervisor mounts exactly the Docker socket and the install folder")
	}
	for i, m := range hc.Mounts {
		if m.Type != want[i].Type || m.Source != want[i].Source || m.Target != want[i].Target || m.ReadOnly ||
			m.BindOptions != nil || m.VolumeOptions != nil || m.TmpfsOptions != nil || m.ImageOptions != nil || m.Consistency != "" {
			return deny("the supervisor mounts exactly the Docker socket and the install folder")
		}
	}
	if err := checkLogConfig(hc.LogConfig); err != nil {
		return deny("supervisor: %v", err)
	}
	return nil
}

// checkNetworks requires every attached network to be launchroom's.
func (s *Server) checkNetworks(ctx context.Context, mode string, endpoints map[string]bool, system bool) error {
	seen := map[string]bool{}
	for n := range endpoints {
		seen[n] = true
	}
	switch mode {
	case "none":
		if len(endpoints) > 0 {
			return deny("a container without network attaches no networks")
		}
		return nil
	case "", "default", "bridge", "host":
		return deny("network mode %q is not allowed: workloads run on launchroom networks", mode)
	}
	if strings.HasPrefix(mode, "container:") || strings.ContainsAny(mode, ":/") {
		return deny("network mode %q is not allowed", state.Shorten(mode, 64))
	}
	seen[mode] = true
	for n := range seen {
		if !system && strings.HasPrefix(n, names.SystemPrefix) {
			return deny("workloads cannot join system network %s", n)
		}
		info, _, err := s.inspectNetwork(ctx, nil, n)
		if err != nil {
			return err
		}
		if !isManaged(info.Labels) || info.Name != n {
			return notManaged("network", n)
		}
	}
	return nil
}

// checkMounts requires named volumes that are launchroom's (or do not exist
// yet: Docker creates an empty one). With allowed set, only those names.
// Volumes on a storage follow checkVolumeMount (D170).
func (s *Server) checkMounts(ctx context.Context, cls class, hc *container.HostConfig, allowed []string) error {
	for _, m := range hc.Mounts {
		if m.Type != mount.TypeVolume || m.BindOptions != nil || m.TmpfsOptions != nil || m.ImageOptions != nil {
			return deny("only named volume mounts are allowed")
		}
		if m.VolumeOptions != nil && (m.VolumeOptions.DriverConfig != nil || len(m.VolumeOptions.Labels) > 0 || m.VolumeOptions.NoCopy) {
			return deny("volume options are not allowed")
		}
		if allowed != nil {
			if !slices.Contains(allowed, m.Source) {
				return deny("volume %s is not allowed here", state.Shorten(m.Source, 64))
			}
		} else if !names.Managed(m.Source) || names.System(m.Source) {
			return deny("volume %s is not a launchroom workload volume", state.Shorten(m.Source, 64))
		}
		if !reObject.MatchString(m.Source) {
			return deny("volume name %q is not allowed", state.Shorten(m.Source, 64))
		}
		if err := state.ContainerPath(m.Target).Validate(); err != nil {
			return deny("mount target: %v", err)
		}
		v, _, err := s.inspectVolume(ctx, nil, m.Source)
		var re *refusal
		switch {
		case err == nil:
			// The static volume is created by the install's compose file,
			// which can't know the server id (D149).
			static := m.Source == names.StaticVolume && v.Labels[names.LabelManaged] == "true"
			if !isManaged(v.Labels) && !static || v.Driver != "local" {
				return notManaged("volume", m.Source)
			}
		case asRefusal(err, &re) && re.status == http.StatusNotFound:
			v = nil
		default:
			return err
		}
		if err := s.checkVolumeMount(ctx, cls, m, v, hc.RestartPolicy.Name); err != nil {
			return err
		}
	}
	return nil
}

func checkLogConfig(lc container.LogConfig) error {
	if lc.Type != policy.LogDriver || lc.Config["max-size"] != policy.LogMaxSize || lc.Config["max-file"] != policy.LogMaxFile || len(lc.Config) != 2 {
		return fmt.Errorf("log driver must be %s with max-size=%s,max-file=%s", policy.LogDriver, policy.LogMaxSize, policy.LogMaxFile)
	}
	return nil
}

// nonZeroOutside lists the non-zero fields of struct v that are not in
// allowed. Embedded structs are flattened (HostConfig.Resources).
func nonZeroOutside(v reflect.Value, allowed []string) []string {
	var out []string
	t := v.Type()
	for i := range t.NumField() {
		f := t.Field(i)
		if !f.IsExported() {
			continue
		}
		fv := v.Field(i)
		if f.Anonymous {
			ft := f.Type
			if ft.Kind() == reflect.Pointer {
				if fv.IsNil() {
					continue
				}
				fv, ft = fv.Elem(), ft.Elem()
			}
			if ft.Kind() == reflect.Struct {
				out = append(out, nonZeroOutside(fv, allowed)...)
				continue
			}
		}
		if !fv.IsZero() && !slices.Contains(allowed, f.Name) {
			out = append(out, f.Name)
		}
	}
	return out
}

func upper(xs []string) []string {
	out := make([]string, len(xs))
	for i, x := range xs {
		out[i] = strings.TrimPrefix(strings.ToUpper(x), "CAP_")
	}
	return out
}

func sameSet(a, b []string) bool {
	a, b = slices.Clone(a), slices.Clone(b)
	slices.Sort(a)
	slices.Sort(b)
	return slices.Equal(slices.Compact(a), slices.Compact(b)) && len(a) == len(b)
}

func asRefusal(err error, re **refusal) bool {
	r, ok := err.(*refusal) //nolint:errorlint // refusals are never wrapped
	if ok {
		*re = r
	}
	return ok
}

// CheckCreate runs the create decision without forwarding (tests, fuzzing).
func (s *Server) CheckCreate(ctx context.Context, name string, body []byte) error {
	var req container.CreateRequest
	if err := json.Unmarshal(body, &req); err != nil {
		return err
	}
	if req.Config == nil || req.HostConfig == nil {
		return deny("config and host config are required")
	}
	return s.checkCreate(ctx, name, &req)
}
