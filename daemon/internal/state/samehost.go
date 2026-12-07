package state

import "regexp"

// ---- Same-host data (D142, docs/03 §13.8, docs/09 R54) ----
//
// An import from another platform on the same server copies its data
// without opening anything to the internet: a database through the import
// relay (db_import source "same_host": launchroomd resolves the source
// container itself and relays the throwaway's connection to it), a volume
// through a read-only copy while the containers using it are stopped
// (volume_import foreignVolume). Both need the server's host switch
// (LR_HOST_INSPECTION, D143); the volume copy needs its "volumes" part.

// FeatureImportRelay announces db_import's same_host source; launchroomd
// announces it only while dockerd-guard reports the host switch on.
const FeatureImportRelay DaemonFeature = "importRelay"

// FeatureForeignVolumeCopy announces volume_import's foreignVolume source;
// launchroomd announces it only while the host switch allows volume reads.
const FeatureForeignVolumeCopy DaemonFeature = "foreignVolumeCopy"

// SourceSameHost is a database container another platform runs on this
// server, reached through the import relay.
const SourceSameHost ImportSourceKind = "same_host"

var reForeignObjectName = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$`)

// ForeignObjectName is the name of a container, swarm service or volume
// another platform created (Docker's name grammar). It only ever selects
// among the foreign objects launchroomd lists itself.
type ForeignObjectName string

// ProtocolSchema implements SchemaDescriber.
func (ForeignObjectName) ProtocolSchema() ScalarSchema { return strSchema(reForeignObjectName, 128) }

// Validate checks the grammar.
func (v ForeignObjectName) Validate() error {
	return checkPattern("foreign object name", string(v), reForeignObjectName, 128)
}

// SameHostSource names the database a same_host import reads. It never
// carries an address: launchroomd resolves Name to a running foreign
// container (by its name, else a running task of the swarm service of
// that name) whose exposed ports include Port, and dials that container's
// address on a local network, its docker_gwbridge address, or a loopback
// port the container publishes.
type SameHostSource struct {
	Name ForeignObjectName `json:"name"`
	Port int               `json:"port" jsonschema:"minimum=1,maximum=65535"`
}

func (s *SameHostSource) validate(e *errs, p string) {
	e.check(p+".name", s.Name)
	if s.Port < 1 || s.Port > 65535 {
		e.addf(p+".port", "must be between 1 and 65535")
	}
}
