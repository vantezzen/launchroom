package state

import (
	"regexp"
	"strings"
)

// Data import and export (D55, docs/14 §12): moving a database dump or a
// volume archive into a managed service, and handing a decrypted dump or
// volume tarball out of one. Files travel through the dashboard in chunks
// over the signed channel: launchroomd fetches an uploaded file chunk by
// chunk (GET /daemon/v1/transfers/{id}/chunks/{n}, signed responses) and
// uploads an export the same way (PUT …/chunks/{n}, signed requests).

// Limits of transfers and their results.
const (
	// MinTransferChunk and MaxTransferChunk bound TransferRef.chunkBytes.
	MinTransferChunk = 1 << 20
	MaxTransferChunk = 32 << 20
	// MaxTransferBytes bounds one transferred file (1 TiB).
	MaxTransferBytes = 1 << 40
	// MaxImportWarnings bounds DataImportResult.warnings.
	MaxImportWarnings  = 8
	maxWarningLen      = 256
	maxVersionLen      = 64
	maxStripComponents = 8
	maxOwnerID         = 1<<31 - 1
)

var (
	reTransferID       = idRegexp("dtr")
	dataImportModes    = []string{string(ImportInspect), string(ImportRun)}
	importSourceKinds  = []string{string(SourceFile), string(SourceURL), string(SourceRemoteFile), string(SourceSameHost), string(SourceWorkload)}
	dataFormats        = []string{string(FormatPostgresCustom), string(FormatPostgresSQL), string(FormatMySQLSQL), string(FormatMongoArchive), string(FormatClickHouseBackup), string(FormatRedisRDB), string(FormatMeilisearchDump), string(FormatTar), string(FormatZip)}
	importableEngines  = []DatabaseEngine{EnginePostgres, EngineMySQL, EngineMariaDB, EngineMongoDB, EngineRedis, EngineValkey, EngineMeilisearch}
	reTransferWarnings = regexp.MustCompile(`^[^\x00-\x1f\x7f]*$`)
)

// TransferID is a data transfer's public id ("dtr_<ULID>").
type TransferID string

// ProtocolSchema implements SchemaDescriber.
func (TransferID) ProtocolSchema() ScalarSchema { return strSchema(reTransferID, 0) }

// Validate checks the grammar.
func (v TransferID) Validate() error { return checkPattern("transfer id", string(v), reTransferID, 0) }

// DataImportMode says whether an import task only looks or imports.
type DataImportMode string

// Import modes.
const (
	// ImportInspect reports the target (empty or not, version, size, the
	// volume's root owner) and, for a connection URL, checks the source can
	// be reached. It changes nothing.
	ImportInspect DataImportMode = "inspect"
	// ImportRun imports.
	ImportRun DataImportMode = "import"
)

// ProtocolSchema implements SchemaDescriber.
func (DataImportMode) ProtocolSchema() ScalarSchema { return enumSchema(dataImportModes) }

// Validate checks the value.
func (v DataImportMode) Validate() error { return checkEnum("import mode", string(v), dataImportModes) }

// ImportSourceKind is where imported data comes from.
type ImportSourceKind string

// Import sources.
const (
	// SourceFile is an uploaded file the dashboard holds (TransferRef).
	SourceFile ImportSourceKind = "file"
	// SourceURL is a database connection URL launchroomd dumps from directly.
	SourceURL ImportSourceKind = "url"
	// SourceRemoteFile is a dump file at an https URL launchroomd downloads
	// itself (a presigned object storage link, a backup download link).
	SourceRemoteFile ImportSourceKind = "remote_file"
)

// ProtocolSchema implements SchemaDescriber.
func (ImportSourceKind) ProtocolSchema() ScalarSchema { return enumSchema(importSourceKinds) }

// Validate checks the value.
func (v ImportSourceKind) Validate() error {
	return checkEnum("import source", string(v), importSourceKinds)
}

// DataFormat names the format of an imported or exported file.
type DataFormat string

