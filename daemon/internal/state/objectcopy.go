package state

import (
	"regexp"
	"strings"
	"unicode/utf8"
)

// Object storage (D144): Bucket services (WorkloadSpec.buckets) and the
// object_copy task that copies a bucket from an S3-compatible source, or the
// public files whose URLs an imported database holds, into a bucket on this
// server, and scans a database for such URLs.

// Limits of bucket specs and object copies.
const (
	MaxWorkloadBuckets    = 16
	MaxObjectPrefixes     = 16
	MaxObjectURLPrefixLen = 512
	MaxObjectFailures     = 8
	MaxObjectSampleKeys   = 5
	MaxURLColumns         = 256
	// DefaultMaxObjects is ObjectCopySpec.maxObjects when it is 0.
	DefaultMaxObjects = 1_000_000
	MaxObjectCount    = 10_000_000
	maxObjectKeyText  = 256
	maxObjectReason   = 256
	maxURLTableLen    = 128
	maxURLColumnLen   = 64
)

var (
	reObjectBucket = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$`)
	reS3Path       = regexp.MustCompile(`^(?:/[A-Za-z0-9._~-]+){1,8}$`)
	reURLPrefix    = regexp.MustCompile(`^https?://[a-z0-9.-]+(?::[0-9]{1,5})?/[^\x00-\x20"'\\\x7f]*$`)

	objectCopyModes   = []string{string(ObjectInspect), string(ObjectCopy), string(ObjectScan)}
	objectSourceKinds = []string{string(ObjectSourceS3), string(ObjectSourceURLs), string(ObjectSourceWorkload)}
	objectTargetKinds = []string{string(ObjectTargetWorkload), string(ObjectTargetS3)}
	urlScanEngines    = []DatabaseEngine{EnginePostgres, EngineMySQL, EngineMariaDB}
)

// ObjectBucket is a source or target bucket of an object copy. Looser than
// S3's DNS-style names (BucketName): Supabase buckets may hold capitals
// and underscores, so such buckets are always addressed path-style.
type ObjectBucket string

// ProtocolSchema implements SchemaDescriber.
func (ObjectBucket) ProtocolSchema() ScalarSchema { return strSchema(reObjectBucket, 0) }

// Validate checks the grammar.
func (v ObjectBucket) Validate() error { return checkPattern("bucket", string(v), reObjectBucket, 0) }

// DNSSafe reports whether the bucket may be addressed virtual-host style.
func (v ObjectBucket) DNSSafe() bool {
	// Dots break the TLS wildcard of virtual-host addresses.
	return reBucket.MatchString(string(v)) && !strings.Contains(string(v), ".")
}

// S3Path is the path an S3 API lives under on its endpoint ("/storage/v1/s3"),
// without a query.
type S3Path string

// ProtocolSchema implements SchemaDescriber.
func (S3Path) ProtocolSchema() ScalarSchema { return strSchema(reS3Path, 128) }

// Validate checks the grammar.
func (v S3Path) Validate() error { return checkPattern("s3 path", string(v), reS3Path, 128) }

// URLPrefix is the start of the public URLs an object copy looks for in a
// database ("https://abc.public.blob.vercel-storage.com/"). Plain http is
// only fetched from addresses LR_FIREWALL_ALLOW_PRIVATE allows.
type URLPrefix string

// ProtocolSchema implements SchemaDescriber.
func (URLPrefix) ProtocolSchema() ScalarSchema { return strSchema(reURLPrefix, MaxObjectURLPrefixLen) }

// Validate checks the grammar.
func (v URLPrefix) Validate() error {
	return checkPattern("url prefix", string(v), reURLPrefix, MaxObjectURLPrefixLen)
}

// ---- WorkloadSpec.buckets (feature bucketService) ----

