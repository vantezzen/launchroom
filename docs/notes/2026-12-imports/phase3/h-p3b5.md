# P3B5 hand-off: the faster final copy (D145)

Workstream P3B5 of imports phase 3: what the owner chose instead of Postgres logical replication (p3h-design.md §4.4, §8 point 5). Three pieces: the measured window on the cutover page, parallel Postgres copies above 2 GB, and a maintenance page at the edge while Copy latest data runs. Decision **D145** (docs/README.md, docs/25 §6.2/§6.5/§10, docs/14 §12.2/§12.3, docs/05 §4 error pages, docs/03 db_import row, route field, feature list). One new daemon feature, `finalCopy` (always announced), covers all three protocol additions. Nothing in git was touched.

## Contracts (protocol, additive)

- `DbImportSpec.parallel?` (`lr:"feature=finalCopy"`): imports only, engine `postgres`, a `url` or `same_host` source, no profile (validated in Go `validateParallel`). PHP `DbImportSpec::$parallel`, `requiredFeatures()` adds `FinalCopy`.
- `DataImportResult.rows?` (Postgres `sum(n_live_tup)`, MySQL `sum(table_rows)`, MongoDB `stats().objects`; statistics, so close but not exact) and `.jobs?` (0 to `state.MaxImportJobs` = 6). `sourceBytes` now also carries a url/same_host source's database size (Postgres `pg_database_size`, MySQL data + index length) in inspections and imports.
- `RouteSpec.maintenance?` (`lr:"feature=finalCopy"`): no upstreams, never with `stopped`, `redirect` or `paths` (Go `validateRules`, PHP `NodeStateValidator::route`).
- Progress phase `dumping` (op `import`).
- `protocol/CHANGELOG.md` entry; schemas regenerated (`make gen-protocol`, site copies synced), `make gen-types`, `make gen-openapi` (cutover resource gets `estimate`, `consequence`). `make gen-cli` produced no change of mine.

## launchroomd

- `internal/backup/parallelpg.go` (new): `parallelJobs` (configured `ImportJobs`, at most 2 per throwaway CPU, at most 6, < 2 = stream), staging volume `lr-stage-<12 hex>` (`launchroom.helper=import-stage`, managed labels; mounted at `/stage` through the existing `throwaway.volume`; dockerd-guard's `checkMounts` admits it as a managed volume, no guard change), `stageRoom`/`stageFree` (Docker's data root via `Options.StageFree`, falling back to the transfer folder), `dumpParallel` (`pg_dump --format=directory --jobs=N --compress=1 --no-owner --no-privileges`; samples `du -sk` and free disk every 5 s, cancels below 1 GiB free), `restoreParallel` (`pg_restore --format=directory --jobs=N --no-owner --no-privileges --exit-on-error --verbose`, progress from "processing data for table" lines against `TABLE DATA` entries, error text from `error:` lines), `copyParallel` (fallback to the stream with a warning on short disk or a failed dump; `clearStage` frees the dump), `sweepStages` (called from `sweepImports`).
- `internal/backup/importdb.go`: the probe returns the size; inspect queries return rows; the import path creates the staging volume after the sweep, mounts it (`importThrowawayStaged`), **dumps before replacing the target**, restores in parallel or streams; result `Rows`, `Jobs`, `SourceBytes`. `supabase.go`: one call site adapted (`probeSource` has a 4th return value); the Supabase path is unchanged.
- `internal/backup/backup.go`: `Options.ImportJobs`, `Options.StageFree`. `progress.go`: `PhaseDumping`.
- `internal/config`: `LR_IMPORT_JOBS` (1 to 6; default `max(1, min(4, cores - build slots))`), documented in `daemon/README.md`. `cmd/launchroomd/backup.go`: wires it and `dockerRootFree` (HostOps `RootDir` + statfs).
- `internal/ingress/caddy`: `pageMaintenance` ("This site is being updated", 503, `Retry-After: 30`, refresh, "Maintenance" instead of "Error 503", trace origin `edge`), `errorPage.retryAfter`/`code`, render branch after `stopped`. `internal/hibernate/controller.go`: maintenance routes are skipped like stopped ones.
- `dev/compose.server.yml`: `LR_IMPORT_JOBS: ${LR_DEV_IMPORT_JOBS:-2}` (`dev/.env.example` documents it). The running server-1 picks it up on its next recreate; until then it derives 4 jobs, capped at 4 by the throwaway's 2 CPUs.

## Dashboard