// Data formats. Whether a file is gzip-compressed as a whole is separate
// (DataImportResult.compressed, DataExportResult.compressed).
const (
	// FormatPostgresCustom is pg_dump --format=custom (-Fc).
	FormatPostgresCustom DataFormat = "postgres_custom"
	// FormatPostgresSQL is a plain SQL dump made by pg_dump.
	FormatPostgresSQL DataFormat = "postgres_sql"
	// FormatMySQLSQL is a mysqldump / mariadb-dump SQL file.
	FormatMySQLSQL DataFormat = "mysql_sql"
	// FormatMongoArchive is mongodump --archive (collections optionally --gzip).
	FormatMongoArchive DataFormat = "mongodb_archive"
	// FormatClickHouseBackup is ClickHouse's native BACKUP as a zip (export only).
	FormatClickHouseBackup DataFormat = "clickhouse_backup"
	// FormatRedisRDB is a Redis/Valkey RDB file (exports; imports into redis
	// and valkey with the redisImports feature).
	FormatRedisRDB DataFormat = "redis_rdb"
	// FormatMeilisearchDump is a Meilisearch dump (a gzipped tar with
	// metadata.json; D161), as POST /dumps writes it and --import-dump reads it.
	FormatMeilisearchDump DataFormat = "meilisearch_dump"
	// FormatTar is a tar archive (volumes).
	FormatTar DataFormat = "tar"
	// FormatZip is a zip archive (volume imports).
	FormatZip DataFormat = "zip"
)

// ProtocolSchema implements SchemaDescriber.
func (DataFormat) ProtocolSchema() ScalarSchema { return enumSchema(dataFormats) }

// Validate checks the value.
func (v DataFormat) Validate() error { return checkEnum("data format", string(v), dataFormats) }

// TransferRef is an uploaded file launchroomd fetches from the dashboard in
// chunks of ChunkBytes (the last one shorter). SHA256 is the file's digest
// as the uploader computed it: SHA-256 over the concatenated raw SHA-256
// digests of the chunks in order (so a browser can compute it chunk by
// chunk). launchroomd verifies it before it touches anything.
type TransferRef struct {
	ID         TransferID `json:"id"`
	SizeBytes  int64      `json:"sizeBytes" jsonschema:"minimum=1,maximum=1099511627776"`
	ChunkBytes int64      `json:"chunkBytes" jsonschema:"minimum=1048576,maximum=33554432"`
	Chunks     int        `json:"chunks" jsonschema:"minimum=1"`
	SHA256     SHA256Hex  `json:"sha256"`
}

func (t *TransferRef) validate(e *errs, p string) {
	e.check(p+".id", t.ID)
	if t.SizeBytes < 1 || t.SizeBytes > MaxTransferBytes {
		e.addf(p+".sizeBytes", "must be between 1 byte and 1 TiB")
	}
	if t.ChunkBytes < MinTransferChunk || t.ChunkBytes > MaxTransferChunk {
		e.addf(p+".chunkBytes", "must be between 1 MiB and 32 MiB")
	} else if t.SizeBytes >= 1 && int64(t.Chunks) != (t.SizeBytes+t.ChunkBytes-1)/t.ChunkBytes {
		e.addf(p+".chunks", "must be sizeBytes / chunkBytes rounded up")
	}
	e.check(p+".sha256", t.SHA256)
}

// TransferTarget is where launchroomd uploads an export: chunks of
// ChunkBytes (the last one shorter) to PUT /daemon/v1/transfers/{id}/chunks/{n}.
type TransferTarget struct {
	ID         TransferID `json:"id"`
	ChunkBytes int64      `json:"chunkBytes" jsonschema:"minimum=1048576,maximum=33554432"`
	// Stream (volume_export of a volume only): the dashboard passes the
	// chunks on to a volume_import on another server and keeps only a window
	// of them. The archive is then an uncompressed tar, and no container may
	// use the volume.
	Stream bool `json:"stream,omitzero" lr:"feature=streamTransfer"`
}

func (t *TransferTarget) validate(e *errs, p string) {
	e.check(p+".id", t.ID)
	if t.ChunkBytes < MinTransferChunk || t.ChunkBytes > MaxTransferChunk {
		e.addf(p+".chunkBytes", "must be between 1 MiB and 32 MiB")
	}
}

// FileOwner is a numeric owner for imported files.
type FileOwner struct {
	UID int `json:"uid" jsonschema:"minimum=0,maximum=2147483647"`
	GID int `json:"gid" jsonschema:"minimum=0,maximum=2147483647"`
}