// BucketsSpec makes launchroomd create the workload's S3 buckets through the
// S3 API on the container's own address once it runs (Bucket services,
// D144). The keys come from the workload's own sealed env and are only ever
// sent to that container. Buckets are never deleted, nor their objects.
type BucketsSpec struct {
	// Port is the S3 port inside the container (versitygw: 7070).
	Port Port `json:"port"`
	// AccessKeyEnv and SecretKeyEnv name the workload env variables holding
	// the S3 root keys (ROOT_ACCESS_KEY, ROOT_SECRET_KEY).
	AccessKeyEnv EnvName `json:"accessKeyEnv"`
	SecretKeyEnv EnvName `json:"secretKeyEnv"`
	Region       Region  `json:"region"`
	// Buckets are created when missing (1..16, unique names).
	Buckets []BucketSpec `json:"buckets" jsonschema:"minItems=1,maxItems=16"`
}

// BucketSpec is one bucket of a Bucket service.
type BucketSpec struct {
	Name BucketName `json:"name"`
	// Public allows anonymous GetObject (never listing, writing or
	// deleting) through a fixed bucket policy; false removes the policy.
	Public bool `json:"public,omitzero"`
}

func (b *BucketsSpec) validate(e *errs, p string) {
	e.check(p+".port", b.Port)
	e.check(p+".accessKeyEnv", b.AccessKeyEnv)
	e.check(p+".secretKeyEnv", b.SecretKeyEnv)
	if b.AccessKeyEnv != "" && b.AccessKeyEnv == b.SecretKeyEnv {
		e.addf(p+".secretKeyEnv", "must differ from accessKeyEnv")
	}
	e.check(p+".region", b.Region)
	checkCount(e, p+".buckets", len(b.Buckets), 1, MaxWorkloadBuckets)
	names := make([]BucketName, 0, len(b.Buckets))
	for i := range b.Buckets {
		e.check(idx(p+".buckets", i)+".name", b.Buckets[i].Name)
		names = append(names, b.Buckets[i].Name)
	}
	unique(e, p+".buckets.name", names)
}

// ---- Task object_copy (feature objectCopy) ----

// ObjectCopyMode says what an object_copy task does.
type ObjectCopyMode string

// Object copy modes.
const (
	// ObjectInspect lists the source (count, size, largest, sample keys)
	// and, with a target, counts what is there already. Nothing moves.
	ObjectInspect ObjectCopyMode = "inspect"
	// ObjectCopy copies the objects the target doesn't hold yet.
	ObjectCopy ObjectCopyMode = "copy"
	// ObjectScan counts, per text column of a database, the values that
	// start with each URL prefix. Read only.
	ObjectScan ObjectCopyMode = "scan"
)

// ProtocolSchema implements SchemaDescriber.
func (ObjectCopyMode) ProtocolSchema() ScalarSchema { return enumSchema(objectCopyModes) }

// Validate checks the value.
func (v ObjectCopyMode) Validate() error {
	return checkEnum("object copy mode", string(v), objectCopyModes)
}

// ObjectSourceKind is where copied objects come from.
type ObjectSourceKind string

// Object sources.
const (
	// ObjectSourceS3 is a bucket at an S3-compatible endpoint.
	ObjectSourceS3 ObjectSourceKind = "s3"
	// ObjectSourceURLs are the public URLs a database on this server holds.
	ObjectSourceURLs ObjectSourceKind = "urls"
	// ObjectSourceWorkload is a bucket of a workload in this server's
	// verified NodeState (a Bucket service on this server), read on its own
	// container address with keys from its own sealed env (D150, feature
	// objectCopyBackings).
	ObjectSourceWorkload ObjectSourceKind = "workload"
)

// ProtocolSchema implements SchemaDescriber.
func (ObjectSourceKind) ProtocolSchema() ScalarSchema { return enumSchema(objectSourceKinds) }

// Validate checks the value.
func (v ObjectSourceKind) Validate() error {
	return checkEnum("object source", string(v), objectSourceKinds)
}

