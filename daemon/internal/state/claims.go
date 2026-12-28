package state

import "strings"

// ---- Claims: which server uses a volume on a storage several servers reach ----
//
// Every server writes one file of its own next to the marker, so no two
// servers ever change the same file (docs/03 §14). A claim is no lock and
// doesn't expire: a clock can't tell a dead server from a disconnected one.

// ClaimMode is whether a server uses a volume alone.
type ClaimMode string

// Claim modes.
const (
	// ClaimExclusive: only this server uses the volume.
	ClaimExclusive ClaimMode = "exclusive"
	// ClaimShared: other servers may use the volume at the same time.
	ClaimShared ClaimMode = "shared"
)

var claimModes = []string{string(ClaimExclusive), string(ClaimShared)}

// ProtocolSchema implements SchemaDescriber.
func (ClaimMode) ProtocolSchema() ScalarSchema { return enumSchema(claimModes) }

// Validate checks the value.
func (v ClaimMode) Validate() error { return checkEnum("claim mode", string(v), claimModes) }

// VolumeClaim is what this server has to claim before it starts anything on
// a volume (NodeState.volumes[].claim).
type VolumeClaim struct {
	Mode ClaimMode `json:"mode"`
	// Epoch grows with every move of the volume to another server. The
	// server with the higher one is right.
	Epoch int64 `json:"epoch" jsonschema:"minimum=1,maximum=2147483648"`
	// TakeoverFrom is a server a person confirmed to be off: its older claim
	// doesn't stop this one. Exclusive only.
	TakeoverFrom ServerID `json:"takeoverFrom,omitzero"`
	// Database marks the data of a managed database: with TakeoverFrom the
	// first start waits a moment for the other server. Exclusive only.
	Database bool `json:"database,omitzero"`
}

func (c *VolumeClaim) validate(e *errs, p string, self ServerID) {
	e.check(p+".mode", c.Mode)
	checkEpoch(e, p+".epoch", c.Epoch)
	if c.TakeoverFrom != "" {
		e.check(p+".takeoverFrom", c.TakeoverFrom)
		if c.TakeoverFrom == self {
			e.addf(p+".takeoverFrom", "is this server")
		}
		if c.Mode == ClaimShared {
			e.addf(p+".takeoverFrom", "isn't valid with mode shared")
		}
	}
	if c.Database && c.Mode == ClaimShared {
		e.addf(p+".database", "isn't valid with mode shared")
	}
}

// validateSharedClaims: only an app's volume may be used by several servers.
// Database engines and Buckets expect to be the only writer of their files.
func (s *NodeState) validateSharedClaims(e *errs) {
	shared := map[VolumeID]int{}
	for i, v := range s.Volumes {
		if v.Claim != nil && v.Claim.Mode == ClaimShared {
			shared[v.ID] = i
		}
	}
	if len(shared) == 0 {
		return
	}
	for i := range s.Workloads {
		w := &s.Workloads[i]
		what := w.OnlyWriter()
		if what == "" {
			continue
		}
		for _, m := range w.Mounts {
			if v, ok := shared[m.Volume]; ok {
				e.addf(idx("volumes", v)+".claim.mode", "can't be shared: workload %s is a %s", w.ID, what)
			}
		}
	}
}

// OnlyWriter says that the files of a workload may have one server only: what
// launchroom manages there ("" for an app), by the settings only it gets.
func (w *WorkloadSpec) OnlyWriter() string {
	switch {
	case w.Buckets != nil:
		return "Bucket"
	case w.WalArchive != nil || w.Meilisearch != nil || w.Stop != nil && w.Stop.NoInit:
		return "database"
	}
	return ""
}

// engineImages are the images of managed databases, whatever registry
// mirrors them, and their engine ("" for a Bucket's).
var engineImages = map[string]DatabaseEngine{
	"/library/postgres": EnginePostgres, "/pgvector/pgvector": EnginePostgres, "/postgis/postgis": EnginePostgres,
	"/library/mysql": EngineMySQL, "/library/mariadb": EngineMariaDB, "/library/redis": EngineRedis, "/valkey/valkey": EngineValkey,
	"/library/mongo": EngineMongoDB, "/clickhouse/clickhouse-server": EngineClickHouse, "/getmeili/meilisearch": EngineMeilisearch,
	"/versity/versitygw": "",
}

// EngineImage reports whether the workload runs a database's or a Bucket's own image. A
// managed one with a command of its own has none of OnlyWriter's settings.
func (w *WorkloadSpec) EngineImage() bool {
	_, ok := w.engineOfImage()
	return ok
}

// Engine is the database engine whose own image the workload runs ("" for
// anything else).
func (w *WorkloadSpec) Engine() DatabaseEngine {
	e, _ := w.engineOfImage()
	return e
}

func (w *WorkloadSpec) engineOfImage() (DatabaseEngine, bool) {
	repo := w.Image.Repository()
	for i, e := range engineImages {
		if strings.HasSuffix(repo, i) {
			return e, true
		}
	}
	return "", false
}

func checkEpoch(e *errs, p string, epoch int64) {
	if epoch < 1 || epoch > MaxClaimEpoch {
		e.addf(p, "must be between 1 and %d", int64(MaxClaimEpoch))
	}
}

// StorageServerFile is launchroom/.server-<16 hex>: what one server has on a
// storage. Only that server writes it. The dashboard never sees the file.
type StorageServerFile struct {
	Version int       `json:"version"`
	Storage StorageID `json:"storage"`
	Server  ServerID  `json:"server"`
	// Volumes are the volumes this server made a folder for.
	Volumes []StorageMarkerVolume `json:"volumes,omitzero" jsonschema:"maxItems=1024"`
	Claims  []StorageFileClaim    `json:"claims,omitzero" jsonschema:"maxItems=1024"`
}

// StorageFileClaim is one claim in a server's file.
type StorageFileClaim struct {
	Volume       VolumeID  `json:"volume"`
	Name         HostName  `json:"name"`
	Mode         ClaimMode `json:"mode"`
	Epoch        int64     `json:"epoch"`
	TakeoverFrom ServerID  `json:"takeoverFrom,omitzero"`
}

// Validate checks a file read from a storage. Another version is refused:
// its claims could mean something else.
func (f *StorageServerFile) Validate() error {
	var e errs
	if f.Version != StorageServerFileVersion {
		e.addf("version", "must be %d", StorageServerFileVersion)
	}
	e.check("storage", f.Storage)
	e.check("server", f.Server)
	checkCount(&e, "volumes", len(f.Volumes), 0, MaxStorageFolders)
	checkCount(&e, "claims", len(f.Claims), 0, MaxStorageFolders)
	names := make([]HostName, 0, len(f.Volumes))
	for i, v := range f.Volumes {
		e.check(idx("volumes", i)+".volume", v.Volume)
		e.check(idx("volumes", i)+".name", v.Name)
		names = append(names, v.Name)
	}
	unique(&e, "volumes.name", names)
	names = names[:0]
	for i, c := range f.Claims {
		p := idx("claims", i)
		e.check(p+".volume", c.Volume)
		e.check(p+".name", c.Name)
		(&VolumeClaim{Mode: c.Mode, Epoch: c.Epoch, TakeoverFrom: c.TakeoverFrom}).validate(&e, p, f.Server)
		names = append(names, c.Name)
	}
	unique(&e, "claims.name", names)
	return e.err()
}
