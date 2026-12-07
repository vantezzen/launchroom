package state

import (
	"net/netip"
	"regexp"
	"time"
	"unicode/utf8"
)

// ---- Host inspection (D143, docs/03 §13.3, docs/09 R53) ----
//
// A "host_inspection" task reads the containers, volumes and networks of
// another platform on this server for an import (docs/25): only while the
// server's own .env allows it (LR_HOST_INSPECTION, with an expiry the
// guard checks), only through dockerd-guard's foreign-read allow-list, and
// nothing on the host changes. Names, images, ports, mounts, networks and
// non-secret labels travel in clear; variable values, secret-looking
// labels and commands that differ from the image's travel only inside
// Sealed, sealed to a key pair the dashboard made for this one task.

// FeatureHostInspection announces the host_inspection task; launchroomd
// announces it only while dockerd-guard reports the host switch on.
const FeatureHostInspection DaemonFeature = "hostInspection"

// TaskHostInspection reads another platform's Docker objects on this server.
const TaskHostInspection TaskType = "host_inspection"

// Limits of a host inspection.
const (
	MaxHostContainers      = 500
	MaxHostVolumes         = 1000
	MaxHostNetworks        = 200
	MaxHostEnvPerContainer = 256
	MaxHostLabels          = 128
	MaxHostLabelValue      = 1024
	MaxHostEnvValue        = 32 << 10
	MaxHostMounts          = 64
	MaxHostPorts           = 64
	MaxHostAliases         = 16
	maxHostText            = 512
	maxHostPath            = 1024
	maxHostDependsOn       = 32
	maxHostFlags           = 8
	// MaxHostSealedPlain bounds the plaintext of HostInspectionResult.sealed
	// (its base64 box stays below MaxSealedBytes).
	MaxHostSealedPlain = 760 << 10
)

// HostInspectionSpec asks for an inspection of this server's foreign
// Docker objects. Pinned to the server, one attempt.
type HostInspectionSpec struct {
	// SealTo is the public half of a key pair the dashboard made for this
	// task; its private half stays in the import run's vault. Values are
	// sealed to it with crypto_box_seal.
	SealTo X25519Key `json:"sealTo"`
}

// TaskType implements TaskSpec.
func (*HostInspectionSpec) TaskType() TaskType { return TaskHostInspection }

// Validate implements TaskSpec.
func (s *HostInspectionSpec) Validate() error {
	var e errs
	e.check("sealTo", s.SealTo)
	return e.err()
}

// HostInspectionResult is TaskCompletion.hostInspection.
type HostInspectionResult struct {
	Docker     HostDocker         `json:"docker"`
	Containers []ForeignContainer `json:"containers" jsonschema:"maxItems=500"`
	Volumes    []ForeignVolume    `json:"volumes" jsonschema:"maxItems=1000"`
	Networks   []ForeignNetwork   `json:"networks" jsonschema:"maxItems=200"`
	// Sealed is crypto_box_seal(spec.sealTo, JSON HostInspectionValues).
	Sealed SealedBox `json:"sealed"`
	// Truncated is true when a limit left containers, variables, labels or
	// values out.
	Truncated   bool      `json:"truncated,omitzero"`
	InspectedAt time.Time `json:"inspectedAt"`
}

// HostInspectionValues is the plaintext of HostInspectionResult.sealed:
// per container id, what never travels in clear.
type HostInspectionValues map[string]ForeignContainerValues

// ForeignContainerValues are one container's sealed values.
type ForeignContainerValues struct {
	// Env are the variables whose value differs from the image's default
	// (or that the image doesn't set), by name.
	Env map[string]string `json:"env,omitempty"`
	// Labels are the labels that look like secrets (their names are in
	// ForeignContainer.sealedLabels).
	Labels map[string]string `json:"labels,omitempty"`
	// Cmd and Entrypoint are set when they differ from the image's.
	Cmd        []string `json:"cmd,omitempty"`
	Entrypoint []string `json:"entrypoint,omitempty"`
}

// HostDocker describes the server's Docker.
type HostDocker struct {
	Version  string    `json:"version" jsonschema:"maxLength=64"`
	Swarm    SwarmRole `json:"swarm"`
	Rootless bool      `json:"rootless"`
}