// ObjectSource is the source of an object copy.
type ObjectSource struct {
	Kind ObjectSourceKind `json:"kind"`
	// Endpoint (kind s3): https://host[:port]; plain http only to addresses
	// LR_FIREWALL_ALLOW_PRIVATE allows.
	Endpoint S3Endpoint `json:"endpoint,omitzero"`
	// Path is the S3 API's path on the endpoint ("/storage/v1/s3").
	Path   S3Path       `json:"path,omitzero"`
	Region Region       `json:"region,omitzero"`
	Bucket ObjectBucket `json:"bucket,omitzero"`
	Prefix ObjectPrefix `json:"prefix,omitzero"`
	// PathStyle addresses the bucket in the path. It is always used when
	// Path is set or the bucket isn't DNS-safe.
	PathStyle bool `json:"pathStyle,omitzero"`
	// Credentials is a TaskEnv sealed to this server and task with
	// SOURCE_ACCESS_KEY_ID, SOURCE_SECRET_ACCESS_KEY and optionally
	// SOURCE_SESSION_TOKEN; nil: anonymous requests (a public bucket).
	Credentials *Sealed `json:"credentials,omitzero" jsonschema:"nullable"`
	// Database and Prefixes (kind urls): every distinct value of a text
	// column of Database that starts with one of Prefixes is downloaded
	// from its URL. The object key is the URL's path after the prefix,
	// percent-decoded, without query or fragment.
	Database *URLDatabase `json:"database,omitzero" jsonschema:"nullable"`
	Prefixes []URLPrefix  `json:"prefixes,omitzero" jsonschema:"nullable,maxItems=16"`
	// Workload, Port, AccessKeyEnv and SecretKeyEnv (kind workload): the
	// workload whose S3 API is read on Port of its container address (Path
	// optional), signed with the keys its own env holds under these names.
	Workload     WorkloadID `json:"workload,omitzero"`
	Port         Port       `json:"port,omitzero"`
	AccessKeyEnv EnvName    `json:"accessKeyEnv,omitzero"`
	SecretKeyEnv EnvName    `json:"secretKeyEnv,omitzero"`
}

func (s *ObjectSource) hasWorkloadFields() bool {
	return s.Workload != "" || s.Port != 0 || s.AccessKeyEnv != "" || s.SecretKeyEnv != ""
}

func (s *ObjectSource) validate(e *errs, p string) {
	e.check(p+".kind", s.Kind)
	switch s.Kind {
	case ObjectSourceS3:
		if s.Database != nil || len(s.Prefixes) > 0 || s.hasWorkloadFields() {
			e.addf(p, "an s3 source has no database, prefixes or workload")
		}
		e.check(p+".endpoint", s.Endpoint)
		if s.Path != "" {
			e.check(p+".path", s.Path)
		}
		if s.Region != "" {
			e.check(p+".region", s.Region)
		}
		e.check(p+".bucket", s.Bucket)
		if s.Prefix != "" {
			e.check(p+".prefix", s.Prefix)
		}
		if s.Credentials != nil {
			e.check(p+".credentials", *s.Credentials)
		}
	case ObjectSourceURLs:
		if s.Endpoint != "" || s.Path != "" || s.Region != "" || s.Bucket != "" || s.Prefix != "" || s.PathStyle || s.Credentials != nil || s.hasWorkloadFields() {
			e.addf(p, "a urls source has only database and prefixes")
		}
		if s.Database == nil {
			e.addf(p+".database", "is required for a urls source")
		} else {
			s.Database.validate(e, p+".database")
		}
		validatePrefixes(e, p+".prefixes", s.Prefixes)
	case ObjectSourceWorkload:
		if s.Endpoint != "" || s.PathStyle || s.Credentials != nil || s.Database != nil || len(s.Prefixes) > 0 {
			e.addf(p, "a workload source has no endpoint, pathStyle, credentials, database or prefixes")
		}
		e.check(p+".workload", s.Workload)
		e.check(p+".port", s.Port)
		if s.Path != "" {
			e.check(p+".path", s.Path)
		}
		e.check(p+".region", s.Region)
		e.check(p+".accessKeyEnv", s.AccessKeyEnv)
		e.check(p+".secretKeyEnv", s.SecretKeyEnv)
		if s.AccessKeyEnv != "" && s.AccessKeyEnv == s.SecretKeyEnv {
			e.addf(p+".secretKeyEnv", "must differ from accessKeyEnv")
		}
		e.check(p+".bucket", s.Bucket)
		if s.Prefix != "" {
			e.check(p+".prefix", s.Prefix)
		}
	}
}

