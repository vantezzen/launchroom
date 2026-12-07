# Hand-off P3S: Supabase import

Supabase Cloud projects become launchroom's Supabase template (resources/templates/supabase.yaml, self-hosted 0.8.3,
Postgres image 17.6.1.136) with the database restored into the template's `db` after the first deploy. Binding
description: docs/25 §2.4 (written in this workstream); user docs: site `migrate/from-another-platform#supabase`
and `projects/supabase` ("Move a project from Supabase Cloud").

## Decisions

1. **Keys are kept when readable.** `GET /v1/projects/{ref}/postgrest` returns the legacy `jwt_secret` (scope
   "Data API JWT secret"), `GET /api-keys?reveal=true` the legacy `anon`/`service_role` JWTs. When both are there
   (and `/api-keys/legacy` isn't `enabled: false`), the template's `JWT_SECRET`, `ANON_KEY`, `SERVICE_ROLE_KEY` get
   them as literals instead of generators. Why it is the safer choice for users: Kong compares API keys as strings
   and PostgREST/GoTrue verify with the secret, so every deployed client (mobile apps, built frontends, servers)
   keeps working with only `SUPABASE_URL` changed, and signed-in users stay signed in (their refresh tokens come
   with `auth`). No new party learns anything: the keys are what those clients hold already; rotation stays the
   documented template rotation. Otherwise: generators (new keys) and a note naming what each app updates.
   Asymmetric signing keys in use: keys kept, sessions re-sign-in (note). `sb_publishable_`/`sb_secret_` keys don't
   work on the template's gateway (note).
2. **The temporary login is `read_only: true`**, opened again before every reach and copy step (TTL), as
   `<role>.<ref>` on the session pooler (`aws-0-<region>.pooler.supabase.com:5432`, IPv4), `sslmode=require`.
   Needs the token's Database: Read and write (scope row explains it). A 403 is missing scope `database`.
3. **The restore runs after the first deploy** (`PlannedDataItem::$profile`, `afterDeploy()`): GoTrue and
   storage-api migrate `auth`/`storage` on first start, and the cloud's data must land in those tables. The
   project item doesn't prepare `db`; the database item starts once the project is `ready`.
4. **Template service** (`SourceServiceKind::Template` + `SourceTemplate`) instead of a SourceDatabase: the planner
   compiles the built-in template and renames it like a Compose stack, then applies the reader's values.
   Translator notes of a curated template are dropped; what stays at Supabase is a warning, not a refusal.
5. **Storage files and Edge Functions stay at Supabase** (warnings); buckets and `storage.objects` rows are copied
   so a later object-storage copy fills the files under the same records.
6. **Cross-platform link**: a run has one source, so a Vercel/Netlify app and its Supabase are separate imports.
   An app whose variable is `https://<ref>.supabase.co` gets a warning to import Supabase and connect it; the
   Supabase import notes SUPABASE_URL changes. No automatic join across runs.

## Files

Reader: `app/Services/Imports/Readers/Supabase/{SupabaseApi,SupabaseReader,SupabaseProject}.php`,
`Readers/OpensDatabaseLogins.php` (new optional reader capability), `Services/Imports/ImportDatabaseLogins.php`
(fresh logins before a tick and for Copy latest data), fixtures `tests/Fixtures/imports/supabase/` (+README),
tests `tests/Feature/Imports/Readers/SupabaseReaderTest.php`, `tests/Feature/Imports/SupabaseImportRunTest.php`,
`RecordedSource::supabase()`.

Shared, additive (please keep on merge):
- Data: `SourceTemplate`, `SourceTemplateVariable` (new); `SourceService::$template`; `SourceServiceKind::Template`;
  `PlannedDataItem::$profile` + `afterDeploy()`; `ImportItemState::$login`; `DataUnlock::SupabaseNetworkRestrictions`;
  `ImportSourceItemData::$template`; `PlannerContext::$templates`.
- `DaemonFeature::SupabaseImports`; `DbImportSpec::$profile` (requires the feature); `TransferTasks::{inspect,import}DatabaseSource(..., ?string $profile = null)`.
- `HostedApi::post()` (documented reading POSTs).
- `ImportsServiceProvider::READERS` + `SupabaseReader`; `SourceGuide` Supabase entry, revoke hint, docs anchor.
- UI: `needs-you.tsx` unlock steps `supabase_network_restrictions` (server IPs shown like Render's);
  `inventory.ts` kind `template` (logo from `item.template`); design-gallery sample types (`template`, `profile`).

Planner (`app/Support/Imports/ImportPlanner.php`, small and listed): template form (`importability`, `forms`,
`service`), `compose()` split into `compose()` + `stack()` (returns the rename map), `fromTemplate()`,
`templateData()`, `usesSupabase()` warning. `ImportPlans` fills `templates`. `ImportSourceRecheck` (Check again)
finds a template's database access too. `HostedDatabases` Supabase note sentence extended.

Run engine: `AdvanceProjectItem::dataItems` skips after-deploy items; `AdvanceDatabaseItem` waits for `ready` and
for a fresh login (`ImportDatabaseLogins::needsLogin`); `AdvanceImportRuns` calls `beforeTick` outside the lock
between steps; `CopyLatestData` opens a login first; `ImportDataTasks` passes the profile and checks
`supabaseImports` ("Update launchroomd on … first: copying a Supabase project needs a newer release there.").

Dev: `dev/import-sources/replay/server.py` (supabase kind, POST, lazy `{supabase}` rewrite), `replay/rewrites.json`,
`compose.yml` service `supabase-db` (profile `supabase`), `supabase/seed.sh`, Makefile `up-import-supabase` /
`down-import-supabase` (+ shellcheck list), `deploy/pins.env` `LR_SRC_SUPABASE_POSTGRES_IMAGE`, README section.
The UI driver for the e2e is in `dev/screenshots/imports-p3s/` (git-ignored, like imports-int).

Docs: docs/25 §2.4 and §9, docs/17 §3.5 (import contract on the template's service keys), site pages above.

## launchroomd (feature `supabaseImports`)

`DbImportSpec.Profile` (`profile: supabase`; postgres only, no targetDatabase, url source only), announced with
`dataTransfer`. Code in `daemon/internal/backup/supabase.go` (+ tests, `internal/state/transfer_profile_test.go`,
`test/integration/supabase_import_test.go`). The probe retries 6× 5 s (pooler password propagation), then picks
the role the dumps read as (the login itself if BYPASSRLS, else `supabase_read_only_user`, else `postgres`; none:
refused, never a dump that misses rows). One psql stream `BEGIN`, clear block (replace), roles (CLI filters,
idempotent CREATE ROLE), `SET ROLE postgres` + schema (CLI sed rules, pg_attver dropped), extras (auth/storage
policies, user triggers on auth/storage), `session_replication_role = replica`, data (internal COPY blocks fitted
to the target's columns, missing tables skipped with warnings), `COMMIT` only after every source read succeeded.
Signs in as `supabase_admin` (the template's POSTGRES_PASSWORD): `postgres` can't write storage-api's tables.
Docs: docs/14 §12.3, docs/03. Fixtures `dev/import-sources/data/supabase-platform.sql` and `supabase.sql`.

## Tests run

- Pest: `SupabaseReaderTest` (13), `SupabaseImportRunTest` (3), plus ImportPlanner, ImportPlannerEnvironments,
  ImportRunEngine, ImportPages, ImportApi, ImportSources, ImportSecrets, ImportModels, ProjectImportTask,
  Vercel/Netlify/Render/Coolify/Dokploy readers, DevApiHosts, Arch, Blueprints, Templates, Vocabulary,
  BackupContract: all green. Pint, Rector, PHPStan (changed files) and tsc green.
- launchroomd: `make test-daemon` (backup, state), `make lint-daemon` (backup, state, cmd, integration) 0 issues,
  `TestSupabaseImport` (ITEST=p3s) green. One failure not from P3S: `TestDownloadRemoteRefusals/server_stops_sending`.
- UI e2e (dev, `dev/screenshots/imports-p3s/`): connect with the replay token, discovery (1 project, paused one
  warned), choose, review (2 value questions answered Leave empty), start: done. The template's deploy on the dev
  fake server did NOT finish while I watched: the dev Docker engine was overloaded (container create timeouts),
  Postgres started after Auth/Storage/Realtime/Meta had already failed for lack of it; one Retry was in progress
  at hand-off (run `irn_01M97XTWS8N7GVC3AW6NANAVHD`). So the restore through the UI, sign-in as
  ada@example.com / Dev-supa-pass-1 and the RLS query through PostgREST are NOT verified end to end in dev; the
  restore itself is verified by `TestSupabaseImport` against real supabase/postgres containers. To finish: retry
  failed items on that run until the project is ready, watch reach/copy/verify, then `POST <gateway>/auth/v1/token?grant_type=password`
  with the fixture anon key and `GET <gateway>/rest/v1/todos` with the returned token (expect 3 rows for ada).
- Observed: the template's services don't wait for `db` to be healthy on a slow host (depends_on order only);
  a Retry fixes it. Possibly worth a template/startup-order follow-up.

## Unverified

- No live Supabase account: fixtures follow the Management API reference (`api.supabase.com/api/v1-json`, read
  2026-12-07). Whether Supavisor takes `<login role>.<ref>` for the CLI login role (the CLI swaps the user into the
  pooler connection string; we add `.<ref>` as for `postgres.<ref>`), whether `read_only: true` roles can SET ROLE
  `supabase_read_only_user` (launchroomd falls back to `postgres` membership and refuses without a BYPASSRLS role),
  how long the login lives (`ttl_seconds`; we open one per step), and whether `/config/auth` returns secrets (we
  treat SMTP and provider secrets as unreadable either way).
- `smtp_port` may come back as a number; `V::string` accepts both.
- Copy latest data on the template's `db` (an image service) holds its dependents (Auth, REST, Storage, …): not
  exercised end to end.

## Requests

- Integration pass: full gates (Pest, PHPStan, daemon lint/tests, integration with the new `TestSupabaseImport`).
- Object storage workstream: Supabase Storage files are the first customer; `storage.objects` rows are already in
  place, files belong at storage-api's file backend (`/var/lib/storage/<tenant>/<bucket>/<name>/<version>` on the
  `storage` service's `files` volume).
- P3R: §2.4 in docs/25 may collide with your section numbering; renumber freely.