func (o *FileOwner) validate(e *errs, p string) {
	if o.UID < 0 || o.UID > maxOwnerID || o.GID < 0 || o.GID > maxOwnerID {
		e.addf(p, "uid and gid must be between 0 and 2147483647")
	}
}

// DbImportSource is where a database import reads from: File (kind file),
// URL (kind url), URL and MaxBytes (kind remote_file), URL and SameHost
// (kind same_host: the URL's user, password and database, never its
// address), or Workload (kind workload: another database workload of this
// server, D148).
type DbImportSource struct {
	Kind ImportSourceKind `json:"kind"`
	File *TransferRef     `json:"file,omitzero" jsonschema:"nullable"`
	// URL is a sealed TaskEnv bound to this server and task holding exactly
	// SOURCE_URL: a connection URL (postgres://, postgresql://, mysql://,
	// mariadb://, mongodb://, mongodb+srv://, redis://, rediss://) for kind url, the dump file's
	// https:// URL for kind remote_file. It is used once and never logged.
	URL *Sealed `json:"url,omitzero" jsonschema:"nullable"`
	// MaxBytes caps a remote file's size (kind remote_file only): a larger
	// Content-Length is refused before the download, a longer body stops it.
	MaxBytes int64 `json:"maxBytes,omitzero" jsonschema:"minimum=1,maximum=1099511627776" lr:"feature=projectImports"`
	// SameHost is the foreign database container of a same_host source
	// (D142); SOURCE_URL then holds its login, and its host and port are
	// replaced by the import relay's.
	SameHost *SameHostSource `json:"sameHost,omitzero" jsonschema:"nullable" lr:"feature=importRelay"`
	// Workload is the database workload a workload source copies (D148):
	// one of this server's verified NodeState on the target's environment
	// network, read with its own credentials from its sealed env.
	Workload WorkloadID `json:"workload,omitzero" lr:"feature=dbUpgrade"`
}

func (s *DbImportSource) validate(e *errs, p string) {
	e.check(p+".kind", s.Kind)
	switch s.Kind {
	case SourceFile:
		if s.File == nil || s.URL != nil || s.MaxBytes != 0 || s.SameHost != nil || s.Workload != "" {
			e.addf(p, "a file source has exactly file")
		} else {
			s.File.validate(e, p+".file")
		}
	case SourceURL:
		if s.URL == nil || s.File != nil || s.MaxBytes != 0 || s.SameHost != nil || s.Workload != "" {
			e.addf(p, "a url source has exactly url")
		} else {
			e.check(p+".url", *s.URL)
		}
	case SourceRemoteFile:
		if s.URL == nil || s.File != nil || s.SameHost != nil || s.Workload != "" {
			e.addf(p, "a remote_file source has exactly url and maxBytes")
		} else {
			e.check(p+".url", *s.URL)
		}
		if s.MaxBytes < 1 || s.MaxBytes > MaxTransferBytes {
			e.addf(p+".maxBytes", "must be between 1 byte and 1 TiB")
		}
	case SourceSameHost:
		if s.URL == nil || s.SameHost == nil || s.File != nil || s.MaxBytes != 0 || s.Workload != "" {
			e.addf(p, "a same_host source has exactly url and sameHost")
		} else {
			e.check(p+".url", *s.URL)
			s.SameHost.validate(e, p+".sameHost")
		}
	case SourceWorkload:
		if s.Workload == "" || s.URL != nil || s.File != nil || s.MaxBytes != 0 || s.SameHost != nil {
			e.addf(p, "a workload source has exactly workload")
		} else {
			e.check(p+".workload", s.Workload)
		}
	}
}

