package state

import (
	"time"
)

// ---- Standby copies of Bucket services (D160, daemon feature "bucketMirror") ----
//
// A Bucket service (D144) may keep a standby copy on a second server: a
// second versitygw workload of the same service with its own volume,
// published on that server's mesh address only. The primary's server keeps
// the copy in sync in its own loop (NodeState.bucketMirrors), so syncing
// goes on while the dashboard is unreachable. Each pass lists both sides,
// copies new and changed objects (size and ETag, the object_copy markers)
// and deletes on the copy what the primary no longer holds, unless that
// would delete more than a tenth of the copy's objects (the delete guard):
// a mass deletion is a job for backups, not something to mirror at once.

// FeatureBucketMirror announces NodeState.bucketMirrors and
// Report.bucketMirrors (D160).
const FeatureBucketMirror DaemonFeature = "bucketMirror"

// Limits of a bucket mirror.
const (
	// MaxBucketMirrors bounds NodeState.bucketMirrors and Report.bucketMirrors.
	MaxBucketMirrors = 256
	// MinBucketMirrorInterval and MaxBucketMirrorInterval bound the pause
	// between two passes.
	MinBucketMirrorInterval = 30 * time.Second
	MaxBucketMirrorInterval = time.Hour
	// MaxApprovedDeletes bounds BucketMirrorSpec.approvedDeletes.
	MaxApprovedDeletes = 10_000_000
	// maxBucketMirrorMessage bounds BucketMirrorStatus.error.
	maxBucketMirrorMessage = 1024
)

// BucketMirrorSpec is one standby copy this server keeps in sync. The
// buckets, the S3 port, the region and the names of the key variables are
// the ones of the referenced workload's `buckets`; the copy runs the same
// storage engine with the same root keys, so the keys of the workload's own
// env sign the requests to both sides. Nothing secret is in the spec.
type BucketMirrorSpec struct {
	// ID is the Bucket service's instance (one copy per instance).
	ID ServiceInstanceID `json:"id"`
	// Workload is the primary: a serving workload of this NodeState with
	// `buckets` (its container address is read; never another host's).
	Workload WorkloadID `json:"workload"`
	// Target is the copy's S3 port, published on the other server's mesh
	// address (100.64.0.0/10, port 31000-32999); launchroomd dials nothing
	// else for this mirror.
	Target AddrPort `json:"target"`
	// TargetServer is the server that holds the copy (logs and reports).
	TargetServer ServerID `json:"targetServer"`
	// Interval is the pause between two passes (30s to 1h).
	Interval Duration `json:"interval"`
	// Reclaim: before the first pass, copy the objects only the copy holds
	// to the primary (never overwriting, never deleting). Set after a
	// failover, while the old primary rejoins as the copy, so files written
	// there just before it went away are not lost.
	Reclaim bool `json:"reclaim,omitzero"`
	// ApprovedDeletes lets a pass delete up to this many objects on the copy
	// although that is more than the guard allows (the user confirmed the
	// deletions the last report counted). 0: the guard applies.
	ApprovedDeletes int64 `json:"approvedDeletes,omitzero" jsonschema:"minimum=0,maximum=10000000"`
}

func (m *BucketMirrorSpec) validate(e *errs, p string, s *NodeState) {
	e.check(p+".id", m.ID)
	e.check(p+".workload", m.Workload)
	e.check(p+".target", m.Target)
	e.check(p+".targetServer", m.TargetServer)
	e.check(p+".interval", m.Interval)
	if d := m.Interval.Std(); m.Interval.Validate() == nil && (d < MinBucketMirrorInterval || d > MaxBucketMirrorInterval) {
		e.addf(p+".interval", "must be between 30s and 1h")
	}
	if m.ApprovedDeletes < 0 || m.ApprovedDeletes > MaxApprovedDeletes {
		e.addf(p+".approvedDeletes", "must be between 0 and %d", MaxApprovedDeletes)
	}
	if m.TargetServer == s.ServerID {
		e.addf(p+".targetServer", "is this server: a copy lives on another server")
	}
	if m.Workload.Validate() != nil {
		return
	}
	w := s.Workload(m.Workload)
	switch {
	case w == nil:
		e.addf(p+".workload", "references unknown workload %s", m.Workload)
	case w.Buckets == nil:
		e.addf(p+".workload", "workload %s has no buckets", m.Workload)
	case w.Role != RoleServing:
		e.addf(p+".workload", "workload %s isn't serving", m.Workload)
	}
}