func validatePrefixes(e *errs, p string, ps []URLPrefix) {
	checkCount(e, p, len(ps), 1, MaxObjectPrefixes)
	for i, x := range ps {
		e.check(idx(p, i), x)
	}
	unique(e, p, ps)
}

// URLDatabase is a database workload on this server whose text columns an
// object copy reads for URLs.
type URLDatabase struct {
	// Engine is postgres, mysql or mariadb.
	Engine   DatabaseEngine `json:"engine"`
	Workload WorkloadID     `json:"workload"`
	// Database is a logical database of the workload; empty: its own.
	Database DatabaseIdent `json:"database,omitzero"`
}

func (d *URLDatabase) validate(e *errs, p string) {
	e.check(p+".engine", d.Engine)
	if d.Engine.Validate() == nil && !scannableEngine(d.Engine) {
		e.addf(p+".engine", "url scans support postgres, mysql and mariadb")
	}
	e.check(p+".workload", d.Workload)
	if d.Database != "" {
		e.check(p+".database", d.Database)
		if reservedDatabase(d.Engine, string(d.Database)) {
			e.addf(p+".database", "is a system database of %s", d.Engine)
		}
	}
}

func scannableEngine(engine DatabaseEngine) bool {
	for _, ok := range urlScanEngines {
		if engine == ok {
			return true
		}
	}
	return false
}

// ObjectTargetKind is where copied objects go.
type ObjectTargetKind string

// Object targets.
const (
	// ObjectTargetWorkload (also the empty kind) is a workload's S3 API on
	// this server.
	ObjectTargetWorkload ObjectTargetKind = "workload"
	// ObjectTargetS3 is a bucket at an S3-compatible endpoint (an external
	// backing of a Bucket service, D150, feature objectCopyBackings).
	ObjectTargetS3 ObjectTargetKind = "s3"
)

// ProtocolSchema implements SchemaDescriber.
func (ObjectTargetKind) ProtocolSchema() ScalarSchema { return enumSchema(objectTargetKinds) }

// Validate checks the value.
func (v ObjectTargetKind) Validate() error {
	return checkEnum("object target", string(v), objectTargetKinds)
}

// ObjectTarget is the bucket an object copy writes into: an S3 API of a
// workload in this server's verified NodeState, reached on that container's
// own address with keys from that workload's own sealed env, or (kind s3)
// a bucket at an S3-compatible endpoint dialled through the remote file
// rules with keys sealed to this server and task.
type ObjectTarget struct {
	// Kind is workload (also when empty) or s3.
	Kind     ObjectTargetKind `json:"kind,omitzero"`
	Workload WorkloadID       `json:"workload,omitzero"`
	Port     Port             `json:"port,omitzero"`
	// Path is the S3 API's path on that port ("/s3" for Supabase's storage).
	Path         S3Path       `json:"path,omitzero"`
	Region       Region       `json:"region"`
	AccessKeyEnv EnvName      `json:"accessKeyEnv,omitzero"`
	SecretKeyEnv EnvName      `json:"secretKeyEnv,omitzero"`
	Bucket       ObjectBucket `json:"bucket"`
	Prefix       ObjectPrefix `json:"prefix,omitzero"`
	// CreateBucket creates the bucket when it is missing (workload only).
	CreateBucket bool `json:"createBucket,omitzero"`
	// Endpoint (kind s3): https://host[:port]; plain http only to addresses
	// LR_FIREWALL_ALLOW_PRIVATE allows.
	Endpoint S3Endpoint `json:"endpoint,omitzero"`
	// PathStyle (kind s3) addresses the bucket in the path; always used when
	// the bucket isn't DNS-safe or the host is an IP address.
	PathStyle bool `json:"pathStyle,omitzero"`
	// Credentials (kind s3) is a TaskEnv sealed to this server and task with
	// exactly TARGET_ACCESS_KEY_ID and TARGET_SECRET_ACCESS_KEY.
	Credentials *Sealed `json:"credentials,omitzero" jsonschema:"nullable"`
}