// DbImportSpec imports a dump into a managed database (docs/14 §12). The
// target is a database workload in this server's verified NodeState; the
// restore runs in a throwaway container of that workload's own image on its
// environment network (cap-drop ALL, the given limits, removed afterwards).
// The credentials of the target come from the workload's sealed env.
type DbImportSpec struct {
	Mode DataImportMode `json:"mode"`
	// Engine is the target's engine: postgres, mysql, mariadb or mongodb;
	// redis and valkey for servers that announced redisImports (an RDB is
	// restored key by key into the running database, docs/14 §12.3).
	Engine   DatabaseEngine `json:"engine"`
	Workload WorkloadID     `json:"workload"`
	// Source is required to import; an inspection may carry a url source
	// (checks it can be reached) or a remote_file source (checks it can be
	// read and recognised from its first bytes), never a file.
	Source *DbImportSource `json:"source,omitzero" jsonschema:"nullable"`
	// TargetDatabase is the logical database of the workload to import into
	// (several source databases into one service, D134); empty: the
	// workload's own database. It is created when missing, owned by the
	// workload's user. MySQL/MariaDB need the workload's root password for it.
	TargetDatabase DatabaseIdent `json:"targetDatabase,omitzero" lr:"feature=projectImports"`
	// Replace drops and recreates the target database before importing.
	// Without it, a database that is not empty refuses the import.
	Replace bool `json:"replace,omitzero"`
	// Profile restores a platform's whole database the way that platform
	// documents it instead of one dump (D134): supabase reads roles, schema
	// and data of a Supabase project from a url source into the Supabase
	// template's Postgres (docs/14 §12.3). Postgres only, no targetDatabase.
	Profile DbImportProfile `json:"profile,omitzero" lr:"feature=supabaseImports"`
	// Parallel copies a large Postgres source with several jobs (D145): a
	// url or same_host source is dumped in the directory format into a
	// staging volume (pg_dump -Fd -j) and restored from there
	// (pg_restore -j). launchroomd picks the job count from its CPUs and
	// falls back to one stream when fewer than two jobs fit or the dump
	// can't run in parallel. Imports only; no profile.
	Parallel bool `json:"parallel,omitzero" lr:"feature=finalCopy"`
	// Resources cap the throwaway container.
	Resources Resources `json:"resources"`
}

// DbImportProfile names a platform-specific restore of db_import.
type DbImportProfile string

// Import profiles.
const (
	// ProfileSupabase restores a Supabase project (roles, schema without the
	// schemas the Supabase image creates itself, auth and storage data) into
	// a supabase/postgres workload, keeping owners, grants and RLS policies.
	ProfileSupabase DbImportProfile = "supabase"
)

var dbImportProfiles = []string{string(ProfileSupabase)}

// ProtocolSchema implements SchemaDescriber.
func (DbImportProfile) ProtocolSchema() ScalarSchema { return enumSchema(dbImportProfiles) }

// Validate checks the value.
func (v DbImportProfile) Validate() error {
	return checkEnum("import profile", string(v), dbImportProfiles)
}

// TaskType implements TaskSpec.
func (*DbImportSpec) TaskType() TaskType { return TaskDbImport }

// Validate implements TaskSpec.
func (s *DbImportSpec) Validate() error {
	var e errs
	e.check("mode", s.Mode)
	e.check("engine", s.Engine)
	if s.Engine.Validate() == nil && !importableEngine(s.Engine) {
		e.addf("engine", "imports support postgres, mysql, mariadb, mongodb, redis, valkey and meilisearch")
	}
	keyValue := s.Engine == EngineRedis || s.Engine == EngineValkey || s.Engine == EngineMeilisearch
	if s.Engine == EngineMeilisearch && s.Source != nil && (s.Source.Kind == SourceURL || s.Source.Kind == SourceSameHost) {
		// A dump loads only at start (D161): files and workloads, no live source.
		e.addf("source", "meilisearch imports take a dump file or a workload")
	}
	e.check("workload", s.Workload)
	if s.Source != nil {
		s.Source.validate(&e, "source")
	}
	if s.TargetDatabase != "" && keyValue {
		e.addf("targetDatabase", "%s has no named databases", s.Engine)
	} else if s.TargetDatabase != "" {
		e.check("targetDatabase", s.TargetDatabase)
		if reservedDatabase(s.Engine, string(s.TargetDatabase)) {
			e.addf("targetDatabase", "is a system database of %s", s.Engine)
		}
	}
	switch s.Mode {
	case ImportInspect:
		if s.Replace {
			e.addf("replace", "is only valid for imports")
		}
		if s.Source != nil && s.Source.Kind == SourceFile {
			e.addf("source", "inspections check url sources only")
		}
	case ImportRun:
		if s.Source == nil {
			e.addf("source", "is required to import")
		}
	}
	if s.Profile != "" {
		s.validateProfile(&e)
	}
	if s.Parallel {
		s.validateParallel(&e)
	}
	if s.Source != nil && s.Source.Kind == SourceWorkload {
		s.validateWorkloadSource(&e)
	}
	s.Resources.validate(&e, "resources")
	return e.err()
}