// SwarmRole is the server's part in a Docker swarm.
type SwarmRole string

// Swarm roles.
const (
	SwarmInactive SwarmRole = "inactive"
	SwarmWorker   SwarmRole = "worker"
	SwarmManager  SwarmRole = "manager"
)

var swarmRoles = []string{string(SwarmInactive), string(SwarmWorker), string(SwarmManager)}

// ProtocolSchema implements SchemaDescriber.
func (SwarmRole) ProtocolSchema() ScalarSchema { return enumSchema(swarmRoles) }

// Validate checks the value.
func (v SwarmRole) Validate() error { return checkEnum("swarm role", string(v), swarmRoles) }

// ForeignContainer is one container launchroom didn't create.
type ForeignContainer struct {
	ID string `json:"id" jsonschema:"pattern=^[a-f0-9]{64}$"`
	// Name without the leading slash.
	Name    string `json:"name" jsonschema:"maxLength=512"`
	Image   string `json:"image" jsonschema:"maxLength=512"`
	ImageID string `json:"imageId" jsonschema:"pattern=^sha256:[a-f0-9]{64}$"`
	// ImageDigests are the image's registry digests ("repo@sha256:…");
	// none: the image was built or loaded on this server.
	ImageDigests []string   `json:"imageDigests,omitzero" jsonschema:"nullable,maxItems=8"`
	State        string     `json:"state" jsonschema:"maxLength=32"`
	Created      time.Time  `json:"created"`
	StartedAt    *time.Time `json:"startedAt,omitzero" jsonschema:"nullable"`
	FinishedAt   *time.Time `json:"finishedAt,omitzero" jsonschema:"nullable"`
	ExitCode     int        `json:"exitCode,omitzero"`
	// Compose is set for containers of a compose project.
	Compose *ForeignCompose `json:"compose,omitzero" jsonschema:"nullable"`
	// EnvKeys name the variables in the sealed values (sorted).
	EnvKeys []string `json:"envKeys,omitzero" jsonschema:"nullable,maxItems=256"`
	// Labels are the labels in clear; SealedLabels names those only in
	// the sealed values.
	Labels       map[string]string `json:"labels,omitzero" jsonschema:"nullable,maxProperties=128"`
	SealedLabels []string          `json:"sealedLabels,omitzero" jsonschema:"nullable,maxItems=128"`
	// CustomCommand is true when the sealed values carry a command or
	// entrypoint that differs from the image's.
	CustomCommand bool   `json:"customCommand,omitzero"`
	WorkingDir    string `json:"workingDir,omitzero" jsonschema:"maxLength=1024"`
	User          string `json:"user,omitzero" jsonschema:"maxLength=64"`
	// ExposedPorts are the container's exposed TCP and UDP ports ("5432/tcp").
	ExposedPorts []string         `json:"exposedPorts,omitzero" jsonschema:"nullable,maxItems=64"`
	Ports        []ForeignPort    `json:"ports,omitzero" jsonschema:"nullable,maxItems=64"`
	Mounts       []ForeignMount   `json:"mounts,omitzero" jsonschema:"nullable,maxItems=64"`
	Networks     []ForeignNetLink `json:"networks,omitzero" jsonschema:"nullable,maxItems=16"`
	// NetworkMode is Docker's network mode ("bridge", "host", a network name, …).
	NetworkMode   string `json:"networkMode,omitzero" jsonschema:"maxLength=256"`
	RestartPolicy string `json:"restartPolicy,omitzero" jsonschema:"maxLength=32"`
	MemoryBytes   int64  `json:"memoryBytes,omitzero" jsonschema:"minimum=0"`
	NanoCPUs      int64  `json:"nanoCpus,omitzero" jsonschema:"minimum=0"`
	Healthcheck   bool   `json:"healthcheck,omitzero"`
	// Flags are what launchroom doesn't run as is.
	Flags []ForeignFlag `json:"flags,omitzero" jsonschema:"nullable,maxItems=8"`
}

