# Hand-off: MS (Meilisearch as a managed search engine, D161)

Owner list item 8. Decision log D161 (docs/README.md), docs/04 §10, docs/14 §18, protocol/CHANGELOG.md.

## What was built

1. **Engine**: `DatabaseEngine::Meilisearch` (database kind, category Search, tagline "Search"), driver `App\Drivers\DatabaseEngines\Meilisearch`. Official `getmeili/meilisearch` 1.60 (default, v1.60.1) and 1.59 (v1.59.0), pinned by multi-arch index digest (amd64 + arm64) in `config/launchroom.php`. Every minor is a version (each minor changes the DB format). Entrypoint `/bin/meilisearch` (PID 1, no tini), stop SIGINT (SIGTERM is ignored as PID 1; checked), no capabilities, HTTP health `/health`, volume `/meili_data`.
2. **Keys**: generated `MEILI_MASTER_KEY` per environment; `MEILI_SEARCH_KEY` and `MEILI_ADMIN_KEY` come from a new signed generator `${{ meilisearch_key("search"|"admin", MEILI_MASTER_KEY) }}` (`App\Support\Variables\MeilisearchKeys`: hex HMAC-SHA256 of a fixed uid keyed with the master key, verified against a real 1.60). launchroomd creates the keys under those uids after every container start (`WorkloadSpec.meilisearch`, `internal/reconcile/meilisearch.go`, issue `search_keys`). Connections: Url (`MEILI_HOST`, `MEILI_API_KEY`, `MEILI_SEARCH_KEY` + `MEILISEARCH_*`), Laravel/Scout (`SCOUT_DRIVER`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY`, `MEILISEARCH_SEARCH_KEY`), Parts. Master key never injected.
3. **Backups = dumps** (version-portable; snapshots are version-bound). `POST /dumps` via curl inside the container (key on stdin), streamed out, removed. Exports the same.
4. **One load path** (`daemon/internal/backup/meilisearch.go` `meiliLoad`): lay dump in volume → reconciler `HoldStopped` (new, `internal/reconcile/hold.go`, event reason `data_load`, status "loading data") → throwaway imports into a sibling folder → count → swap with a second throwaway → start → compare counts. Used by restore (in place / as new), D55 import (file, remote_file), D110 copy, D56 move (as a dump, MovePlanner's default), D148 upgrade copy (`db_import` source `workload`: fresh dump of the old version). Verification: throwaway with `--import-dump` on a fresh volume, counts indexes/documents.
5. **Dashboard**: Add database card (automatic), canvas logo (existed), Data tab hidden (`dataDialect()` null), URL source hidden/refused, `FileSniffer` + shared vectors recognise dumps and refuse newer ones, imports and upgrades gated on feature `meilisearch`, upgrades offered (1.59 → 1.60), NodeState renders `meilisearch` (FeatureGate drops it for old servers), workload issue/event enums, lifecycle line, ImportPlanner/ContainerDatabases/Railway/Compose map `getmeili/meilisearch` (imports start empty with a note), `.env.example` suggestions (`SCOUT_DRIVER=meilisearch`, `MEILI*`), template `meilisearch.yaml` is now the managed engine, public JSON schemas (+ site copies) list the engine.
6. **Docs/site**: D161, docs/04 §10, docs/14 §18, site `databases/managed-databases.mdx`, `databases/upgrades.mdx`, changelog draft `changelog/managed-meilisearch.mdx` with the real screenshot `add-database-meilisearch` (light/dark, from the dev dashboard).

## Tests run

- `make test-daemon PKG=./internal/state/ ./internal/backup/ ./internal/reconcile/ ./internal/dbengine/ ./cmd/launchroomd/` green; `make lint-daemon` on those + `./test/integration/...` 0 issues; schemagen up to date (`make gen-protocol`, `make gen-types` run).
- Integration `make test-daemon-integration ITEST=ms ARGS='-test.run TestMeilisearch'`: both pass (keys, backup without leftover, in-place + as-new restore, verify, live export, import + refusals + replace, 1.59 → 1.60 upgrade copy).
- Dashboard: Pest on Contract, Transfers, Templates, Drivers, Compose, DatabaseUpgrades, FeatureGate, Imports, DataCopy, DocumentEnginesBackup, Canvas; PHPStan clean on touched files; pint applied.
- Dev e2e (`e2e-meili`, `launchroom:dev:deploy-demo --engine=meilisearch` after `make dev-daemon`): deployed healthy on server-1, launchroomd created both keys, the dashboard-derived admin key indexed, the search key searched and was refused writes (403). Backup in dev not tried (no destination running); covered by integration.

## Open / for integration

- Failing tests that are not MS's: `ConfigFileValidatorTest` (service kind `external` and connection styles `next-cache/api/smtp` missing from the config schema: EX/NC), Rector wants an unused `use SensitiveParameter` removed in `ImportPlanner.php` (EX's import).
- Not built: a public endpoint for browser InstantSearch (databases stay private; would need a domain on a database service with only the search key exposed), a UI note when a server lacks `meilisearch` (keys are dropped silently by FeatureGate; backups/imports already say "Update …"), regenerating derived keys when someone changes `MEILI_MASTER_KEY` by hand (same as `jwt()`), MovePlanner dump move for Meilisearch is untested end to end, no feature test of NodeStateContent rendering a Meilisearch workload (the contract test covers the shape).
- Full gates not run (per rules).

## Cleanup

Deleted `e2e-meili` (only mine; `e2e-outside` belongs to another workstream and was left), dropped `launchroom_test_ms`, removed probe containers/volume (`launchroom-dev-ms-probe*`); the ITEST=ms project is removed by its make target. Kept: screenshots in `dev/screenshots/ms/` (git-ignored), the rebuilt dev launchroomd on server-1 (built from the shared tree). `make dev-status`: core stack plus EX2's `launchroom-dev-ex2-d162`; nothing of MS running.