// IsS3 reports whether the target is a bucket at an S3 endpoint.
func (t *ObjectTarget) IsS3() bool { return t.Kind == ObjectTargetS3 }

func (t *ObjectTarget) validate(e *errs, p string) {
	if t.Kind != "" {
		e.check(p+".kind", t.Kind)
	}
	if t.IsS3() {
		if t.Workload != "" || t.Port != 0 || t.AccessKeyEnv != "" || t.SecretKeyEnv != "" || t.Path != "" {
			e.addf(p, "an s3 target has no workload, port, key env names or path")
		}
		if t.CreateBucket {
			e.addf(p+".createBucket", "an s3 target's bucket must exist")
		}
		e.check(p+".endpoint", t.Endpoint)
		e.check(p+".region", t.Region)
		e.check(p+".bucket", t.Bucket)
		if t.Prefix != "" {
			e.check(p+".prefix", t.Prefix)
		}
		if t.Credentials == nil {
			e.addf(p+".credentials", "is required for an s3 target")
		} else {
			e.check(p+".credentials", *t.Credentials)
		}
		return
	}
	if t.Endpoint != "" || t.PathStyle || t.Credentials != nil {
		e.addf(p, "a workload target has no endpoint, pathStyle or credentials")
	}
	e.check(p+".workload", t.Workload)
	e.check(p+".port", t.Port)
	if t.Path != "" {
		e.check(p+".path", t.Path)
	}
	e.check(p+".region", t.Region)
	e.check(p+".accessKeyEnv", t.AccessKeyEnv)
	e.check(p+".secretKeyEnv", t.SecretKeyEnv)
	if t.AccessKeyEnv != "" && t.AccessKeyEnv == t.SecretKeyEnv {
		e.addf(p+".secretKeyEnv", "must differ from accessKeyEnv")
	}
	e.check(p+".bucket", t.Bucket)
	if t.Prefix != "" {
		e.check(p+".prefix", t.Prefix)
	}
}

// URLScanSpec is what a scan reads: a database and the URL prefixes.
type URLScanSpec struct {
	Database URLDatabase `json:"database"`
	Prefixes []URLPrefix `json:"prefixes" jsonschema:"minItems=1,maxItems=16"`
}

// ObjectCopySpec copies objects into a bucket on this server, or scans a
// database for URLs (D144). Copies never delete anything at the source or
// the target; an object the target already holds with the source's size
// and ETag is skipped, so a second run continues where one stopped.
type ObjectCopySpec struct {
	Mode   ObjectCopyMode `json:"mode"`
	Source *ObjectSource  `json:"source,omitzero" jsonschema:"nullable"`
	Target *ObjectTarget  `json:"target,omitzero" jsonschema:"nullable"`
	Scan   *URLScanSpec   `json:"scan,omitzero" jsonschema:"nullable"`
	// MaxBytes caps the source's total size (inspect, copy): an inspection
	// reports overLimit, a copy fails before anything moves.
	MaxBytes int64 `json:"maxBytes,omitzero" jsonschema:"minimum=1,maximum=1099511627776"`
	// MaxObjects caps the number of objects (default 1,000,000).
	MaxObjects int64 `json:"maxObjects,omitzero" jsonschema:"minimum=1,maximum=10000000"`
}