// validateProfile: a profile restores a whole Postgres database from a
// connection URL (or inspects it), never a file or another logical database.
func (s *DbImportSpec) validateProfile(e *errs) {
	e.check("profile", s.Profile)
	if s.Engine != EnginePostgres {
		e.addf("profile", "%s restores need the postgres engine", s.Profile)
	}
	if s.TargetDatabase != "" {
		e.addf("targetDatabase", "isn't valid with a profile")
	}
	if s.Source != nil && s.Source.Kind != SourceURL {
		e.addf("source", "a %s restore reads a url source only", s.Profile)
	}
}

// validateParallel: a parallel copy reads a Postgres database by URL or
// through the import relay into a plain target, never a file or a profile.
func (s *DbImportSpec) validateParallel(e *errs) {
	switch {
	case s.Mode != ImportRun:
		e.addf("parallel", "is only valid for imports")
	case s.Engine != EnginePostgres:
		e.addf("parallel", "parallel copies need the postgres engine")
	case s.Profile != "":
		e.addf("parallel", "isn't valid with a profile")
	case s.Source != nil && s.Source.Kind != SourceURL && s.Source.Kind != SourceSameHost && s.Source.Kind != SourceWorkload:
		e.addf("parallel", "a parallel copy reads a url, same_host or workload source only")
	}
}

// systemDatabases are the databases an import may never write into.
var systemDatabases = map[DatabaseEngine][]string{
	EnginePostgres: {"template0", "template1"},
	EngineMySQL:    {"mysql", "information_schema", "performance_schema", "sys"},
	EngineMariaDB:  {"mysql", "information_schema", "performance_schema", "sys"},
	EngineMongoDB:  {"admin", "config", "local"},
}

func reservedDatabase(engine DatabaseEngine, name string) bool {
	for _, r := range systemDatabases[engine] {
		if strings.EqualFold(name, r) {
			return true
		}
	}
	return false
}

func importableEngine(engine DatabaseEngine) bool {
	for _, ok := range importableEngines {
		if engine == ok {
			return true
		}
	}
	return false
}

// VolumeImportSpec extracts an uploaded .tar, .tar.gz or .zip into a
// service volume through a never-started volume helper (docs/14 §12). The
// dashboard holds the service while it runs. Path traversal, absolute names,
// links leaving the archive and device nodes refuse the import.
type VolumeImportSpec struct {
	Mode   DataImportMode `json:"mode"`
	Volume VolumeID       `json:"volume"`
	// File is the uploaded archive; an import has exactly one of File,
	// ForeignVolume and Stream.
	File *TransferRef `json:"file,omitzero" jsonschema:"nullable"`
	// ForeignVolume is a volume another platform created on this server
	// (D142): launchroomd copies it read-only through a never-started,
	// networkless helper while every container using it is stopped, and
	// refuses a volume with driver options, a non-local driver, or one of
	// launchroom's or the install's own.
	ForeignVolume ForeignObjectName `json:"foreignVolume,omitzero" lr:"feature=foreignVolumeCopy"`
	// Stream is a volume_export on another server that is read while it
	// runs. It needs Replace.
	Stream *TransferStreamRef `json:"stream,omitzero" jsonschema:"nullable" lr:"feature=streamTransfer"`
	// Replace empties the volume first; without it the files are merged in
	// (existing files with the same name are overwritten).
	Replace bool `json:"replace,omitzero"`
	// StripComponents drops this many leading path components (like tar
	// --strip-components); entries with fewer are skipped.
	StripComponents int `json:"stripComponents,omitzero" jsonschema:"minimum=0,maximum=8"`
	// Owner sets every extracted entry's owner (nil: keep the archive's
	// numeric owners; zip entries, which carry none, get the volume root's).
	Owner *FileOwner `json:"owner,omitzero" jsonschema:"nullable"`
}

// TaskType implements TaskSpec.
func (*VolumeImportSpec) TaskType() TaskType { return TaskVolumeImport }

