package state

// ---- Major version upgrades of managed databases (D148, docs/14 §15) ----
//
// The dashboard starts the new major version as a staged deployment of the
// same database service on a new volume, next to the running one, on the
// same server and environment network. A db_import with a `workload`
// source then copies every database of the old workload into the new one
// with the new version's own client tools (dump and restore, never
// pg_upgrade) and compares exact table and row counts on both sides
// before it reports success. Nothing of the old workload or its volume is
// changed: the switch is the dashboard's, and the old volume stays for a
// roll back.

// FeatureDBUpgrade announces DbImportSource kind `workload` and
// DataImportResult.databases and .verified.
const FeatureDBUpgrade DaemonFeature = "dbUpgrade"

// SourceWorkload is another database workload of this server's verified
// NodeState, on the target's environment network: every database it holds
// is copied and verified (D148).
const SourceWorkload ImportSourceKind = "workload"

// upgradeEngines are the engines a workload source copies (dump and
// restore with a logical dump that loads into a newer major).
var upgradeEngines = []DatabaseEngine{EnginePostgres, EngineMySQL, EngineMariaDB, EngineMeilisearch}

func upgradeEngine(engine DatabaseEngine) bool {
	for _, ok := range upgradeEngines {
		if engine == ok {
			return true
		}
	}
	return false
}

// validateWorkloadSource: a workload source imports (never inspects) a
// whole Postgres, MySQL or MariaDB workload into another workload, never
// into a named database or with a profile.
func (s *DbImportSpec) validateWorkloadSource(e *errs) {
	if s.Mode != ImportRun {
		e.addf("source", "a workload source is only valid for imports")
	}
	if s.Engine.Validate() == nil && !upgradeEngine(s.Engine) {
		e.addf("source", "a workload source copies postgres, mysql, mariadb and meilisearch")
	}
	if s.TargetDatabase != "" {
		e.addf("targetDatabase", "isn't valid with a workload source: every database is copied")
	}
	if s.Profile != "" {
		e.addf("profile", "isn't valid with a workload source")
	}
	if s.Source.Workload == s.Workload {
		e.addf("source.workload", "must be another workload than the target")
	}
}