// TaskType implements TaskSpec.
func (*ObjectCopySpec) TaskType() TaskType { return TaskObjectCopy }

// ObjectLimit is MaxObjects or its default.
func (s *ObjectCopySpec) ObjectLimit() int64 {
	if s.MaxObjects > 0 {
		return s.MaxObjects
	}
	return DefaultMaxObjects
}

// Validate implements TaskSpec.
func (s *ObjectCopySpec) Validate() error {
	var e errs
	e.check("mode", s.Mode)
	if s.MaxBytes < 0 || s.MaxBytes > MaxTransferBytes {
		e.addf("maxBytes", "must be between 1 byte and 1 TiB")
	}
	if s.MaxObjects < 0 || s.MaxObjects > MaxObjectCount {
		e.addf("maxObjects", "must be between 1 and 10000000")
	}
	switch s.Mode {
	case ObjectInspect, ObjectCopy:
		if s.Scan != nil {
			e.addf("scan", "is only valid for scans")
		}
		if s.Source == nil {
			e.addf("source", "is required")
		} else {
			s.Source.validate(&e, "source")
		}
		if s.Target != nil {
			s.Target.validate(&e, "target")
		} else if s.Mode == ObjectCopy {
			e.addf("target", "is required to copy")
		}
		if s.MaxBytes == 0 {
			e.addf("maxBytes", "is required")
		}
	case ObjectScan:
		if s.Source != nil || s.Target != nil || s.MaxBytes != 0 || s.MaxObjects != 0 {
			e.addf("mode", "a scan takes only scan")
		}
		if s.Scan == nil {
			e.addf("scan", "is required for a scan")
		} else {
			s.Scan.Database.validate(&e, "scan.database")
			validatePrefixes(&e, "scan.prefixes", s.Scan.Prefixes)
		}
	}
	return e.err()
}

// ObjectCopyResult is the outcome of an object_copy task.
type ObjectCopyResult struct {
	Mode ObjectCopyMode `json:"mode"`
	// Objects are the source's objects (s3) or the distinct URLs found (urls).
	Objects int64 `json:"objects,omitzero" jsonschema:"minimum=0"`
	// Bytes is the source's total (s3) or what was downloaded (urls).
	Bytes   int64 `json:"bytes,omitzero" jsonschema:"minimum=0"`
	Largest int64 `json:"largest,omitzero" jsonschema:"minimum=0"`
	// OverLimit: the source is above maxBytes or maxObjects (inspect).
	OverLimit bool `json:"overLimit,omitzero"`
	// SampleKeys are up to 5 keys of the source (inspect).
	SampleKeys []string `json:"sampleKeys,omitzero" jsonschema:"nullable,maxItems=5"`
	// Present are the objects the target held already with the same size
	// and ETag (skipped by a copy).
	Present     int64 `json:"present,omitzero" jsonschema:"minimum=0"`
	Copied      int64 `json:"copied,omitzero" jsonschema:"minimum=0"`
	CopiedBytes int64 `json:"copiedBytes,omitzero" jsonschema:"minimum=0"`
	// Failed are URLs that answered 403, 404 or 410 (urls; not fatal).
	Failed   int64           `json:"failed,omitzero" jsonschema:"minimum=0"`
	Failures []ObjectFailure `json:"failures,omitzero" jsonschema:"nullable,maxItems=8"`
	// Columns (scan) are the columns holding values with a prefix, most rows first.
	Columns        []URLColumn `json:"columns,omitzero" jsonschema:"nullable,maxItems=256"`
	ColumnsScanned int64       `json:"columnsScanned,omitzero" jsonschema:"minimum=0"`
	// ColumnsSkipped are beyond the 2,000 column cap or timed out.
	ColumnsSkipped int64 `json:"columnsSkipped,omitzero" jsonschema:"minimum=0"`
	DurationMs     int64 `json:"durationMs" jsonschema:"minimum=0"`
}

