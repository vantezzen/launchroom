# Hand-off DBU: major database upgrades (D148)

Item 3 of 05-proposal.md. Decision **D148** (docs/README.md), security note **R56** (docs/09). Guided major upgrades for Postgres, MySQL and MariaDB: safety backup, the new version started next to the old one on its own volume, apps held (with the maintenance page), copy with the new version's tools, exact row counts on both sides, atomic switch, old volume kept 7 days with one-step roll back, "Keep" to free it.

## Decisions

- **Dump and restore, not `pg_upgrade`** (D148 (2), docs/14 §15.6): official images carry one major each; `pg_upgrade --link` destroys the way back; at 1–2 server scale a parallel logical copy takes minutes and works for all three engines.
- **Versions**: Postgres and MariaDB may skip majors; MySQL one LTS series at a time. **MySQL 9.7 LTS (9.7.4, multi-arch index digest) added and is now the default for new MySQL databases** (templates keep pinning 8.4). Flavours only to majors their image is pinned for.
- **Not offered**: MongoDB (in-place FCV path; 8.0 can't run on the dev kernel), Redis/Valkey (one version pinned; files load forward, a later bump is an image change), ClickHouse (no import).
- **Version per environment**: `service_instances.database_version` (null = the service's). Upgrading moves the service to the new major and pins other environments that hold data to theirs.
- **New version runs beside the old one** as a staged deployment (`DeploymentPurpose::DatabaseUpgrade`, not stop-first), new volume `volumes.pending_at` until the switch. Database workloads now mount **only the volumes their revision records** (NodeStateContent).
- Old volume retired with reason `database_upgraded` (retention = window, safety backup as final backup); abandoned target volumes `upgrade_abandoned` (due at once).
- Permissions: `backups.manage` for start, cancel, roll back, keep.

## Files

launchroomd / protocol
- `daemon/internal/state/dbupgrade.go` (feature `dbUpgrade`, source kind `workload`, validation), `transfer.go` (`DbImportSource.workload`, `DataImportResult.databases`/`verified`), `vocabulary.go`, `cmd/launchroomd/backup.go` (announced with `dataTransfer`).
- `daemon/internal/backup/upgradecopy.go` (copy every database, MySQL/MariaDB restore as root, exact counts, mismatch fails), dispatch in `importdb.go`.
- Tests: `internal/state/dbupgrade_test.go`; integration `test/integration/dbupgrade_test.go`.
- `protocol/schema/v1/*` + `site/public/schema` regenerated, `protocol/CHANGELOG.md`, fixture `protocol/fixtures/v1/task-lease.db-upgrade.json`.

dashboard
- Migration `2027_05_24_100000_create_database_upgrade_runs.php` (runs table, `service_instances.database_version`, `volumes.pending_at`, the current-mount-path unique index now also excludes pending volumes).
- Enum `Enums/Databases/DatabaseUpgradeStatus`; model `Models/Databases/DatabaseUpgradeRun`; policy `Policies/Databases/DatabaseUpgradeRunPolicy`.
- Actions `Actions/Databases/{StartDatabaseUpgrade, AdvanceDatabaseUpgrades, AbandonUpgradeTarget, CancelDatabaseUpgrade, RollBackDatabaseUpgrade, KeepDatabaseUpgrade}`; services `Services/Databases/{DatabaseUpgrades, UpgradeSwitch}`, `Services/Holds/UpgradeHolds`; `Support/Databases/UpgradedSpec`; query `Queries/Databases/DatabaseUpgradeView`; Data `Data/Databases/*`; controller `Http/Controllers/Databases/DatabaseUpgradeController`, routes in `routes/transfers.php` (`transfers.services.upgrade.*`); job `Jobs/Databases/AdvanceDatabaseUpgradesJob`; listeners `Listeners/Databases/*`; tick in `TransfersTickCommand`.
- Touched: `AdvanceDeployment` (no stop-first for the upgrade purpose), `NodeStateContent` (recorded-only DB mounts, no WAL archive on an unswitched target, maintenance routes for upgrade holds), `CurrentEnvironmentSpec`/`ServiceSettings`/`ServiceOrigin`/`CanvasGraph`/`ServiceGlyph`/`DatabaseWorkloads` (instance major), `DeploymentFactory::databaseUpgrade`, `PromoteStagedDeployment`, `TransferTasks::copyWorkload`, `RouteFinishedDaemonTask`, `VolumeRetirements::retire($retainUntil)`, `AdvancePointInTime` (base backup due after a switch), `StartImport`/`StartCopy`/`StartRestore` (refuse while an upgrade works), `CopyRules` wording ("Upgrade staging’s postgres to 18 first."), enums (`HoldKind::Upgrade`, `DaemonFeature::DbUpgrade`, `DaemonTaskPurpose::DatabaseUpgrade`, `ServiceActivityTopic::Upgrades`, `Transfers\ImportSourceKind::Workload`, audit actions `database.upgrade_*`), `config/launchroom.php` (`database_upgrades`, MySQL 9.7).
- UI: `resources/js/features/database-upgrades/{upgrade-card,upgrade-sheet}.tsx`, wired into `service-settings/source-section.tsx` (replaces the Versions card for the three engines); `CopySteps` prop widened; retired-volume reason labels.
- Tests: `tests/Feature/Databases/DatabaseUpgradeTest.php` (7), `tests/Unit/Databases/DatabaseUpgradesTest.php` (4); `CanvasQueryBudgetTest` budgets +1 (hold source); `DataCopyTest` wording.

docs: README D148, 14 §15 (new), 04 §10, 03 (db_import row, features, policy floor), 09 R56, 12 roadmap; site `content/docs/databases/upgrades.mdx` (new, in meta.json), `managed-databases.mdx`, `copy-between-environments.mdx`.

## Tests run

- `make test-daemon PKG=./internal/state/... ./internal/backup/... ./cmd/...` green; `make lint-daemon` on those: 0 issues.
- Integration `ITEST=dbu ARGS='-test.run TestDatabaseUpgrade'`: PASS (pgvector 16→17 with a second database, parallel, extension + HNSW index kept, exact counts; copy into plain postgres:17 fails and old DB unchanged; old volume restarts with its data; MySQL 8.4→9.7 and MariaDB 11.8→12.3 with second schema, view, trigger). The last two small daemon edits (MySQL root restore was in the passing run; the ownership-warning filter came after) passed unit tests only.
- Pest: my tests green; also green: Arch, Unit (all), Drivers, Compose, Contract, Transfers, NodeStates, Deployments, Backups, Moves, Previews, Canvas, Services (2,645 passed). PHPStan clean on my files; tsc clean for my files.
- Dev e2e `e2e-dbupgrade`: postgres 16 with 51,234 rows + whoami connected; first run hit the dev team's backup destination being down (versitygw not started): failed cleanly at the safety backup, old DB unchanged, target removed. With `make up-backups`: upgrade to 18 through the UI succeeded, apps stopped ~44 s, data identical in PG 18.6 (`50000/1234/625012500.00/49800`), old volume retained until Dec 20. Screenshots `dev/screenshots/dbu/` (desk light/dark, phone: offer, review, progress, after; looked at). Then `make dev-clean` and `make down-dev-extras`.

## Unverified / for INT

- **Settings query budget**: `CanvasQueryBudgetTest` settings tab is 82 against my 81; the extra query is not from DBU (ST's `staticRuntime` or CF's routing). Reconcile when merging.
- **Shared tree**: `ServiceSettings.php` pint failure is ST's import order; `hibernation.ts` TS error is ST's (`static_site`). I ran `make migrate` on the dev DB, which applied ST's pending `add_static_sites` (the dev dashboard's deploys were failing on the missing column). My own migration had already been run on the dev DB by someone before I changed its index, so I applied the index change by hand there (same SQL as the migration). `make dev-clean` dropped the `launchroom_test_cf`/`_st` test DBs too.
- MySQL 9.7 as default: compose/Dokploy/template tests passed, but nothing deployed a MySQL 9.7 app end to end in dev.
- Roll back exercised in Pest and (volume reuse) in integration, not through the dev UI.
- R56 / D148 numbers were free when added; check against CF/ST additions.
- PITR restore points from before an upgrade only restore into the old major (documented limit), config-as-code exports the service's version, not an environment's pin.

## make dev-status (end)

Core stack only (dashboard, horizon, reverb, scheduler, server-1, postgres, valkey, vite, zot, mailpit, git-fixtures), ~20% CPU; optional parts: ST's `launchroom-dev-itest-st-dind-test-1` only; heavy lock free; 5 test DBs (144 MB), dev DB 559 MB; server-1: 3 containers, 2 images; no e2e projects left.