// Validate implements TaskSpec.
func (s *VolumeImportSpec) Validate() error {
	var e errs
	e.check("mode", s.Mode)
	e.check("volume", s.Volume)
	if s.StripComponents < 0 || s.StripComponents > maxStripComponents {
		e.addf("stripComponents", "must be between 0 and 8")
	}
	if s.Owner != nil {
		s.Owner.validate(&e, "owner")
	}
	switch s.Mode {
	case ImportInspect:
		if s.File != nil || s.ForeignVolume != "" || s.Stream != nil || s.Replace || s.StripComponents != 0 || s.Owner != nil {
			e.addf("mode", "inspections take only the volume")
		}
	case ImportRun:
		sources := 0
		for _, set := range []bool{s.File != nil, s.ForeignVolume != "", s.Stream != nil} {
			if set {
				sources++
			}
		}
		switch {
		case sources != 1:
			e.addf("file", "an import has exactly one of file, foreignVolume and stream")
		case s.File != nil:
			s.File.validate(&e, "file")
		case s.Stream != nil:
			s.Stream.validate(&e, "stream")
			if !s.Replace {
				e.addf("replace", "is required with a stream")
			}
			if s.StripComponents != 0 || s.Owner != nil {
				e.addf("stream", "a stream is copied as it is")
			}
		default:
			e.check("foreignVolume", s.ForeignVolume)
			if s.StripComponents != 0 {
				e.addf("stripComponents", "a foreign volume is copied as it is")
			}
		}
	}
	return e.err()
}

// DbExportSpec writes a database's data in the engine's native format to
// the dashboard (Transfer): either a fresh dump of the running database
// (Workload, the same argv as backups) or a stored backup (Snapshot +
// Destination, decrypted by restic). MySQL/MariaDB SQL is gzip-compressed on
// the way; the other formats are compressed already.
type DbExportSpec struct {
	Engine DatabaseEngine `json:"engine"`
	// Workload: dump the running database (live).
	Workload WorkloadID `json:"workload,omitzero"`
	// Snapshot and Destination: a stored backup of this engine.
	Snapshot    SnapshotID         `json:"snapshot,omitzero"`
	Destination *BackupDestination `json:"destination,omitzero" jsonschema:"nullable"`
	Transfer    TransferTarget     `json:"transfer"`
}

// TaskType implements TaskSpec.
func (*DbExportSpec) TaskType() TaskType { return TaskDbExport }

// Validate implements TaskSpec.
func (s *DbExportSpec) Validate() error {
	var e errs
	e.check("engine", s.Engine)
	validateExportSource(&e, s.Workload != "", s.Snapshot, s.Destination)
	if s.Workload != "" {
		e.check("workload", s.Workload)
	}
	s.Transfer.validate(&e, "transfer")
	if s.Transfer.Stream {
		e.addf("transfer.stream", "is only valid for volume exports")
	}
	return e.err()
}

// VolumeExportSpec writes a volume's files as a .tar.gz (names relative to
// the volume, numeric owners and modes kept) to the dashboard: either the
// live volume (Volume, read through a never-started helper; Consistency
// pause freezes its users while it is read) or a stored volume backup
// (Snapshot + Destination).
type VolumeExportSpec struct {
	Volume      VolumeID           `json:"volume,omitzero"`
	Consistency VolumeConsistency  `json:"consistency,omitzero"`
	Snapshot    SnapshotID         `json:"snapshot,omitzero"`
	Destination *BackupDestination `json:"destination,omitzero" jsonschema:"nullable"`
	Transfer    TransferTarget     `json:"transfer"`
}

// TaskType implements TaskSpec.
func (*VolumeExportSpec) TaskType() TaskType { return TaskVolumeExport }

// Validate implements TaskSpec.
func (s *VolumeExportSpec) Validate() error {
	var e errs
	validateExportSource(&e, s.Volume != "", s.Snapshot, s.Destination)
	if s.Volume != "" {
		e.check("volume", s.Volume)
	}
	if s.Consistency != "" {
		e.check("consistency", s.Consistency)
		if s.Snapshot != "" {
			e.addf("consistency", "is only valid for live volumes")
		}
	}
	s.Transfer.validate(&e, "transfer")
	if s.Transfer.Stream && (s.Volume == "" || s.Consistency == ConsistencyPause) {
		e.addf("transfer.stream", "needs a volume nothing uses, not a snapshot or a paused service")
	}
	return e.err()
}