- Enums: `DaemonFeature::FinalCopy`, `NodeStateField::RouteMaintenance` (RenderWithout; `FeatureGate` match updated).
- `RouteSpec::$maintenance` (wire + fromProtocol), `DomainRoute::maintenance()`, `withRules` treats it like stopped (no target port, paths or redirect).
- `NodeStateContent::routes`: for edges with `finalCopy`, the instances held by Copy latest data without a routed replica (`maintenanceInstances`) get maintenance routes for their domains that point here (`LatestCopyHolds::liveDomains`: non-custom domains, custom ones whose latest DNS check is `ok`, or `proxied` with `reachedOverHttp`). `LatestCopyHolds::instanceIds()` added.
- `ImportDataTasks::copy(..., ?int $sourceBytes)` and `ImportDataTasks::parallel()` (Postgres, `url`/`same_host`, no profile, above `launchroom.imports.parallel_copy_min_bytes` = 2 GiB / `LAUNCHROOM_IMPORT_PARALLEL_COPY_MIN_BYTES`, server has `finalCopy`). `TransferTasks::importDatabaseSource(..., bool $parallel)` gives the throwaway `launchroom.imports.parallel_copy_cpus` (2.0). Callers: `AdvanceDatabaseItem` (state `sourceBytes` from reach) and `FollowLatestCopies` (`sourceBytes ?? firstCopyBytes`).
- `ImportItemState`: `firstCopyMs`, `firstCopyBytes`, `firstCopyRows`, `firstCopyKeys`, `firstCopyJobs`, recorded once in `AdvanceDatabaseItem::imported`.
- `App\Support\Imports\CopyEstimate` (pure): the sentence and the consequence. `ImportCopyLatestData::$estimate`, `$consequence`; `ImportCutoverPage` fills them. `cutover-view.tsx`: the row shows estimate + consequence while Copy latest data can run, the confirmation repeats both, the running line says the apps show a maintenance page. Design gallery sample updated.
- Shared Data changes (additive): `ImportItemState` (5 fields), `ImportCopyLatestData` (2 fields with defaults), `DataImportResult` (2 fields), `DbImportSpec` (1), `RouteSpec` (1).

## Tests (all green)

- Go unit: `internal/state` (`finalcopy_test.go`, route cases in `routerules_test.go`), `internal/backup/parallelpg_test.go`, `internal/ingress/caddy` (`TestRenderMaintenance`, page tests), `internal/config`, `internal/hibernate`, `cmd/launchroomd`. `make lint-daemon` on those packages: 0 issues.
- Integration, `ITEST=p3b5 -test.run 'TestParallelPostgresCopy|TestMaintenanceDuringHeldCopy'`: both pass (42 s, 19 s). The parallel test copies a Postgres 16 source (150k rows, index, view, function, a grant to another role, a sequence at 500000) into Postgres 17 with 3 jobs, compares counts, a sum, the view, the function and the sequence, checks owners/grants left out, then forces the short-disk fallback through the test's `StageFree` knob (the daemon side has no size threshold: the dashboard decides by size; the "above 2 GB" decision is tested in Pest with the threshold lowered through config). Nothing left behind (no staging volume, no throwaway). The maintenance test serves the page through the real edge Caddy (503, `Retry-After: 30`, `no-store`) and routes the app again after.
- Pest: `tests/Feature/Imports/FinalCopyTest.php` (5), `tests/Unit/Support/Imports/CopyEstimateTest.php` (9), plus `ImportRunEngineTest`, `ServiceLifecycleTest`, `tests/Feature/Contract`, `NodeStateValidatorTest`, `InvalidNodeStateTest`, `DomainRoutingTest`, `ImportPagesTest`, `ImportApiTest`, `tests/Arch`: 255 + 44 passed. `make check-dashboard` (Pint, Rector, PHPStan, tsc) on every changed file clean; `vp check` on the two TS files clean.

## Unverified

- The parallel path through the **import relay** (`same_host`): coded the same way (the relay allows 8 connections per session, jobs + 1 ≤ 7), not run in integration.
- A real >2 GB source and the speed-up; a source behind a transaction pooler (the fallback is tested only through the disk path; the pooler case relies on `pg_dump -j` failing at start).
- `rows` right after a parallel restore relies on the restore workers flushing their statistics at exit (true in the test, Postgres 17).
- The transfer bar during a parallel copy restarts at 0 when the restore phase begins (dumping counts staged bytes, restoring counts the dump's bytes by tables done). Cosmetic.
- The maintenance page shows on generated launchroom addresses too (they always point here); only custom domains are filtered by their DNS check.

## Requests / follow-ups

- Integration pass: full gates as usual; `make test-install` not affected.
- If the owner wants the staging folder under launchroomd's data folder (as the brief phrased it), it needs a guard and policy-floor exception for one bind mount; I kept the named-volume staging (D145 says why) and check Docker's data root instead.
- Decision rows D141 to D144 in docs/README.md have two columns instead of four (from other workstreams); D145 uses the table's four.

## Cleanup and load

One heavy step at a time. The ITEST project `launchroom-dev-itest-p3b5` was removed by the make target (no containers or volumes left); `launchroom_test_p3b5` dropped. `make dev-status` afterwards: 14 % idle CPU, no optional parts running, 6 test databases, heavy lock free.