// ForeignCompose is a container's compose (or swarm stack) membership.
type ForeignCompose struct {
	Project   string   `json:"project" jsonschema:"maxLength=256"`
	Service   string   `json:"service,omitzero" jsonschema:"maxLength=256"`
	OneOff    bool     `json:"oneoff,omitzero"`
	DependsOn []string `json:"dependsOn,omitzero" jsonschema:"nullable,maxItems=32"`
	// Stack is true for a swarm stack (com.docker.stack.namespace).
	Stack bool `json:"stack,omitzero"`
}

// ForeignPort is a published port.
type ForeignPort struct {
	ContainerPort int    `json:"containerPort" jsonschema:"minimum=1,maximum=65535"`
	Protocol      string `json:"protocol" jsonschema:"enum=tcp,enum=udp,enum=sctp"`
	HostIP        string `json:"hostIp,omitzero" jsonschema:"maxLength=64"`
	HostPort      int    `json:"hostPort,omitzero" jsonschema:"minimum=0,maximum=65535"`
}

// ForeignMount is a mount. Source is the host folder of a bind mount;
// Volume names a volume.
type ForeignMount struct {
	Type        string `json:"type" jsonschema:"maxLength=16"`
	Volume      string `json:"volume,omitzero" jsonschema:"maxLength=256"`
	Source      string `json:"source,omitzero" jsonschema:"maxLength=1024"`
	Destination string `json:"destination" jsonschema:"maxLength=1024"`
	ReadOnly    bool   `json:"readOnly,omitzero"`
}

// ForeignNetLink is a container's address on a network.
type ForeignNetLink struct {
	Network string   `json:"network" jsonschema:"maxLength=256"`
	IPv4    string   `json:"ipv4,omitzero" jsonschema:"maxLength=15"`
	Aliases []string `json:"aliases,omitzero" jsonschema:"nullable,maxItems=16"`
}

// ForeignVolume is a volume launchroom didn't create.
type ForeignVolume struct {
	Name   string `json:"name" jsonschema:"maxLength=256"`
	Driver string `json:"driver" jsonschema:"maxLength=64"`
	// SizeBytes from Docker's disk usage (-1: unknown).
	SizeBytes int64 `json:"sizeBytes" jsonschema:"minimum=-1"`
	// BindsHostPath: the volume has driver options (it may expose a host folder).
	BindsHostPath bool `json:"bindsHostPath,omitzero"`
	// Project is its compose project, if any.
	Project string `json:"project,omitzero" jsonschema:"maxLength=256"`
	// UsedBy names the containers that mount it.
	UsedBy []string `json:"usedBy,omitzero" jsonschema:"nullable,maxItems=64"`
}

// ForeignNetwork is a network of a foreign container.
type ForeignNetwork struct {
	Name    string   `json:"name" jsonschema:"maxLength=256"`
	Driver  string   `json:"driver" jsonschema:"maxLength=64"`
	Scope   string   `json:"scope,omitzero" jsonschema:"maxLength=16"`
	Subnets []string `json:"subnets,omitzero" jsonschema:"nullable,maxItems=8"`
	Project string   `json:"project,omitzero" jsonschema:"maxLength=256"`
}

// ForeignFlag is something about a container launchroom doesn't run as is.
type ForeignFlag string

// Foreign container flags.
const (
	FlagSocketMount ForeignFlag = "socket_mount"
	FlagPrivileged  ForeignFlag = "privileged"
	FlagHostNetwork ForeignFlag = "host_network"
	FlagHostPID     ForeignFlag = "host_pid"
	FlagHostIPC     ForeignFlag = "host_ipc"
	FlagDevices     ForeignFlag = "devices"
	FlagCapAdd      ForeignFlag = "cap_add"
)

var foreignFlags = []string{
	string(FlagSocketMount), string(FlagPrivileged), string(FlagHostNetwork), string(FlagHostPID),
	string(FlagHostIPC), string(FlagDevices), string(FlagCapAdd),
}

// ProtocolSchema implements SchemaDescriber.
func (ForeignFlag) ProtocolSchema() ScalarSchema { return enumSchema(foreignFlags) }

// Validate checks the value.
func (v ForeignFlag) Validate() error {
	return checkEnum("foreign container flag", string(v), foreignFlags)
}

var reForeignName = regexp.MustCompile(`^[^\x00-\x1f\x7f]+$`)