// BucketMirrorState is what a mirror is doing.
type BucketMirrorState string

// Mirror states.
const (
	// BucketMirrorSyncing: a pass runs.
	BucketMirrorSyncing BucketMirrorState = "syncing"
	// BucketMirrorIdle: waiting for the next pass; the last one succeeded.
	BucketMirrorIdle BucketMirrorState = "idle"
	// BucketMirrorFailing: the last pass failed (error says why).
	BucketMirrorFailing BucketMirrorState = "failing"
)

var bucketMirrorStates = []string{string(BucketMirrorSyncing), string(BucketMirrorIdle), string(BucketMirrorFailing)}

// ProtocolSchema implements SchemaDescriber.
func (BucketMirrorState) ProtocolSchema() ScalarSchema { return enumSchema(bucketMirrorStates) }

// Validate checks the value.
func (v BucketMirrorState) Validate() error {
	return checkEnum("bucket mirror state", string(v), bucketMirrorStates)
}

// BucketMirrorStatus is Report.bucketMirrors[]: the sync state of one copy,
// reported by the primary's server for every mirror of its NodeState.
type BucketMirrorStatus struct {
	ID    ServiceInstanceID `json:"id"`
	State BucketMirrorState `json:"state"`
	// LastPassAt is when the last pass ended, whatever its outcome.
	LastPassAt *time.Time `json:"lastPassAt,omitzero" jsonschema:"nullable"`
	// LastSyncedAt is when the last complete pass started: every object the
	// primary held then is on the copy (deletions held back by the guard
	// aside). The copy is at most now − lastSyncedAt behind.
	LastSyncedAt *time.Time `json:"lastSyncedAt,omitzero" jsonschema:"nullable"`
	// Objects and Bytes are what the primary held at the last listing.
	Objects int64 `json:"objects" jsonschema:"minimum=0"`
	Bytes   int64 `json:"bytes" jsonschema:"minimum=0"`
	// ObjectsBehind and BytesBehind are the new or changed objects the copy
	// doesn't hold yet (counted down while a pass copies).
	ObjectsBehind int64 `json:"objectsBehind" jsonschema:"minimum=0"`
	BytesBehind   int64 `json:"bytesBehind" jsonschema:"minimum=0"`
	// PendingDeletes are objects on the copy the primary no longer holds
	// that the last pass didn't delete (the guard held them back).
	PendingDeletes int64 `json:"pendingDeletes" jsonschema:"minimum=0"`
	// Guard is set while the last pass held deletions back: more than a
	// tenth of the copy's objects would have gone (and more than 10).
	Guard bool `json:"guard,omitzero"`
	// ReclaimedAt is when the reclaim step of the current spec finished.
	ReclaimedAt *time.Time `json:"reclaimedAt,omitzero" jsonschema:"nullable"`
	// Reclaimed is how many objects the reclaim step copied to the primary.
	Reclaimed int64 `json:"reclaimed,omitzero" jsonschema:"minimum=0"`
	// Error is a short, secret-free reason of the last failed pass.
	Error string `json:"error,omitzero" jsonschema:"maxLength=1024"`
	// ErrorSince is when passes started failing.
	ErrorSince *time.Time `json:"errorSince,omitzero" jsonschema:"nullable"`
}

func (s *BucketMirrorStatus) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".state", s.State)
	counts := []struct {
		name string
		n    int64
	}{{"objects", s.Objects}, {"bytes", s.Bytes}, {"objectsBehind", s.ObjectsBehind}, {"bytesBehind", s.BytesBehind}, {"pendingDeletes", s.PendingDeletes}, {"reclaimed", s.Reclaimed}}
	for _, c := range counts {
		if c.n < 0 {
			e.addf(p+"."+c.name, "must be >= 0")
		}
	}
	checkText(e, p+".error", s.Error, maxBucketMirrorMessage)
	if s.State == BucketMirrorFailing && s.Error == "" {
		e.addf(p+".error", "is required while failing")
	}
}
