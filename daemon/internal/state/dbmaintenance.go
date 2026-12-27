package state

import "time"

// ---- db_maintenance: table sizes, VACUUM and VACUUM FULL (D169) ----

// DBMaintenanceAction is what a db_maintenance task does.
type DBMaintenanceAction string

// Maintenance actions. launchroomd owns the SQL of each; the dashboard only
// names the action and, for some, a table.
const (
	// DBInspect measures table sizes and changes nothing.
	DBInspect DBMaintenanceAction = "inspect"
	// DBVacuum is VACUUM (ANALYZE) of the whole database or one table.
	DBVacuum DBMaintenanceAction = "vacuum"
	// DBVacuumFull is VACUUM (FULL, ANALYZE) of one table: it locks the
	// table and writes a new copy of it.
	DBVacuumFull DBMaintenanceAction = "vacuum_full"
)

var dbMaintenanceActions = []string{string(DBInspect), string(DBVacuum), string(DBVacuumFull)}

// ProtocolSchema implements SchemaDescriber.
func (DBMaintenanceAction) ProtocolSchema() ScalarSchema { return enumSchema(dbMaintenanceActions) }

// Validate checks the value.
func (v DBMaintenanceAction) Validate() error {
	return checkEnum("maintenance action", string(v), dbMaintenanceActions)
}

// dbMaintenanceEngines are the engines with maintenance; another engine is
// added here and in internal/dbmaint.
var dbMaintenanceEngines = []DatabaseEngine{EnginePostgres}

// DbMaintenanceSpec asks launchroomd for one maintenance action on a
// managed database (daemon feature "dbMaintenance").
type DbMaintenanceSpec struct {
	Workload WorkloadID          `json:"workload"`
	Engine   DatabaseEngine      `json:"engine"`
	Action   DBMaintenanceAction `json:"action"`
	// Table is the table to work on: required for vacuum_full, optional for
	// vacuum. It is looked up in the catalog first and never reaches SQL
	// as it came.
	Table *TableRef `json:"table,omitzero" jsonschema:"nullable"`
}

// TaskType implements TaskSpec.
func (*DbMaintenanceSpec) TaskType() TaskType { return TaskDbMaintenance }

// Validate implements TaskSpec.
func (s *DbMaintenanceSpec) Validate() error {
	var e errs
	e.check("workload", s.Workload)
	e.check("engine", s.Engine)
	ok := false
	for _, x := range dbMaintenanceEngines {
		ok = ok || s.Engine == x
	}
	if !ok {
		e.addf("engine", "%s has no maintenance", s.Engine)
	}
	e.check("action", s.Action)
	if s.Table != nil {
		if s.Table.Schema != "" {
			e.check("table.schema", s.Table.Schema)
		}
		e.check("table.name", s.Table.Name)
	}
	switch {
	case s.Action == DBVacuumFull && s.Table == nil:
		e.addf("table", "is required for vacuum_full")
	case s.Action == DBInspect && s.Table != nil:
		e.addf("table", "is not valid for inspect")
	}
	return e.err()
}

// DBMaintenanceRefusal is why a maintenance action didn't run or was stopped.
type DBMaintenanceRefusal string

// Refusals.
const (
	// DBRefusedNoSpace: the new copy doesn't fit (neededBytes, freeBytes).
	DBRefusedNoSpace DBMaintenanceRefusal = "no_space"
	// DBRefusedSpaceRanOut: free space fell too low while it ran; it was
	// stopped and the table is unchanged.
	DBRefusedSpaceRanOut DBMaintenanceRefusal = "space_ran_out"
	// DBRefusedFreeUnknown: the free space couldn't be read.
	DBRefusedFreeUnknown DBMaintenanceRefusal = "free_unknown"
	// DBRefusedTableMissing: the table isn't in the catalog (any more).
	DBRefusedTableMissing DBMaintenanceRefusal = "table_missing"
	// DBRefusedLocked: other queries held the table's lock.
	DBRefusedLocked DBMaintenanceRefusal = "locked"
	// DBRefusedBusy: another maintenance run works on this database.
	DBRefusedBusy DBMaintenanceRefusal = "busy"
)

var dbMaintenanceRefusals = []string{string(DBRefusedNoSpace), string(DBRefusedSpaceRanOut), string(DBRefusedFreeUnknown),
	string(DBRefusedTableMissing), string(DBRefusedLocked), string(DBRefusedBusy)}

// ProtocolSchema implements SchemaDescriber.
func (DBMaintenanceRefusal) ProtocolSchema() ScalarSchema { return enumSchema(dbMaintenanceRefusals) }

// Validate checks the value.
func (v DBMaintenanceRefusal) Validate() error {
	return checkEnum("maintenance refusal", string(v), dbMaintenanceRefusals)
}