func checkForeignText(e *errs, p, s string, maxLen int, required bool) {
	if s == "" {
		if required {
			e.addf(p, "is required")
		}
		return
	}
	checkPlainText(e, p, s, maxLen)
}

func (r *HostInspectionResult) validate(e *errs) {
	const p = "hostInspection"
	checkForeignText(e, p+".docker.version", r.Docker.Version, 64, false)
	e.check(p+".docker.swarm", r.Docker.Swarm)
	checkCount(e, p+".containers", len(r.Containers), 0, MaxHostContainers)
	checkCount(e, p+".volumes", len(r.Volumes), 0, MaxHostVolumes)
	checkCount(e, p+".networks", len(r.Networks), 0, MaxHostNetworks)
	e.check(p+".sealed", r.Sealed)
	if r.InspectedAt.IsZero() {
		e.addf(p+".inspectedAt", "is required")
	}
	ids := make([]string, 0, len(r.Containers))
	for i, c := range r.Containers {
		c.validate(e, idx(p+".containers", i))
		ids = append(ids, c.ID)
	}
	unique(e, p+".containers[].id", ids)
	vols := make([]string, 0, len(r.Volumes))
	for i, v := range r.Volumes {
		q := idx(p+".volumes", i)
		checkForeignText(e, q+".name", v.Name, 256, true)
		checkForeignText(e, q+".driver", v.Driver, 64, false)
		checkForeignText(e, q+".project", v.Project, 256, false)
		if v.SizeBytes < -1 {
			e.addf(q+".sizeBytes", "must be >= -1")
		}
		checkCount(e, q+".usedBy", len(v.UsedBy), 0, MaxHostMounts)
		for j, u := range v.UsedBy {
			checkForeignText(e, idx(q+".usedBy", j), u, maxHostText, true)
		}
		vols = append(vols, v.Name)
	}
	unique(e, p+".volumes[].name", vols)
	nets := make([]string, 0, len(r.Networks))
	for i, n := range r.Networks {
		q := idx(p+".networks", i)
		checkForeignText(e, q+".name", n.Name, 256, true)
		checkForeignText(e, q+".driver", n.Driver, 64, false)
		checkForeignText(e, q+".scope", n.Scope, 16, false)
		checkForeignText(e, q+".project", n.Project, 256, false)
		checkCount(e, q+".subnets", len(n.Subnets), 0, 8)
		for j, s := range n.Subnets {
			if _, err := netip.ParsePrefix(s); err != nil {
				e.addf(idx(q+".subnets", j), "is not a network prefix")
			}
		}
		nets = append(nets, n.Name)
	}
	unique(e, p+".networks[].name", nets)
}

