package guardapi

import "time"

// Foreign reads (D143, docs/09 R53, docs/03 §13.3): with the host switch on
// and before its expiry, the guard answers a few GET calls about
// containers, volumes and networks launchroom didn't create. Requests carry
// ScopeHeader: ScopeForeign, so launchroomd's normal code paths keep
// receiving managed objects only. Every answer is one of the projections
// below, re-encoded by the guard from a typed struct: no field outside them
// ever crosses the guard (no host paths of Docker's own files, no log
// configuration, no device paths, no raw bind strings).
const (
	// ScopeHeader selects the foreign-read allow-list.
	ScopeHeader = "X-Launchroom-Scope"
	// ScopeForeign is its only value.
	ScopeForeign = "foreign"
	// HostInspectionOffMarker is part of the refusal while the switch is
	// off or expired; launchroomd maps it to a typed error.
	HostInspectionOffMarker = "host inspection is off on this server"
)

// HostInspectionStatus is the switch as the guard read it at start.
type HostInspectionStatus struct {
	// Read: foreign reads are allowed until Until.
	Read bool `json:"read"`
	// Volumes: foreign volume reads for same-host copies too.
	Volumes bool      `json:"volumes,omitempty"`
	Until   time.Time `json:"until,omitzero"`
}

// ForeignPort is a published port of a container.
type ForeignPort struct {
	PrivatePort uint16 `json:"PrivatePort"`
	PublicPort  uint16 `json:"PublicPort,omitempty"`
	Type        string `json:"Type"`
	IP          string `json:"IP,omitempty"`
}

// ForeignMount is a mount of a container. Source is set for bind mounts
// only (the host folder the user mounted); a volume is named by Name.
type ForeignMount struct {
	Type        string `json:"Type"`
	Name        string `json:"Name,omitempty"`
	Source      string `json:"Source,omitempty"`
	Destination string `json:"Destination"`
	RW          bool   `json:"RW"`
}

// ForeignEndpoint is a container's address on one network.
type ForeignEndpoint struct {
	NetworkID string   `json:"NetworkID,omitempty"`
	IPAddress string   `json:"IPAddress,omitempty"`
	Aliases   []string `json:"Aliases,omitempty"`
	DNSNames  []string `json:"DNSNames,omitempty"`
}

// ForeignContainerSummary is one row of GET /containers/json.
type ForeignContainerSummary struct {
	ID       string                     `json:"Id"`
	Names    []string                   `json:"Names"`
	Image    string                     `json:"Image"`
	ImageID  string                     `json:"ImageID"`
	Labels   map[string]string          `json:"Labels"`
	State    string                     `json:"State"`
	Status   string                     `json:"Status"`
	Created  int64                      `json:"Created"`
	Ports    []ForeignPort              `json:"Ports"`
	Mounts   []ForeignMount             `json:"Mounts"`
	Networks map[string]ForeignEndpoint `json:"Networks"`
}

// ForeignContainerState is a container's run state.
type ForeignContainerState struct {
	Status     string `json:"Status"`
	Running    bool   `json:"Running"`
	StartedAt  string `json:"StartedAt"`
	FinishedAt string `json:"FinishedAt"`
	ExitCode   int    `json:"ExitCode"`
}

// ForeignHealthcheck is a container's health check (the test command
// stays out: it can carry credentials).
type ForeignHealthcheck struct {
	Interval    int64 `json:"Interval,omitempty"`
	Timeout     int64 `json:"Timeout,omitempty"`
	StartPeriod int64 `json:"StartPeriod,omitempty"`
	Retries     int   `json:"Retries,omitempty"`
	Disabled    bool  `json:"Disabled,omitempty"`
}