// MaxDBMaintenanceTables bounds DbMaintenanceResult.tables (largest first).
const MaxDBMaintenanceTables = 50

// DbMaintenanceResult is TaskCompletion.dbMaintenance: the database's sizes
// after the action. Also set for a failed action with a refusal.
type DbMaintenanceResult struct {
	Action     DBMaintenanceAction `json:"action"`
	MeasuredAt time.Time           `json:"measuredAt"`
	// ServerVersion is the server_version_num setting (170004).
	ServerVersion int   `json:"serverVersion" jsonschema:"minimum=0"`
	DatabaseBytes int64 `json:"databaseBytes" jsonschema:"minimum=0"`
	// FreeBytes and DiskBytes describe the filesystem of the data directory;
	// omitted when it couldn't be read.
	FreeBytes *int64 `json:"freeBytes,omitzero" jsonschema:"nullable,minimum=0"`
	DiskBytes *int64 `json:"diskBytes,omitzero" jsonschema:"nullable,minimum=0"`
	// Tables are the largest tables, by total size.
	Tables []DbTableStat `json:"tables" jsonschema:"maxItems=50"`
	// TableCount is how many tables the database has (at most 2000 counted).
	TableCount int `json:"tableCount" jsonschema:"minimum=0"`
	// BeforeBytes is the size of the table (or the database, without a
	// table) before the action; AfterBytes the size after it.
	BeforeBytes *int64 `json:"beforeBytes,omitzero" jsonschema:"nullable,minimum=0"`
	AfterBytes  *int64 `json:"afterBytes,omitzero" jsonschema:"nullable,minimum=0"`
	DurationMs  int64  `json:"durationMs" jsonschema:"minimum=0"`
	// Refusal is why the action didn't run (failed tasks only); NeededBytes
	// is the free space vacuum_full asks for.
	Refusal     DBMaintenanceRefusal `json:"refusal,omitzero"`
	NeededBytes *int64               `json:"neededBytes,omitzero" jsonschema:"nullable,minimum=0"`
}

// DbTableStat is one table's size and what cleaning it would give.
type DbTableStat struct {
	Schema TableName `json:"schema"`
	Name   TableName `json:"name"`
	// TotalBytes is the table with its indexes and large values.
	TotalBytes int64 `json:"totalBytes" jsonschema:"minimum=0"`
	IndexBytes int64 `json:"indexBytes" jsonschema:"minimum=0"`
	LiveRows   int64 `json:"liveRows" jsonschema:"minimum=0"`
	DeadRows   int64 `json:"deadRows" jsonschema:"minimum=0"`
	// ReclaimableBytes estimates what vacuum_full gives back, from row
	// counts and average row widths; omitted while the table has no
	// statistics (never analyzed).
	ReclaimableBytes *int64 `json:"reclaimableBytes,omitzero" jsonschema:"nullable,minimum=0"`
	// FullNeedsBytes is the free space vacuum_full asks for (new copy, WAL, reserve).
	FullNeedsBytes int64 `json:"fullNeedsBytes" jsonschema:"minimum=0"`
	// VacuumedAt is the last VACUUM, manual or automatic.
	VacuumedAt *time.Time `json:"vacuumedAt,omitzero" jsonschema:"nullable"`
}

func (r *DbMaintenanceResult) validate(e *errs) {
	p := "dbMaintenance"
	e.check(p+".action", r.Action)
	if r.MeasuredAt.IsZero() {
		e.addf(p+".measuredAt", "is required")
	}
	if r.Refusal != "" {
		e.check(p+".refusal", r.Refusal)
	}
	if r.ServerVersion < 0 || r.TableCount < 0 {
		e.addf(p, "serverVersion and tableCount must be >= 0")
	}
	checkNonNegative(e, p, map[string]*int64{
		"databaseBytes": &r.DatabaseBytes, "freeBytes": r.FreeBytes, "diskBytes": r.DiskBytes, "beforeBytes": r.BeforeBytes,
		"afterBytes": r.AfterBytes, "durationMs": &r.DurationMs, "neededBytes": r.NeededBytes,
	})
	checkCount(e, p+".tables", len(r.Tables), 0, MaxDBMaintenanceTables)
	for i := range r.Tables {
		t := &r.Tables[i]
		q := idx(p+".tables", i)
		e.check(q+".schema", t.Schema)
		e.check(q+".name", t.Name)
		checkNonNegative(e, q, map[string]*int64{
			"totalBytes": &t.TotalBytes, "indexBytes": &t.IndexBytes, "liveRows": &t.LiveRows, "deadRows": &t.DeadRows,
			"reclaimableBytes": t.ReclaimableBytes, "fullNeedsBytes": &t.FullNeedsBytes,
		})
	}
}