// validateExportSource requires exactly one of a live source and a
// snapshot (with its destination).
func validateExportSource(e *errs, live bool, snapshot SnapshotID, dest *BackupDestination) {
	switch {
	case live && (snapshot != "" || dest != nil):
		e.addf("snapshot", "an export reads either the live data or a snapshot")
	case !live && snapshot == "":
		e.addf("snapshot", "an export needs the live data or a snapshot")
	case snapshot != "":
		e.check("snapshot", snapshot)
		if dest == nil {
			e.addf("destination", "is required with a snapshot")
		} else {
			dest.validate(e, "destination")
		}
	}
}

// DataImportResult is the outcome of a db_import or volume_import task (both
// modes). For an inspection it describes the target as it is; after an
// import, what the target holds now.
type DataImportResult struct {
	Mode DataImportMode `json:"mode"`
	// Empty: no tables/collections (databases) or no files (volumes).
	Empty bool `json:"empty"`
	// Tables are tables (Postgres, MySQL) or collections (MongoDB).
	Tables int64 `json:"tables,omitzero" jsonschema:"minimum=0"`
	// Rows are the rows (Postgres, MySQL; from the engine's statistics, so
	// an estimate) or documents (MongoDB) the target holds (D145). After a
	// copy from a workload source they are exact counts (D148).
	Rows int64 `json:"rows,omitzero" jsonschema:"minimum=0"`
	// Jobs is how many jobs a parallel copy dumped and restored with;
	// omitted for one stream (D145).
	Jobs int `json:"jobs,omitzero" jsonschema:"minimum=0,maximum=6"`
	// Databases is how many databases a copy from a workload source
	// copied (D148).
	Databases int `json:"databases,omitzero" jsonschema:"minimum=0"`
	// Verified: a copy from a workload source found the same tables and
	// exact row counts in every database on both sides (D148). After a
	// stream: every written file was read back from the target's disk and is
	// what arrived. A stream import without it doesn't count as copied.
	Verified bool `json:"verified,omitzero"`
	// Keys are the keys a Redis/Valkey target holds, in all its databases.
	Keys int64 `json:"keys,omitzero" jsonschema:"minimum=0"`
	// SourceKeys are the keys the source holds (a URL source's databases,
	// or an RDB file's keys that hadn't expired), when known.
	SourceKeys int64 `json:"sourceKeys,omitzero" jsonschema:"minimum=0"`
	// Files are the entries extracted (volume imports): files, folders and
	// links, without the volume's own folder.
	Files int64 `json:"files,omitzero" jsonschema:"minimum=0"`
	// SizeBytes is the database's size, or the bytes extracted into a
	// volume. After a stream it is the size of the archive as received, like
	// the export's sizeBytes.
	SizeBytes int64 `json:"sizeBytes,omitzero" jsonschema:"minimum=0"`
	// Chunks, SHA256 and ContentBytes are set after a stream: what was
	// received, and the bytes of the files written. The copy counts only when
	// sizeBytes, chunks, sha256, files and contentBytes equal the export's.
	Chunks       int       `json:"chunks,omitzero" jsonschema:"minimum=0"`
	SHA256       SHA256Hex `json:"sha256,omitzero"`
	ContentBytes int64     `json:"contentBytes,omitzero" jsonschema:"minimum=0"`
	// ServerVersion is the target engine's version ("17.6").
	ServerVersion string `json:"serverVersion,omitzero" jsonschema:"maxLength=64"`
	// RootOwner is the owner of the volume's root folder (volumes).
	RootOwner *FileOwner `json:"rootOwner,omitzero" jsonschema:"nullable"`
	// Format and Compressed describe the source file as launchroomd read it.
	Format     DataFormat `json:"format,omitzero"`
	Compressed bool       `json:"compressed,omitzero"`
	// SourceVersion is what made the source ("PostgreSQL 16.4", "MySQL
	// 8.0.36", "MariaDB 10.11.6", "MongoDB 7.0.5"), when it says.
	SourceVersion string `json:"sourceVersion,omitzero" jsonschema:"maxLength=64"`
	// ReadBytes is how much was read from the source (file or stream).
	ReadBytes int64 `json:"readBytes,omitzero" jsonschema:"minimum=0"`
	// SourceBytes is a remote file's size as its server announced it
	// (Content-Length or Content-Range), when it did; for a url or
	// same_host source, the source database's size (Postgres:
	// pg_database_size, MySQL: data and index length), when it says.
	SourceBytes int64 `json:"sourceBytes,omitzero" jsonschema:"minimum=0"`
	// Warnings are short notes about what launchroomd adjusted ("Removed
	// DEFINER clauses from 3 views and routines").
	Warnings   []string `json:"warnings,omitzero" jsonschema:"nullable,maxItems=8"`
	DurationMs int64    `json:"durationMs" jsonschema:"minimum=0"`
	// FileDetails: what happened to the extended attributes of the files (volumes).
	FileDetails *FileDetails `json:"fileDetails,omitzero" jsonschema:"nullable"`
}