// ObjectFailure is one object that couldn't be copied.
type ObjectFailure struct {
	Key    string `json:"key" jsonschema:"maxLength=256"`
	Reason string `json:"reason" jsonschema:"maxLength=256"`
}

// URLColumn is a column whose values start with one of the prefixes.
type URLColumn struct {
	// Table is "schema.table" (Postgres) or "table" (MySQL).
	Table  string `json:"table" jsonschema:"maxLength=128"`
	Column string `json:"column" jsonschema:"maxLength=64"`
	// Prefix is the index into the scan's prefixes.
	Prefix int `json:"prefix" jsonschema:"minimum=0,maximum=15"`
	// Rows start with the prefix (counted up to 100,000 per column).
	Rows   int64 `json:"rows" jsonschema:"minimum=0"`
	Capped bool  `json:"capped,omitzero"`
}

func (r *ObjectCopyResult) validate(e *errs) {
	p := "objectCopy"
	e.check(p+".mode", r.Mode)
	if r.Objects < 0 || r.Bytes < 0 || r.Largest < 0 || r.Present < 0 || r.Copied < 0 || r.CopiedBytes < 0 || r.Failed < 0 ||
		r.ColumnsScanned < 0 || r.ColumnsSkipped < 0 || r.DurationMs < 0 {
		e.addf(p, "counts, sizes and durations must be >= 0")
	}
	checkCount(e, p+".sampleKeys", len(r.SampleKeys), 0, MaxObjectSampleKeys)
	for i, k := range r.SampleKeys {
		checkLine(e, idx(p+".sampleKeys", i), k, maxObjectKeyText)
	}
	checkCount(e, p+".failures", len(r.Failures), 0, MaxObjectFailures)
	for i, f := range r.Failures {
		fp := idx(p+".failures", i)
		checkLine(e, fp+".key", f.Key, maxObjectKeyText)
		checkLine(e, fp+".reason", f.Reason, maxObjectReason)
	}
	checkCount(e, p+".columns", len(r.Columns), 0, MaxURLColumns)
	for i, c := range r.Columns {
		cp := idx(p+".columns", i)
		checkLine(e, cp+".table", c.Table, maxURLTableLen)
		checkLine(e, cp+".column", c.Column, maxURLColumnLen)
		if c.Prefix < 0 || c.Prefix >= MaxObjectPrefixes {
			e.addf(cp+".prefix", "must be between 0 and 15")
		}
		if c.Rows < 0 {
			e.addf(cp+".rows", "must be >= 0")
		}
	}
}

// checkLine requires one non-empty line of valid UTF-8 of at most maxLen bytes.
func checkLine(e *errs, p, s string, maxLen int) {
	checkText(e, p, s, maxLen)
	if !utf8.ValidString(s) || strings.TrimSpace(s) == "" || !reTransferWarnings.MatchString(s) {
		e.addf(p, "must be one non-empty line")
	}
}

// TaskObjectCopy copies objects into a bucket on this server or scans a
// database for URLs (D144; daemon feature "objectCopy").
const TaskObjectCopy TaskType = "object_copy"

// FeatureObjectCopy announces the object_copy task and
// TaskResults.objectCopy; announced together with dataTransfer (the local
// LR_DATA_TRANSFERS switch).
const FeatureObjectCopy DaemonFeature = "objectCopy"

// FeatureObjectCopyBackings announces the object_copy source kind
// "workload" and target kind "s3" (moving a Bucket service between this
// server and an external provider, D150); announced with objectCopy.
const FeatureObjectCopyBackings DaemonFeature = "objectCopyBackings"

// FeatureBucketService announces WorkloadSpec.buckets and the workload
// issue "bucket_setup" (Bucket services, D144).
const FeatureBucketService DaemonFeature = "bucketService"

// IssueBucketSetup means launchroomd couldn't create a Bucket service's buckets
// or set their access (it keeps retrying; cleared once it succeeds).
const IssueBucketSetup WorkloadIssueKind = "bucket_setup"