// ForeignConfig is the allow-listed part of a container's Config.
type ForeignConfig struct {
	Image        string              `json:"Image"`
	Env          []string            `json:"Env"`
	Cmd          []string            `json:"Cmd"`
	Entrypoint   []string            `json:"Entrypoint"`
	WorkingDir   string              `json:"WorkingDir"`
	User         string              `json:"User"`
	ExposedPorts map[string]struct{} `json:"ExposedPorts"`
	Healthcheck  *ForeignHealthcheck `json:"Healthcheck,omitempty"`
	Labels       map[string]string   `json:"Labels"`
	StopSignal   string              `json:"StopSignal,omitempty"`
	StopTimeout  *int                `json:"StopTimeout,omitempty"`
}

// ForeignPortBinding is one host binding of a container port.
type ForeignPortBinding struct {
	HostIP   string `json:"HostIp"`
	HostPort string `json:"HostPort"`
}

// ForeignRestartPolicy is a container's restart policy.
type ForeignRestartPolicy struct {
	Name              string `json:"Name"`
	MaximumRetryCount int    `json:"MaximumRetryCount"`
}

// ForeignHostConfig is the allow-listed part of a container's HostConfig.
// Tmpfs keeps the paths only; Devices is a count.
type ForeignHostConfig struct {
	NetworkMode    string                          `json:"NetworkMode"`
	PortBindings   map[string][]ForeignPortBinding `json:"PortBindings"`
	RestartPolicy  ForeignRestartPolicy            `json:"RestartPolicy"`
	Privileged     bool                            `json:"Privileged"`
	CapAdd         []string                        `json:"CapAdd"`
	ReadonlyRootfs bool                            `json:"ReadonlyRootfs"`
	Memory         int64                           `json:"Memory"`
	NanoCpus       int64                           `json:"NanoCpus"`
	ShmSize        int64                           `json:"ShmSize"`
	Tmpfs          []string                        `json:"Tmpfs"`
	PidMode        string                          `json:"PidMode"`
	IpcMode        string                          `json:"IpcMode"`
	ExtraHosts     []string                        `json:"ExtraHosts"`
	Devices        int                             `json:"Devices"`
}

// ForeignContainer is GET /containers/{id}/json.
type ForeignContainer struct {
	ID         string                     `json:"Id"`
	Name       string                     `json:"Name"`
	Created    string                     `json:"Created"`
	Image      string                     `json:"Image"`
	State      ForeignContainerState      `json:"State"`
	Config     ForeignConfig              `json:"Config"`
	HostConfig ForeignHostConfig          `json:"HostConfig"`
	Mounts     []ForeignMount             `json:"Mounts"`
	Networks   map[string]ForeignEndpoint `json:"Networks"`
}

// ForeignVolume is a volume (GET /volumes rows and GET /volumes/{name}).
// BindsHostPath is true when the volume has driver options (a local
// volume with o=bind exposes a host folder); the options themselves stay
// out.
type ForeignVolume struct {
	Name          string            `json:"Name"`
	Driver        string            `json:"Driver"`
	Labels        map[string]string `json:"Labels"`
	Scope         string            `json:"Scope"`
	CreatedAt     string            `json:"CreatedAt"`
	BindsHostPath bool              `json:"BindsHostPath"`
}

// ForeignVolumeList is GET /volumes.
type ForeignVolumeList struct {
	Volumes []ForeignVolume `json:"Volumes"`
}

// ForeignNetworkMember is a container on a network.
type ForeignNetworkMember struct {
	Name        string `json:"Name"`
	IPv4Address string `json:"IPv4Address"`
}

// ForeignNetwork is GET /networks/{id}. Containers are keyed by container
// id (Swarm's ingress sandbox by "ingress-sbox"), as Docker keys them.
type ForeignNetwork struct {
	ID         string                          `json:"Id"`
	Name       string                          `json:"Name"`
	Driver     string                          `json:"Driver"`
	Scope      string                          `json:"Scope"`
	Subnets    []string                        `json:"Subnets"`
	Labels     map[string]string               `json:"Labels"`
	Containers map[string]ForeignNetworkMember `json:"Containers"`
}