func (r *DataImportResult) validate(e *errs) {
	p := "dataImport"
	e.check(p+".mode", r.Mode)
	if r.Rows < 0 || r.Databases < 0 || r.Jobs < 0 || r.Jobs > MaxImportJobs || r.Tables < 0 || r.Keys < 0 || r.SourceKeys < 0 || r.Files < 0 || r.SizeBytes < 0 || r.ReadBytes < 0 || r.SourceBytes < 0 || r.Chunks < 0 || r.ContentBytes < 0 || r.DurationMs < 0 {
		e.addf(p, "counts, sizes and durations must be >= 0")
	}
	if r.SHA256 != "" {
		e.check(p+".sha256", r.SHA256)
	}
	checkText(e, p+".serverVersion", r.ServerVersion, maxVersionLen)
	checkText(e, p+".sourceVersion", r.SourceVersion, maxVersionLen)
	if r.RootOwner != nil {
		r.RootOwner.validate(e, p+".rootOwner")
	}
	if r.Format != "" {
		e.check(p+".format", r.Format)
	}
	checkCount(e, p+".warnings", len(r.Warnings), 0, MaxImportWarnings)
	for i, w := range r.Warnings {
		checkText(e, idx(p+".warnings", i), w, maxWarningLen)
		if !reTransferWarnings.MatchString(w) || strings.TrimSpace(w) == "" {
			e.addf(idx(p+".warnings", i), "must be one non-empty line")
		}
	}
	r.FileDetails.validate(e, "dataImport.fileDetails")
}

// DataExportResult is the outcome of a db_export or volume_export task: the
// uploaded file (Chunks chunks of the target's chunkBytes, the last one
// shorter) and its digest in TransferRef's scheme.
type DataExportResult struct {
	Format DataFormat `json:"format"`
	// Compressed: the file is gzip-compressed as a whole (.sql.gz, .tar.gz).
	Compressed bool      `json:"compressed,omitzero"`
	SizeBytes  int64     `json:"sizeBytes" jsonschema:"minimum=0"`
	Chunks     int       `json:"chunks" jsonschema:"minimum=0"`
	SHA256     SHA256Hex `json:"sha256"`
	DurationMs int64     `json:"durationMs" jsonschema:"minimum=0"`
	// Files and ContentBytes are set for a stream: the entries sent (files,
	// folders and links, without the volume's own folder) and the bytes of
	// the files.
	Files        int64 `json:"files,omitzero" jsonschema:"minimum=0"`
	ContentBytes int64 `json:"contentBytes,omitzero" jsonschema:"minimum=0"`
	// FileDetails: what happened to the extended attributes of the files (volumes).
	FileDetails *FileDetails `json:"fileDetails,omitzero" jsonschema:"nullable"`
}

func (r *DataExportResult) validate(e *errs) {
	p := "dataExport"
	e.check(p+".format", r.Format)
	e.check(p+".sha256", r.SHA256)
	if r.SizeBytes < 0 || r.Chunks < 0 || r.DurationMs < 0 || r.Files < 0 || r.ContentBytes < 0 {
		e.addf(p, "counts, sizes and durations must be >= 0")
	}
	r.FileDetails.validate(e, p+".fileDetails")
}