func (c *ForeignContainer) validate(e *errs, p string) {
	if !reHex64.MatchString(c.ID) {
		e.addf(p+".id", "must be 64 lowercase hex characters")
	}
	checkForeignText(e, p+".name", c.Name, maxHostText, true)
	checkForeignText(e, p+".image", c.Image, maxHostText, false)
	if c.ImageID != "" && !reImageID.MatchString(c.ImageID) {
		e.addf(p+".imageId", "must be sha256:<64 hex>")
	}
	checkCount(e, p+".imageDigests", len(c.ImageDigests), 0, 8)
	for i, d := range c.ImageDigests {
		checkForeignText(e, idx(p+".imageDigests", i), d, maxHostText, true)
	}
	checkForeignText(e, p+".state", c.State, 32, true)
	if c.Created.IsZero() {
		e.addf(p+".created", "is required")
	}
	if c.Compose != nil {
		checkForeignText(e, p+".compose.project", c.Compose.Project, 256, true)
		checkForeignText(e, p+".compose.service", c.Compose.Service, 256, false)
		checkCount(e, p+".compose.dependsOn", len(c.Compose.DependsOn), 0, maxHostDependsOn)
		for i, d := range c.Compose.DependsOn {
			checkForeignText(e, idx(p+".compose.dependsOn", i), d, 256, true)
		}
	}
	checkCount(e, p+".envKeys", len(c.EnvKeys), 0, MaxHostEnvPerContainer)
	for i, k := range c.EnvKeys {
		if !ValidForeignEnvName(k) {
			e.addf(idx(p+".envKeys", i), "is not a variable name")
		}
	}
	unique(e, p+".envKeys", c.EnvKeys)
	labels := len(c.Labels) // a map: its schema bound is maxProperties
	checkCount(e, p+".labels", labels, 0, MaxHostLabels)
	for k, v := range c.Labels {
		checkForeignText(e, p+".labels", k, 256, true)
		checkForeignText(e, p+".labels["+trimKey(k)+"]", v, MaxHostLabelValue, false)
	}
	checkCount(e, p+".sealedLabels", len(c.SealedLabels), 0, MaxHostLabels)
	for i, k := range c.SealedLabels {
		checkForeignText(e, idx(p+".sealedLabels", i), k, 256, true)
	}
	checkForeignText(e, p+".workingDir", c.WorkingDir, maxHostPath, false)
	checkForeignText(e, p+".user", c.User, 64, false)
	checkCount(e, p+".exposedPorts", len(c.ExposedPorts), 0, MaxHostPorts)
	for i, x := range c.ExposedPorts {
		checkForeignText(e, idx(p+".exposedPorts", i), x, 32, true)
	}
	checkCount(e, p+".ports", len(c.Ports), 0, MaxHostPorts)
	for i, x := range c.Ports {
		q := idx(p+".ports", i)
		if x.ContainerPort < 1 || x.ContainerPort > 65535 {
			e.addf(q+".containerPort", "must be a port")
		}
		if x.HostPort < 0 || x.HostPort > 65535 {
			e.addf(q+".hostPort", "must be a port")
		}
		if x.Protocol != "tcp" && x.Protocol != "udp" && x.Protocol != "sctp" {
			e.addf(q+".protocol", "must be tcp, udp or sctp")
		}
		checkForeignText(e, q+".hostIp", x.HostIP, 64, false)
	}
	checkCount(e, p+".mounts", len(c.Mounts), 0, MaxHostMounts)
	for i, m := range c.Mounts {
		q := idx(p+".mounts", i)
		checkForeignText(e, q+".type", m.Type, 16, true)
		checkForeignText(e, q+".volume", m.Volume, 256, false)
		checkForeignText(e, q+".source", m.Source, maxHostPath, false)
		checkForeignText(e, q+".destination", m.Destination, maxHostPath, true)
	}
	checkCount(e, p+".networks", len(c.Networks), 0, 16)
	for i, n := range c.Networks {
		q := idx(p+".networks", i)
		checkForeignText(e, q+".network", n.Network, 256, true)
		if n.IPv4 != "" {
			if a, err := netip.ParseAddr(n.IPv4); err != nil || !a.Is4() {
				e.addf(q+".ipv4", "is not an IPv4 address")
			}
		}
		checkCount(e, q+".aliases", len(n.Aliases), 0, MaxHostAliases)
		for j, a := range n.Aliases {
			checkForeignText(e, idx(q+".aliases", j), a, 256, true)
		}
	}
	checkForeignText(e, p+".networkMode", c.NetworkMode, 256, false)
	checkForeignText(e, p+".restartPolicy", c.RestartPolicy, 32, false)
	if c.MemoryBytes < 0 || c.NanoCPUs < 0 {
		e.addf(p, "memoryBytes and nanoCpus must be >= 0")
	}
	checkCount(e, p+".flags", len(c.Flags), 0, maxHostFlags)
	for i, f := range c.Flags {
		e.check(idx(p+".flags", i), f)
	}
	unique(e, p+".flags", c.Flags)
}

func trimKey(k string) string {
	if len(k) > 32 {
		return k[:32]
	}
	return k
}

// ValidForeignEnvName reports whether a variable name of a foreign
// container can be carried: printable, no "=", at most 256 bytes. Docker
// itself accepts more; such names are left out (and the result marked
// truncated).
func ValidForeignEnvName(k string) bool {
	return k != "" && len(k) <= 256 && utf8.ValidString(k) && reForeignName.MatchString(k) && !containsByte(k, '=')
}

func containsByte(s string, b byte) bool {
	for i := range len(s) {
		if s[i] == b {
			return true
		}
	}
	return false
}
