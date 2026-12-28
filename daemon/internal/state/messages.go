package state

import (
	"encoding/json/v2"
	"errors"
	"net/netip"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

// Document kinds of the v1 protocol besides NodeState.
const (
	KindEnrollRequest    = "EnrollRequest"
	KindEnrollResponse   = "EnrollResponse"
	KindLeaseRequest     = "LeaseRequest"
	KindTaskLease        = "TaskLease"
	KindHeartbeat        = "TaskHeartbeat"
	KindHeartbeatResult  = "TaskHeartbeatResult"
	KindTaskCompletion   = "TaskCompletion"
	KindReport           = "Report"
	KindLogBatch         = "LogBatch"
	ProtocolVersionV1    = "v1"
	maxProtocolVersions  = 8
	maxDetectedPortCount = 32
	maxProbeErrorLen     = 1024
)

// ---- Enrollment (docs/03 §3) ----

// EnrollRequest is sent once with the join token. It is signed (keyid
// "enroll") with the key in SigningKey, proving possession.
type EnrollRequest struct {
	TypeMeta
	// Token is the single-use join token. It is serialized only by MarshalJSON
	// via Reveal; it is never logged.
	Token            secret.Secret `json:"token" jsonschema:"type=string,pattern=^[A-Za-z0-9_.-]{16\\,256}$"`
	SigningKey       Ed25519Key    `json:"signingKey"`
	SealingKey       X25519Key     `json:"sealingKey"`
	DaemonVersion    Semver        `json:"daemonVersion"`
	ProtocolVersions []string      `json:"protocolVersions" jsonschema:"minItems=1,maxItems=8"`
	Host             HostFacts     `json:"host"`
}

// HostFacts describe the enrolling host (informational, shown in the UI).
type HostFacts struct {
	Hostname Label `json:"hostname"`
	OS       Label `json:"os"`
	Arch     Label `json:"arch"`
	CPUs     int   `json:"cpus" jsonschema:"minimum=1,maximum=4096"`
	// MemoryMB is total host memory if known.
	MemoryMB int `json:"memoryMb,omitzero" jsonschema:"minimum=0"`
	// Hardware describes the machine (device and provider detection); omitted by older daemons.
	Hardware *HardwareFacts `json:"hardware,omitzero" jsonschema:"nullable"`
}

// enrollRequestWire is EnrollRequest with the token as a plain string.
type enrollRequestWire struct {
	TypeMeta
	Token            string     `json:"token"`
	SigningKey       Ed25519Key `json:"signingKey"`
	SealingKey       X25519Key  `json:"sealingKey"`
	DaemonVersion    Semver     `json:"daemonVersion"`
	ProtocolVersions []string   `json:"protocolVersions"`
	Host             HostFacts  `json:"host"`
}

// MarshalJSON reveals the token deliberately; this is the only place it is serialized.
func (r EnrollRequest) MarshalJSON() ([]byte, error) {
	return json.Marshal(enrollRequestWire{
		TypeMeta: r.TypeMeta, Token: r.Token.Reveal(), SigningKey: r.SigningKey, SealingKey: r.SealingKey,
		DaemonVersion: r.DaemonVersion, ProtocolVersions: r.ProtocolVersions, Host: r.Host,
	})
}

// UnmarshalJSON strictly decodes the wire form.
func (r *EnrollRequest) UnmarshalJSON(data []byte) error {
	var w enrollRequestWire
	if err := json.Unmarshal(data, &w, strictOptions()); err != nil {
		return err
	}
	*r = EnrollRequest{
		TypeMeta: w.TypeMeta, Token: secret.Secret(w.Token), SigningKey: w.SigningKey, SealingKey: w.SealingKey,
		DaemonVersion: w.DaemonVersion, ProtocolVersions: w.ProtocolVersions, Host: w.Host,
	}
	return nil
}

// Validate checks the request.
func (r *EnrollRequest) Validate() error {
	var e errs
	r.check(&e, KindEnrollRequest)
	if !reJoinToken.MatchString(r.Token.Reveal()) {
		e.addf("token", "does not match %s", reJoinToken.String())
	}
	e.check("signingKey", r.SigningKey)
	e.check("sealingKey", r.SealingKey)
	e.check("daemonVersion", r.DaemonVersion)
	checkProtocolVersions(&e, r.ProtocolVersions)
	e.check("host.hostname", r.Host.Hostname)
	e.check("host.os", r.Host.OS)
	e.check("host.arch", r.Host.Arch)
	if r.Host.CPUs < 1 || r.Host.CPUs > 4096 {
		e.addf("host.cpus", "must be between 1 and 4096")
	}
	if r.Host.MemoryMB < 0 {
		e.addf("host.memoryMb", "must be >= 0")
	}
	if r.Host.Hardware != nil {
		r.Host.Hardware.validate(&e, "host.hardware")
	}
	return e.err()
}

func checkProtocolVersions(e *errs, vs []string) {
	checkCount(e, "protocolVersions", len(vs), 1, maxProtocolVersions)
	for i, v := range vs {
		if !reProtocolVer.MatchString(v) {
			e.addf(idx("protocolVersions", i), "must look like v1")
		}
	}
}

// ValidJoinToken reports whether s has the join token grammar.
func ValidJoinToken(s string) bool { return reJoinToken.MatchString(s) }

// EnrollResponse is the signed answer to an enrollment. The daemon verifies
// it against the CP key pinned in the install command before trusting anything in it.
type EnrollResponse struct {
	TypeMeta
	ServerID ServerID     `json:"serverId"`
	Status   ServerStatus `json:"status"`
	// ControlPlaneKeys is the trusted key set (kid → "ed25519:<base64>"). It must
	// contain the pinned key under the kid that signed this response.
	ControlPlaneKeys map[KeyID]Ed25519Key `json:"controlPlaneKeys"`
	Registry         RegistryInfo         `json:"registry"`
	// Mesh is set when the mesh is enabled (docs/05 §2).
	Mesh          *MeshEnrollment `json:"mesh,omitzero" jsonschema:"nullable"`
	PollIntervals PollIntervals   `json:"pollIntervals"`
	// Nudge is where realtime nudges come from (docs/03 §4); omitted when off.
	// GET /daemon/v1/config returns the current value later.
	Nudge *NudgeConfig `json:"nudge,omitzero" jsonschema:"nullable"`
}

// RegistryInfo tells the daemon where to pull images from.
type RegistryInfo struct {
	// Address the Docker daemon pulls from: always RegistryAddress, the
	// local forwarder or Zot (launchroomd uses the constant).
	Address AddrPort `json:"address"`
	// ForwardTo is Zot's mesh address on servers other than the control-plane host.
	ForwardTo AddrPort `json:"forwardTo,omitzero"`
}

// MeshEnrollment carries the Headscale pre-auth key. Mesh membership grants no authority.
type MeshEnrollment struct {
	LoginServer HTTPSURL `json:"loginServer"`
	// PreAuthKey is sealed to the daemon's X25519 key.
	PreAuthKey Sealed         `json:"preAuthKey"`
	Tags       []TailscaleTag `json:"tags"`
}

// PollIntervals are the fallback polling intervals (jittered by the daemon).
type PollIntervals struct {
	State Duration `json:"state"`
	Tasks Duration `json:"tasks"`
}

// Validate checks the response.
func (r *EnrollResponse) Validate() error {
	var e errs
	r.check(&e, KindEnrollResponse)
	e.check("serverId", r.ServerID)
	e.check("status", r.Status)
	if len(r.ControlPlaneKeys) == 0 || len(r.ControlPlaneKeys) > 16 {
		e.addf("controlPlaneKeys", "must contain 1-16 keys")
	}
	for kid, k := range r.ControlPlaneKeys {
		e.check("controlPlaneKeys.kid", kid)
		e.check("controlPlaneKeys["+string(kid)+"]", k)
	}
	e.check("registry.address", r.Registry.Address)
	if r.Registry.ForwardTo != "" {
		e.check("registry.forwardTo", r.Registry.ForwardTo)
	}
	if r.Mesh != nil {
		e.check("mesh.loginServer", r.Mesh.LoginServer)
		e.check("mesh.preAuthKey", r.Mesh.PreAuthKey)
		for i, t := range r.Mesh.Tags {
			e.check(idx("mesh.tags", i), t)
		}
	}
	if r.Nudge != nil {
		r.Nudge.validate(&e, "nudge")
	}
	for name, d := range map[string]Duration{"pollIntervals.state": r.PollIntervals.State, "pollIntervals.tasks": r.PollIntervals.Tasks} {
		e.check(name, d)
		if dd := d.Std(); dd != 0 && (dd < time.Second || dd > 10*time.Minute) {
			e.addf(name, "must be between 1s and 10m")
		}
	}
	return e.err()
}

// ---- Tasks (docs/03 §4, §7) ----

// LeaseRequest asks for up to Max tasks of the given types.
type LeaseRequest struct {
	TypeMeta
	Max   int        `json:"max" jsonschema:"minimum=1,maximum=16"`
	Types []TaskType `json:"types" jsonschema:"minItems=1"`
}

// Validate checks the request.
func (r *LeaseRequest) Validate() error {
	var e errs
	r.check(&e, KindLeaseRequest)
	if r.Max < 1 || r.Max > 16 {
		e.addf("max", "must be between 1 and 16")
	}
	checkCount(&e, "types", len(r.Types), 1, len(taskTypes))
	for i, t := range r.Types {
		e.check(idx("types", i), t)
	}
	unique(&e, "types", r.Types)
	return e.err()
}

// TaskLease is the signed response to a lease request (0..n tasks).
type TaskLease struct {
	TypeMeta
	// ServerID is the server the tasks are leased to. The dashboard sends it
	// to launchroomd versions that ask for response binding
	// (ResponseBindingHeader); they refuse a lease without it or for
	// another server (protocol/SIGNING.md §5).
	ServerID ServerID `json:"serverId,omitzero"`
	Tasks    []Task   `json:"tasks" jsonschema:"maxItems=16"`
}

// Validate checks every task.
func (l *TaskLease) Validate() error {
	var e errs
	l.check(&e, KindTaskLease)
	if l.ServerID != "" {
		e.check("serverId", l.ServerID)
	}
	checkCount(&e, "tasks", len(l.Tasks), 0, 16)
	ids := make([]TaskID, 0, len(l.Tasks))
	for i := range l.Tasks {
		l.Tasks[i].validate(&e, idx("tasks", i)+".")
		ids = append(ids, l.Tasks[i].ID)
	}
	unique(&e, "tasks.id", ids)
	return e.err()
}

// TaskHeartbeat extends a lease.
type TaskHeartbeat struct {
	TypeMeta
	Attempt int `json:"attempt" jsonschema:"minimum=1"`
	// Progress is an optional short status line for the UI.
	Progress string `json:"progress,omitzero" jsonschema:"maxLength=256"`
	// Access is the state of a running access task (docs/03 §12).
	Access *AccessStatus `json:"access,omitzero" jsonschema:"nullable"`
	// Copy is how far a running volume_copy is (D170).
	Copy *CopyProgress `json:"copy,omitzero" jsonschema:"nullable"`
}

// Validate checks the heartbeat.
func (h *TaskHeartbeat) Validate() error {
	var e errs
	h.check(&e, KindHeartbeat)
	if h.Attempt < 1 {
		e.addf("attempt", "must be >= 1")
	}
	checkText(&e, "progress", h.Progress, 256)
	if h.Access != nil {
		h.Access.validate(&e, "access")
	}
	if h.Copy != nil {
		h.Copy.validate(&e, "copy")
	}
	return e.err()
}

// TaskHeartbeatResult is the signed response to a heartbeat.
type TaskHeartbeatResult struct {
	TypeMeta
	// ServerID is the server holding the lease; sent and required like
	// TaskLease.ServerID.
	ServerID       ServerID  `json:"serverId,omitzero"`
	LeaseExpiresAt time.Time `json:"leaseExpiresAt"`
	// Cancel asks the daemon to stop the task and complete it as cancelled.
	Cancel bool `json:"cancel"`
}

// Validate checks the result.
func (h *TaskHeartbeatResult) Validate() error {
	var e errs
	h.check(&e, KindHeartbeatResult)
	if h.ServerID != "" {
		e.check("serverId", h.ServerID)
	}
	if h.LeaseExpiresAt.IsZero() {
		e.addf("leaseExpiresAt", "is required")
	}
	return e.err()
}

// TaskCompletion reports the outcome of one attempt. Completion is idempotent
// by (task id, attempt); the client also sends Idempotency-Key "<taskId>:<attempt>".
type TaskCompletion struct {
	TypeMeta
	Attempt int         `json:"attempt" jsonschema:"minimum=1"`
	Outcome TaskOutcome `json:"outcome"`
	// Error is a short, secret-free failure description.
	Error string `json:"error,omitzero" jsonschema:"maxLength=4096"`
	// Failure classifies a failed build or plan task (docs/04 §6).
	Failure *TaskFailure `json:"failure,omitzero" jsonschema:"nullable"`
	TaskResults
}

// TaskResults holds the per-type result of a task; a handler sets the one
// field of its type. Which results are reported for an outcome other than
// success is ForOutcome's rule.
type TaskResults struct {
	// Build is set for successful build tasks.
	Build *BuildResult `json:"build,omitzero" jsonschema:"nullable"`
	// Plan is set for successful plan tasks.
	Plan *PlanResult `json:"plan,omitzero" jsonschema:"nullable"`
	// RunOnce is set for run_once tasks that ran.
	RunOnce *RunOnceResult `json:"runOnce,omitzero" jsonschema:"nullable"`
	// Backup is set for successful backup tasks.
	Backup *BackupResult `json:"backup,omitzero" jsonschema:"nullable"`
	// Restore is set for successful restore tasks.
	Restore *RestoreResult `json:"restore,omitzero" jsonschema:"nullable"`
	// Snapshots is set for successful backup_snapshots tasks.
	Snapshots *BackupSnapshotsResult `json:"snapshots,omitzero" jsonschema:"nullable"`
	// Maintenance is set for successful backup_maintenance tasks.
	Maintenance *MaintenanceResult `json:"maintenance,omitzero" jsonschema:"nullable"`
	// SelfUpdate is set for self_update tasks, succeeded or failed.
	SelfUpdate *SelfUpdateResult `json:"selfUpdate,omitzero" jsonschema:"nullable"`
	// Verify is the result of a verify_restore task.
	Verify *VerifyResult `json:"verify,omitzero" jsonschema:"nullable"`
	// Session is set for finished session tasks (docs/03 §11).
	Session *SessionResult `json:"session,omitzero" jsonschema:"nullable"`
	// Inspection is set for plan tasks with inspect, succeeded or failed,
	// once the checkout exists (docs/20 §2).
	Inspection *RepoInspection `json:"inspection,omitzero" jsonschema:"nullable"`
	// DataImport is set for db_import and volume_import tasks that succeeded (D55).
	DataImport *DataImportResult `json:"dataImport,omitzero" jsonschema:"nullable"`
	// DataExport is set for db_export and volume_export tasks that succeeded (D55).
	DataExport *DataExportResult `json:"dataExport,omitzero" jsonschema:"nullable"`
	// Access is set for finished access tasks, also when they failed (docs/03 §12).
	Access *AccessResult `json:"access,omitzero" jsonschema:"nullable"`
	// Inventory is set for succeeded inventory tasks (docs/03 §13.1).
	Inventory *InventoryResult `json:"inventory,omitzero" jsonschema:"nullable"`
	// ContainerInspection is set for succeeded inspect_container tasks (docs/03 §13.2).
	ContainerInspection *ContainerInspectionResult `json:"containerInspection,omitzero" jsonschema:"nullable"`
	// Cleanup is set for succeeded cleanup tasks (trigger "manual").
	Cleanup *CleanupResult `json:"cleanup,omitzero" jsonschema:"nullable"`
	// CronRequest is set for succeeded cron_request tasks (D139).
	CronRequest *CronRequestResult `json:"cronRequest,omitzero" jsonschema:"nullable"`
	// HostInspection is set for succeeded host_inspection tasks (D143).
	HostInspection *HostInspectionResult `json:"hostInspection,omitzero" jsonschema:"nullable"`
	// ObjectCopy is set for succeeded object_copy tasks (D144).
	ObjectCopy *ObjectCopyResult `json:"objectCopy,omitzero" jsonschema:"nullable"`
	// ServerTest is set for succeeded server_test tasks (D168).
	ServerTest *ServerTestResult `json:"serverTest,omitzero" jsonschema:"nullable"`
	// Screenshot is set for succeeded screenshot tasks (D166), also when
	// the capture was skipped or the page failed.
	Screenshot *ScreenshotResult `json:"screenshot,omitzero" jsonschema:"nullable"`
	// DbMaintenance is set for succeeded db_maintenance tasks and for
	// refused ones (D169).
	DbMaintenance *DbMaintenanceResult `json:"dbMaintenance,omitzero" jsonschema:"nullable"`
	// DbPassword is set for succeeded and refused db_password tasks (D180).
	DbPassword *DbPasswordResult `json:"dbPassword,omitzero" jsonschema:"nullable"`
	// StorageSetup and VolumeCopy are set for succeeded and refused
	// storage_setup and volume_copy tasks (D170).
	StorageSetup *StorageSetupResult `json:"storageSetup,omitzero" jsonschema:"nullable"`
	VolumeCopy   *VolumeCopyResult   `json:"volumeCopy,omitzero" jsonschema:"nullable"`
	// StreamRefusal is set for refused volume_export and volume_import tasks
	// with a stream (D170).
	StreamRefusal StreamRefusal `json:"streamRefusal,omitzero"`
}

// ForOutcome returns the results reported for an attempt with outcome o. A
// succeeded attempt reports everything. Self-update, session and access
// results describe what happened on the server, so they are reported for
// every outcome; a plan's inspection is reported unless the attempt was
// released (it is retried and will read the checkout again).
func (r TaskResults) ForOutcome(o TaskOutcome) TaskResults {
	if o == OutcomeSucceeded {
		return r
	}
	out := TaskResults{SelfUpdate: r.SelfUpdate, Session: r.Session, Access: r.Access, DbMaintenance: r.DbMaintenance, DbPassword: r.DbPassword,
		StorageSetup: r.StorageSetup, VolumeCopy: r.VolumeCopy, StreamRefusal: r.StreamRefusal}
	if o != OutcomeReleased {
		out.Inspection = r.Inspection
	}
	return out
}

// SelfUpdateResult describes a finished self_update (docs/11 §4).
type SelfUpdateResult struct {
	Scope       UpdateScope `json:"scope"`
	FromVersion Semver      `json:"fromVersion"`
	ToVersion   Semver      `json:"toVersion"`
	// RolledBack is true when the new version was installed but did not
	// become healthy and the previous version (fromVersion) was restored.
	RolledBack bool `json:"rolledBack"`
	// Reason is why the new version was rolled back (secret-free).
	Reason string `json:"reason,omitzero" jsonschema:"maxLength=4096"`
}

func (r *SelfUpdateResult) validate(e *errs) {
	e.check("selfUpdate.scope", r.Scope)
	e.check("selfUpdate.fromVersion", r.FromVersion)
	e.check("selfUpdate.toVersion", r.ToVersion)
	checkText(e, "selfUpdate.reason", r.Reason, MaxMessageLen)
}

// BuildResult is the outcome of a build.
type BuildResult struct {
	// Image is the pushed image, digest-pinned in the spec's repository
	// ("127.0.0.1:5000/apps/<service>@sha256:…"). The digest is that of the
	// image index, which also carries the SBOM and provenance attestations.
	Image      ImageRef `json:"image"`
	DurationMs int64    `json:"durationMs" jsonschema:"minimum=0"`
	// Summary is what was detected and applied ("we detected…", docs/04 §4).
	Summary *BuildSummary `json:"summary,omitzero" jsonschema:"nullable"`
	// SecretsHash is HMAC-SHA256, under a key random per launchroomd process,
	// over the sorted NAME=value pairs of the build-scoped variables (busts the
	// build cache, docs/04 §7). Omitted without build variables. The dashboard
	// doesn't keep it.
	SecretsHash SHA256Hex `json:"secretsHash,omitzero"`
	// Attestations attached to the image index.
	Attestations []AttestationKind `json:"attestations,omitzero" jsonschema:"nullable,maxItems=2"`
}

// RunOnceResult is the outcome of a one-off container.
type RunOnceResult struct {
	// ExitCode is the container's exit code, or 0 when launchroomd stopped
	// it after a passing probe.
	ExitCode   int   `json:"exitCode"`
	DurationMs int64 `json:"durationMs" jsonschema:"minimum=0"`
	// Probe is the outcome of the spec's start check (docs/20 §5).
	Probe *ProbeOutcome `json:"probe,omitzero" jsonschema:"nullable"`
	// OutputTruncated: the output passed the spec's outputLimit and the rest
	// was not shipped (daemon feature "commandRuns").
	OutputTruncated bool `json:"outputTruncated,omitzero"`
}

// ProbeOutcome is what a run_once start check found.
type ProbeOutcome struct {
	// Listening: the container accepted TCP connections on the port (and the
	// HTTP path answered below 500, when one was given).
	Listening bool  `json:"listening"`
	AfterMs   int64 `json:"afterMs" jsonschema:"minimum=0"`
	// HTTPStatus is the status of the HTTP check, if one ran.
	HTTPStatus int `json:"httpStatus,omitzero" jsonschema:"minimum=100,maximum=599"`
	// Exited: the container stopped before the check passed.
	Exited bool `json:"exited"`
	// ListeningPorts are the TCP ports the process did open (when not listening).
	ListeningPorts []Port `json:"listeningPorts,omitzero" jsonschema:"nullable,maxItems=16"`
}

func (p *ProbeOutcome) validate(e *errs) {
	if p.AfterMs < 0 {
		e.addf("runOnce.probe.afterMs", "must be >= 0")
	}
	if p.HTTPStatus != 0 && (p.HTTPStatus < 100 || p.HTTPStatus > 599) {
		e.addf("runOnce.probe.httpStatus", "must be 100-599")
	}
	checkCount(e, "runOnce.probe.listeningPorts", len(p.ListeningPorts), 0, maxProbePorts)
	for i, port := range p.ListeningPorts {
		e.check(idx("runOnce.probe.listeningPorts", i), port)
	}
}

// Validate checks the completion.
func (c *TaskCompletion) Validate() error {
	var e errs
	c.check(&e, KindTaskCompletion)
	if c.Attempt < 1 {
		e.addf("attempt", "must be >= 1")
	}
	e.check("outcome", c.Outcome)
	checkText(&e, "error", c.Error, MaxMessageLen)
	if c.Build != nil {
		c.Build.validate(&e)
	}
	if c.Plan != nil {
		c.Plan.validate(&e)
	}
	if c.RunOnce != nil && c.RunOnce.Probe != nil {
		c.RunOnce.Probe.validate(&e)
	}
	if c.Inspection != nil {
		c.Inspection.validate(&e)
	}
	if c.Failure != nil {
		c.Failure.validate(&e)
		if c.Outcome == OutcomeSucceeded {
			e.addf("failure", "is only valid for failed tasks")
		}
	}
	if c.RunOnce != nil && c.RunOnce.DurationMs < 0 {
		e.addf("runOnce.durationMs", "must be >= 0")
	}
	if c.Backup != nil {
		c.Backup.validate(&e)
	}
	if c.Restore != nil {
		c.Restore.validate(&e)
	}
	if c.Snapshots != nil {
		c.Snapshots.validate(&e)
	}
	if c.Maintenance != nil {
		c.Maintenance.validate(&e)
	}
	if c.SelfUpdate != nil {
		c.SelfUpdate.validate(&e)
	}
	if c.Verify != nil {
		c.Verify.validate(&e)
	}
	if c.Session != nil {
		c.Session.validate(&e)
	}
	if c.DataImport != nil {
		c.DataImport.validate(&e)
	}
	if c.DataExport != nil {
		c.DataExport.validate(&e)
	}
	if c.Access != nil {
		c.Access.validate(&e)
	}
	if c.Inventory != nil {
		c.Inventory.validate(&e)
	}
	if c.ContainerInspection != nil {
		c.ContainerInspection.validate(&e)
	}
	if c.Cleanup != nil {
		c.Cleanup.validate(&e, "cleanup")
	}
	if c.CronRequest != nil {
		c.CronRequest.validate(&e, "cronRequest")
	}
	if c.HostInspection != nil {
		c.HostInspection.validate(&e)
	}
	if c.ObjectCopy != nil {
		c.ObjectCopy.validate(&e)
	}
	if c.ServerTest != nil {
		c.ServerTest.validate(&e)
	}
	if c.Screenshot != nil {
		c.Screenshot.validate(&e)
	}
	if c.StreamRefusal != "" {
		e.check("streamRefusal", c.StreamRefusal)
	}
	if c.DbMaintenance != nil {
		c.DbMaintenance.validate(&e)
	}
	if c.DbPassword != nil {
		c.DbPassword.validate(&e)
	}
	if c.StorageSetup != nil {
		c.StorageSetup.validate(&e)
	}
	if c.VolumeCopy != nil {
		c.VolumeCopy.validate(&e)
	}
	return e.err()
}

// ---- Reports (docs/03 §9) ----

// Report is the daemon's observed state. Seq is monotonic per daemon; the
// dashboard ignores reports older than the last applied one per workload.
type Report struct {
	TypeMeta
	ServerID   ServerID  `json:"serverId"`
	ObservedAt time.Time `json:"observedAt"`
	Seq        uint64    `json:"seq" jsonschema:"minimum=1"`
	// Full is true for a complete snapshot (always after reconnecting), false for deltas.
	Full bool `json:"full"`
	// AppliedVersion is the NodeState version the daemon is converging to (0 = none yet).
	AppliedVersion int64            `json:"appliedVersion" jsonschema:"minimum=0"`
	Workloads      []WorkloadStatus `json:"workloads" jsonschema:"maxItems=1024"`
	// Host carries current host facts (resources, Docker version).
	Host *HostStatus `json:"host,omitzero" jsonschema:"nullable"`
	// Ingress is the state of the local Caddy (edge servers; omitted when Caddy is disabled).
	Ingress *IngressStatus `json:"ingress,omitzero" jsonschema:"nullable"`
	// StateRejected is set while the newest NodeState the dashboard served was
	// rejected (it did not decode or validate); launchroomd keeps converging to
	// its last good state (appliedVersion). Omitted otherwise.
	StateRejected *Rejection `json:"stateRejected,omitzero" jsonschema:"nullable"`
	// VolumeDeletions are the outcomes of the current NodeState's deleteVolumes. Omitted when none were requested.
	VolumeDeletions []VolumeDeletionResult `json:"volumeDeletions,omitzero" jsonschema:"nullable"`
	// Metrics are per-minute usage aggregates not delivered yet; omitted when there are none.
	Metrics *ReportMetrics `json:"metrics,omitzero" jsonschema:"nullable"`
	// WalArchives is the WAL shipping state of every workload with a
	// walArchive (point-in-time recovery); omitted when there is none.
	WalArchives []WalArchiveStatus `json:"walArchives,omitzero" jsonschema:"nullable,maxItems=256"`
	// Events are container lifecycle events not delivered yet (D68), oldest
	// first; omitted when there are none.
	Events []WorkloadEvent `json:"events,omitzero" jsonschema:"nullable,maxItems=256"`
	// ControlPlane is what the watchdog saw and did (system.watchdog);
	// omitted on servers without one.
	ControlPlane *ControlPlaneHealth `json:"controlPlane,omitzero" jsonschema:"nullable"`
	// Hibernation is the state of every hibernation group of the current
	// NodeState (D115, docs/24); omitted when there is none.
	Hibernation []HibernationGroupStatus `json:"hibernation,omitzero" jsonschema:"nullable,maxItems=256"`
	// HibernationEvents are group events not delivered yet, oldest first
	// (repeated until a report carrying them was accepted); omitted when
	// there are none.
	HibernationEvents []HibernationEvent `json:"hibernationEvents,omitzero" jsonschema:"nullable,maxItems=64"`
	// StaticSites is the state of every static site of the current
	// NodeState (D149, docs/05 §4.3); omitted when there is none.
	StaticSites []StaticSiteStatus `json:"staticSites,omitzero" jsonschema:"nullable,maxItems=1024"`
	// BucketMirrors is the sync state of every bucket mirror of the current
	// NodeState (D160); omitted when there is none.
	BucketMirrors []BucketMirrorStatus `json:"bucketMirrors,omitzero" jsonschema:"nullable,maxItems=256"`
	// Storage is what launchroomd sees of the server's disks and network
	// shares (D170); omitted when nothing changed since the last report.
	Storage *StorageReport `json:"storage,omitzero" jsonschema:"nullable"`
}

// Rejection describes a NodeState launchroomd refused (Report.stateRejected).
type Rejection struct {
	// Version of the rejected document (0 when it could not be read).
	Version int64 `json:"version" jsonschema:"minimum=0"`
	// Error is the validation error (secret-free; documents carry sealed values only).
	Error      string    `json:"error" jsonschema:"maxLength=4096"`
	RejectedAt time.Time `json:"rejectedAt"`
}

// VolumeDeletionResult is the outcome of one NodeState.deleteVolumes entry.
type VolumeDeletionResult struct {
	ID      VolumeID              `json:"id"`
	Name    HostName              `json:"name"`
	Outcome VolumeDeletionOutcome `json:"outcome"`
	// Message explains refused and failed outcomes.
	Message string    `json:"message,omitzero" jsonschema:"maxLength=1024"`
	At      time.Time `json:"at"`
}

// HostStatus describes the server at report time.
type HostStatus struct {
	CPUs int `json:"cpus" jsonschema:"minimum=1,maximum=4096"`
	// MemoryMB is total host memory as seen by Docker (0 if unknown).
	MemoryMB int `json:"memoryMb" jsonschema:"minimum=0"`
	// DiskTotalMB and DiskFreeMB describe the filesystem of the daemon data dir (0 if unknown).
	DiskTotalMB int64 `json:"diskTotalMb" jsonschema:"minimum=0"`
	DiskFreeMB  int64 `json:"diskFreeMb" jsonschema:"minimum=0"`
	// DockerVersion is the Docker Engine version; empty if Docker is unreachable.
	DockerVersion Label  `json:"dockerVersion,omitzero"`
	DaemonVersion Semver `json:"daemonVersion"`
	// Health is the latest periodic host health snapshot (collected every few
	// minutes, repeated in every report until the next one).
	Health *HostHealth `json:"health,omitzero" jsonschema:"nullable"`
	// Mesh is the mesh client's state (docs/05 §2); omitted when the mesh is off.
	Mesh *MeshStatus `json:"mesh,omitzero" jsonschema:"nullable"`
	// Hardware describes the machine; sent when it changed or was not
	// acknowledged yet, and at least hourly (omitted otherwise).
	Hardware *HardwareFacts `json:"hardware,omitzero" jsonschema:"nullable"`
	// Links are the latest private-network measurements to the peers of
	// system.linkProbe (docs/05 §2.1); omitted when there are none.
	Links []LinkMeasurement `json:"links,omitzero" jsonschema:"nullable,maxItems=256"`
	// Features are the optional protocol features this launchroomd
	// understands (SupportedFeatures); the dashboard sends optional
	// NodeState fields only to servers that listed them.
	Features []DaemonFeature `json:"features,omitzero" jsonschema:"nullable,maxItems=128,uniqueItems=true"`
	// ControlPlane says which dashboard URL launchroomd uses: its configured
	// fallback or the adopted canonical origin (docs/03 §4.2).
	ControlPlane *ControlPlaneStatus `json:"controlPlane,omitzero" jsonschema:"nullable"`
	// Runtime is how launchroomd runs here (rootless Docker, dockerd-guard)
	// and the resulting capability matrix (D49); omitted until known.
	Runtime *HostRuntime `json:"runtime,omitzero" jsonschema:"nullable"`
	// PublicAddresses are where the internet reaches this server: what DNS
	// records must point at (docs/05 §5). Omitted until known.
	PublicAddresses *PublicAddresses `json:"publicAddresses,omitzero" jsonschema:"nullable"`
	// Registry is whether this server reaches the launchroom registry it
	// pulls images from (D68): checked every few minutes, so a server that
	// can't download images shows before a deploy hangs on it.
	Registry *RegistryReach `json:"registry,omitzero" jsonschema:"nullable"`
	// Docker is whether launchroomd reaches Docker (through dockerd-guard).
	Docker *DockerReach `json:"docker,omitzero" jsonschema:"nullable"`
	// Reconcile is how the last reconcile passes went.
	Reconcile *ReconcileStatus `json:"reconcile,omitzero" jsonschema:"nullable"`
	// Daemon is when launchroomd and the host started and how launchroomd's
	// previous run ended.
	Daemon *DaemonRun `json:"daemon,omitzero" jsonschema:"nullable"`
	// LastRefusal is the dashboard's last refusal of a signed request,
	// until a report carrying it was accepted.
	LastRefusal *Refusal `json:"lastRefusal,omitzero" jsonschema:"nullable"`
}

// RegistryReach is the latest check of the image registry from this server
// (GET /v2/ through its local registry address; any HTTP answer counts).
type RegistryReach struct {
	Reachable bool      `json:"reachable"`
	CheckedAt time.Time `json:"checkedAt"`
	// LatencyMs is the time to the first answer (reachable only).
	LatencyMs int `json:"latencyMs,omitzero" jsonschema:"minimum=0"`
	// Error is why it isn't reachable (secret-free).
	Error string `json:"error,omitzero" jsonschema:"maxLength=512"`
}

// PublicAddresses are the server's public addresses as IP echo services see
// them, or as LR_PUBLIC_IPS sets them. Private, CGNAT, Docker, loopback,
// link-local, ULA, documentation and other special ranges are never sent
// (PublicIP). At least one address is set.
type PublicAddresses struct {
	IPv4       IPAddr    `json:"ipv4,omitzero"`
	IPv6       IPAddr    `json:"ipv6,omitzero"`
	DetectedAt time.Time `json:"detectedAt"`
	// BehindNat is set when the IPv4 address is on none of the host's own
	// interfaces: a router (at home, in an office) or a cloud provider's
	// 1:1 NAT is in front. A hint for the dashboard's reachability check
	// (D151), never a verdict on its own.
	BehindNat bool `json:"behindNat,omitzero"`
}

func (p *PublicAddresses) validate(e *errs, path string) {
	if p.IPv4 == "" && p.IPv6 == "" {
		e.addf(path, "needs an ipv4 or ipv6 address")
	}
	if p.IPv4 != "" {
		if err := p.IPv4.Validate(); err != nil {
			e.add(path+".ipv4", err)
		} else if a, _ := netip.ParseAddr(string(p.IPv4)); !a.Is4() || !PublicIP(a) {
			e.addf(path+".ipv4", "must be a public IPv4 address")
		}
	}
	if p.IPv6 != "" {
		if err := p.IPv6.Validate(); err != nil {
			e.add(path+".ipv6", err)
		} else if a, _ := netip.ParseAddr(string(p.IPv6)); !a.Is6() || a.Is4In6() || !PublicIP(a) {
			e.addf(path+".ipv6", "must be a public IPv6 address")
		}
	}
	if p.DetectedAt.IsZero() {
		e.addf(path+".detectedAt", "is required")
	}
}

// IngressStatus reports whether the rendered route table is live in Caddy.
type IngressStatus struct {
	State IngressState `json:"state"`
	// Routes is the number of routes in the applied config.
	Routes int `json:"routes" jsonschema:"minimum=0"`
	// AppliedAt is when the current config was loaded into Caddy.
	AppliedAt *time.Time `json:"appliedAt,omitzero" jsonschema:"nullable"`
	// Message is a short, secret-free explanation when state is not applied.
	Message string `json:"message,omitzero" jsonschema:"maxLength=4096"`
	// Certificates is the certificate state of every routed host (docs/05 §5).
	Certificates []CertificateStatus `json:"certificates,omitzero" jsonschema:"nullable,maxItems=4096"`
	// Storage reports where certificates are kept (shared storage, local, degraded).
	Storage *CertStorageStatus `json:"storage,omitzero" jsonschema:"nullable"`
	// Waf is the web firewall's state at this edge (docs/03 §13.4); sent by
	// edges announcing the daemon feature "waf".
	Waf *WafStatus `json:"waf,omitzero" jsonschema:"nullable"`
	// Reason classifies why Caddy isn't serving (state not applied).
	Reason IngressFailureReason `json:"reason,omitzero"`
	// Port is the port another process holds (port_in_use).
	Port *Port `json:"port,omitzero" jsonschema:"nullable"`
	// Process is the name of that process (/proc/<pid>/comm), if found.
	Process string `json:"process,omitzero" jsonschema:"maxLength=64"`
	// Output are Caddy's last log lines (at most 30, 2 KiB each, masked).
	Output []LogLine `json:"output,omitzero" jsonschema:"nullable,maxItems=30"`
	// Mode is where the applied config listens (D141; daemon feature
	// ingressStandby). A refused switch keeps the standby config serving.
	Mode IngressMode `json:"mode,omitzero"`
	// Standby is set while the applied config is the standby one: its
	// loopback ports and whether the host's 80 and 443 are free (D141).
	Standby *IngressStandbyStatus `json:"standby,omitzero" jsonschema:"nullable"`
}

// ProbeStatus is the result of the daemon's external health probe.
type ProbeStatus struct {
	State ProbeState `json:"state"`
	// ConsecutiveFailures counts failures after the start period.
	ConsecutiveFailures int        `json:"consecutiveFailures" jsonschema:"minimum=0"`
	LastCheckedAt       *time.Time `json:"lastCheckedAt,omitzero" jsonschema:"nullable"`
	// LastError is the last probe failure (e.g. "connection refused", "HTTP 500").
	LastError string `json:"lastError,omitzero" jsonschema:"maxLength=1024"`
	// Attempts counts the checks since the container started, including
	// those in the start period (D68: "attempt 3" on the Health step).
	Attempts int `json:"attempts,omitzero" jsonschema:"minimum=0"`
	// Body is the start of the last failing answer (at most 300 bytes,
	// masked like log lines), for HTTP probes that got one.
	Body string `json:"body,omitzero" jsonschema:"maxLength=300"`
	// Hint names what the last failing answer means.
	Hint ProbeHint `json:"hint,omitzero"`
}

// WorkloadStatus is the observed state of one workload.
type WorkloadStatus struct {
	ID         WorkloadID    `json:"id"`
	Phase      WorkloadPhase `json:"phase"`
	ObservedAt time.Time     `json:"observedAt"`
	// ContainerID is the Docker container id (64 hex) if one exists.
	ContainerID  string     `json:"containerId,omitzero" jsonschema:"pattern=^[a-f0-9]{64}$"`
	StartedAt    *time.Time `json:"startedAt,omitzero" jsonschema:"nullable"`
	ExitCode     *int       `json:"exitCode,omitzero" jsonschema:"nullable"`
	RestartCount int        `json:"restartCount" jsonschema:"minimum=0"`
	// Message is a short, secret-free explanation (e.g. probe failure).
	Message string `json:"message,omitzero" jsonschema:"maxLength=4096"`
	// DetectedPorts are TCP ports the container listens on (port discovery).
	// Omitted when discovery is not possible.
	DetectedPorts []Port `json:"detectedPorts,omitzero" jsonschema:"nullable,maxItems=32"`
	// Health is the external probe result; omitted for workloads without a probe.
	Health *ProbeStatus `json:"health,omitzero" jsonschema:"nullable"`
	// Pull is the progress of the image pull while the phase is pulling.
	Pull *PullProgress `json:"pull,omitzero" jsonschema:"nullable"`
	// Issue is set while the container is clearly misconfigured (crash loop,
	// port mismatch; D68): the dashboard fails a rollout on it right away.
	Issue *WorkloadIssue `json:"issue,omitzero" jsonschema:"nullable"`
	// PortHint names the port misconfiguration the message explains, while
	// the health check fails (the ports are in detectedPorts).
	PortHint PortHint `json:"portHint,omitzero"`
	// Failure is why the container can't be pulled, created or started right
	// now (typed at the source); omitted once it runs.
	Failure *WorkloadFailure `json:"failure,omitzero" jsonschema:"nullable"`
	// Image is what the workload's image config says (user, exposed ports),
	// once pulled.
	Image *ImageFacts `json:"image,omitzero" jsonschema:"nullable"`
}

// PortHint is a known port misconfiguration of a workload.
type PortHint string

// Port hints.
const (
	// PortHintLoopbackOnly: the app listens on the port, on 127.0.0.1 only.
	PortHintLoopbackOnly PortHint = "loopback_only"
	// PortHintNoPort: the app listens on no TCP port.
	PortHintNoPort PortHint = "no_port"
	// PortHintWrongPort: the app listens on other ports.
	PortHintWrongPort PortHint = "wrong_port"
)

var portHints = []string{string(PortHintLoopbackOnly), string(PortHintNoPort), string(PortHintWrongPort)}

// ProtocolSchema implements SchemaDescriber.
func (PortHint) ProtocolSchema() ScalarSchema { return enumSchema(portHints) }

// Validate checks the value.
func (v PortHint) Validate() error { return checkEnum("port hint", string(v), portHints) }

// PullProgress is an in-flight image pull: compressed layer bytes downloaded
// of the total (0 while the total is not known, e.g. while mirroring).
type PullProgress struct {
	Stage           PullStage `json:"stage"`
	DownloadedBytes int64     `json:"downloadedBytes" jsonschema:"minimum=0"`
	TotalBytes      int64     `json:"totalBytes" jsonschema:"minimum=0"`
	// UpdatedAt is when the pull last moved (a new stage or more bytes;
	// D68): a pull that is still "pulling" but hasn't moved for minutes is
	// stuck, whatever the report's time says.
	UpdatedAt *time.Time `json:"updatedAt,omitzero" jsonschema:"nullable"`
}

// Validate checks the report.
func (r *Report) Validate() error {
	var e errs
	r.check(&e, KindReport)
	e.check("serverId", r.ServerID)
	if r.ObservedAt.IsZero() {
		e.addf("observedAt", "is required")
	}
	if r.Seq < 1 {
		e.addf("seq", "must be >= 1")
	}
	if r.AppliedVersion < 0 {
		e.addf("appliedVersion", "must be >= 0")
	}
	checkCount(&e, "workloads", len(r.Workloads), 0, maxListItems)
	ids := make([]WorkloadID, 0, len(r.Workloads))
	for i, w := range r.Workloads {
		p := idx("workloads", i)
		e.check(p+".id", w.ID)
		e.check(p+".phase", w.Phase)
		if w.ObservedAt.IsZero() {
			e.addf(p+".observedAt", "is required")
		}
		if w.ContainerID != "" && !reHex64.MatchString(w.ContainerID) {
			e.addf(p+".containerId", "must be 64 lowercase hex characters")
		}
		if w.RestartCount < 0 {
			e.addf(p+".restartCount", "must be >= 0")
		}
		checkText(&e, p+".message", w.Message, MaxMessageLen)
		checkCount(&e, p+".detectedPorts", len(w.DetectedPorts), 0, maxDetectedPortCount)
		for j, port := range w.DetectedPorts {
			e.check(idx(p+".detectedPorts", j), port)
		}
		if h := w.Health; h != nil {
			e.check(p+".health.state", h.State)
			if h.ConsecutiveFailures < 0 {
				e.addf(p+".health.consecutiveFailures", "must be >= 0")
			}
			checkText(&e, p+".health.lastError", h.LastError, maxProbeErrorLen)
			if h.Attempts < 0 {
				e.addf(p+".health.attempts", "must be >= 0")
			}
			checkText(&e, p+".health.body", h.Body, MaxProbeBody)
			if h.Hint != "" {
				e.check(p+".health.hint", h.Hint)
			}
		}
		if w.Failure != nil {
			w.Failure.validate(&e, p+".failure")
		}
		if w.Image != nil {
			w.Image.validate(&e, p+".image")
		}
		if w.Issue != nil {
			w.Issue.validate(&e, p+".issue")
		}
		if w.PortHint != "" {
			e.check(p+".portHint", w.PortHint)
		}
		if pp := w.Pull; pp != nil {
			e.check(p+".pull.stage", pp.Stage)
			if pp.DownloadedBytes < 0 || pp.TotalBytes < 0 {
				e.addf(p+".pull", "sizes must be >= 0")
			}
		}
		ids = append(ids, w.ID)
	}
	unique(&e, "workloads.id", ids)
	if h := r.Host; h != nil {
		if h.CPUs < 1 || h.CPUs > 4096 {
			e.addf("host.cpus", "must be between 1 and 4096")
		}
		if h.MemoryMB < 0 || h.DiskTotalMB < 0 || h.DiskFreeMB < 0 {
			e.addf("host", "sizes must be >= 0")
		}
		if h.DockerVersion != "" {
			e.check("host.dockerVersion", h.DockerVersion)
		}
		e.check("host.daemonVersion", h.DaemonVersion)
		if h.Health != nil {
			h.Health.validate(&e, "host.health")
		}
		if h.Mesh != nil {
			h.Mesh.validate(&e, "host.mesh")
		}
		if h.Hardware != nil {
			h.Hardware.validate(&e, "host.hardware")
		}
		validateLinks(&e, "host.links", h.Links)
		validateFeatures(&e, "host.features", h.Features)
		if h.ControlPlane != nil {
			h.ControlPlane.validate(&e, "host.controlPlane")
		}
		if h.Runtime != nil {
			h.Runtime.validate(&e, "host.runtime")
		}
		if r := h.Registry; r != nil {
			if r.CheckedAt.IsZero() {
				e.addf("host.registry.checkedAt", "is required")
			}
			if r.LatencyMs < 0 {
				e.addf("host.registry.latencyMs", "must be >= 0")
			}
			checkText(&e, "host.registry.error", r.Error, 512)
		}
		if h.PublicAddresses != nil {
			h.PublicAddresses.validate(&e, "host.publicAddresses")
		}
		if d := h.Docker; d != nil {
			if d.CheckedAt.IsZero() {
				e.addf("host.docker.checkedAt", "is required")
			}
			checkText(&e, "host.docker.error", d.Error, 512)
		}
		if h.Reconcile != nil {
			h.Reconcile.validate(&e, "host.reconcile")
		}
		if h.Daemon != nil {
			h.Daemon.validate(&e, "host.daemon")
		}
		if h.LastRefusal != nil {
			h.LastRefusal.validate(&e, "host.lastRefusal")
		}
	}
	if m := r.Metrics; m != nil {
		m.validate(&e, "metrics")
	}
	if in := r.Ingress; in != nil {
		e.check("ingress.state", in.State)
		if in.Routes < 0 {
			e.addf("ingress.routes", "must be >= 0")
		}
		checkText(&e, "ingress.message", in.Message, MaxMessageLen)
		in.validateCerts(&e)
		if in.Waf != nil {
			in.Waf.validate(&e, "ingress.waf")
		}
		if in.Reason != "" {
			e.check("ingress.reason", in.Reason)
		}
		if in.Port != nil {
			e.check("ingress.port", *in.Port)
		}
		if in.Mode != "" {
			e.check("ingress.mode", in.Mode)
		}
		if in.Standby != nil {
			in.Standby.validate(&e, "ingress.standby")
			if in.Mode != IngressStandby {
				e.addf("ingress.standby", "is only sent in standby")
			}
		}
		checkText(&e, "ingress.process", in.Process, maxIngressProcess)
		if hasControl(in.Process) {
			e.addf("ingress.process", "contains control characters")
		}
		checkCount(&e, "ingress.output", len(in.Output), 0, MaxIngressOutputLines)
		for j, l := range in.Output {
			lp := idx("ingress.output", j)
			if l.Time.IsZero() {
				e.addf(lp+".time", "is required")
			}
			e.check(lp+".stream", l.Stream)
			checkText(&e, lp+".text", l.Text, maxEventOutputLine)
		}
	}
	if sr := r.StateRejected; sr != nil {
		if sr.Version < 0 {
			e.addf("stateRejected.version", "must be >= 0")
		}
		checkText(&e, "stateRejected.error", sr.Error, MaxMessageLen)
		if sr.RejectedAt.IsZero() {
			e.addf("stateRejected.rejectedAt", "is required")
		}
	}
	checkCount(&e, "volumeDeletions", len(r.VolumeDeletions), 0, maxListItems)
	// By name: a volume and its old copies share one id (D170).
	delNames := make([]HostName, 0, len(r.VolumeDeletions))
	for i, d := range r.VolumeDeletions {
		p := idx("volumeDeletions", i)
		e.check(p+".id", d.ID)
		e.check(p+".name", d.Name)
		e.check(p+".outcome", d.Outcome)
		checkText(&e, p+".message", d.Message, 1024)
		if d.At.IsZero() {
			e.addf(p+".at", "is required")
		}
		delNames = append(delNames, d.Name)
	}
	unique(&e, "volumeDeletions.name", delNames)
	if r.Storage != nil {
		r.Storage.validate(&e, "storage")
	}
	checkCount(&e, "walArchives", len(r.WalArchives), 0, maxWalArchives)
	walIDs := make([]WorkloadID, 0, len(r.WalArchives))
	for i := range r.WalArchives {
		r.WalArchives[i].validate(&e, idx("walArchives", i))
		walIDs = append(walIDs, r.WalArchives[i].Workload)
	}
	unique(&e, "walArchives.workload", walIDs)
	checkCount(&e, "events", len(r.Events), 0, MaxReportEvents)
	for i := range r.Events {
		r.Events[i].validate(&e, idx("events", i))
	}
	if r.ControlPlane != nil {
		r.ControlPlane.validate(&e, "controlPlane")
	}
	checkCount(&e, "staticSites", len(r.StaticSites), 0, maxListItems)
	siteIDs := make([]StaticSiteID, 0, len(r.StaticSites))
	for i := range r.StaticSites {
		r.StaticSites[i].validate(&e, idx("staticSites", i))
		siteIDs = append(siteIDs, r.StaticSites[i].ID)
	}
	unique(&e, "staticSites.id", siteIDs)
	checkCount(&e, "bucketMirrors", len(r.BucketMirrors), 0, MaxBucketMirrors)
	mirrorIDs := make([]ServiceInstanceID, 0, len(r.BucketMirrors))
	for i := range r.BucketMirrors {
		r.BucketMirrors[i].validate(&e, idx("bucketMirrors", i))
		mirrorIDs = append(mirrorIDs, r.BucketMirrors[i].ID)
	}
	unique(&e, "bucketMirrors.id", mirrorIDs)
	checkCount(&e, "hibernation", len(r.Hibernation), 0, MaxHibernationGroups)
	hibKeys := make([]HibernationKey, 0, len(r.Hibernation))
	for i := range r.Hibernation {
		r.Hibernation[i].validate(&e, idx("hibernation", i))
		hibKeys = append(hibKeys, r.Hibernation[i].Key)
	}
	unique(&e, "hibernation.key", hibKeys)
	checkCount(&e, "hibernationEvents", len(r.HibernationEvents), 0, MaxHibernationEvents)
	for i := range r.HibernationEvents {
		r.HibernationEvents[i].validate(&e, idx("hibernationEvents", i))
	}
	return e.err()
}

// ---- Logs ----

// LogBatch ships log chunks (docs/03 §4).
type LogBatch struct {
	TypeMeta
	Chunks []LogChunk `json:"chunks" jsonschema:"minItems=1,maxItems=256"`
}

// LogChunk is a run of lines from one source; Seq is monotonic per source.
type LogChunk struct {
	Source LogSource `json:"source"`
	Seq    uint64    `json:"seq" jsonschema:"minimum=1"`
	Lines  []LogLine `json:"lines" jsonschema:"minItems=1,maxItems=5000"`
}

// LogSource names what the lines belong to. ID is a task, deployment or workload id per Kind.
type LogSource struct {
	Kind LogSourceKind `json:"kind"`
	ID   string        `json:"id" jsonschema:"pattern=^(?:tsk|dpl|wl)_[0-7][0-9A-HJKMNP-TV-Z]{25}$"`
}

// LogLine is one line. Text is already masked for known secret values.
type LogLine struct {
	Time   time.Time `json:"time"`
	Stream LogStream `json:"stream"`
	Text   string    `json:"text" jsonschema:"maxLength=16384"`
	// Step groups build log lines into collapsible steps ("clone", "plan",
	// "install", "build", "push", …). Omitted for runtime logs.
	Step string `json:"step,omitzero" jsonschema:"maxLength=128"`
}

// Validate checks the batch.
func (b *LogBatch) Validate() error {
	var e errs
	b.check(&e, KindLogBatch)
	checkCount(&e, "chunks", len(b.Chunks), 1, 256)
	for i, c := range b.Chunks {
		p := idx("chunks", i)
		e.check(p+".source.kind", c.Source.Kind)
		switch c.Source.Kind {
		case LogSourceTask:
			e.check(p+".source.id", TaskID(c.Source.ID))
		case LogSourceDeployment:
			e.check(p+".source.id", DeploymentID(c.Source.ID))
		case LogSourceWorkload:
			e.check(p+".source.id", WorkloadID(c.Source.ID))
		}
		if c.Seq < 1 {
			e.addf(p+".seq", "must be >= 1")
		}
		checkCount(&e, p+".lines", len(c.Lines), 1, maxLogLines)
		for j, l := range c.Lines {
			lp := idx(p+".lines", j)
			if l.Time.IsZero() {
				e.addf(lp+".time", "is required")
			}
			e.check(lp+".stream", l.Stream)
			checkText(&e, lp+".text", l.Text, MaxLogLineLen)
			checkText(&e, lp+".step", l.Step, 128)
		}
	}
	return e.err()
}

var errNotSigned = errors.New("state: document is not signed")
