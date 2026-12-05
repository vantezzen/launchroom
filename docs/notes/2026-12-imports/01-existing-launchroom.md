# Imports research 01: what launchroom already has

Inventory of everything a "project imports" feature (bringing projects from other platforms: config, variables, databases with data, domains, crons; one project, several, or a whole org) would build on or must reuse. State of `main` at 21da30e (2026-12-05). Paths are relative to the repo root; dashboard classes are under `dashboard/app/`.

Brand rule reminder: no competitor names in UI or user docs (memory: brand voice). The user guide talks about "your old platform". Vision doc 01 names other platforms only as lessons for contributors.

---

## 1. Existing import paths

### 1.1 One common target: `ProjectBlueprint` (D44, docs/17 §1)

- `App\Data\Blueprints\ProjectBlueprint { version: 1, name, services: BlueprintService[], sharedVariables }`. `BlueprintService` fields: `key` (slug), `name`, `kind` (`app | image | database | worker`; **no cron**), `logo`, `image`, `build {context, dockerfile?, target?}`, `database {engine, version, flavour?}`, `parent`, `port`, `public`, `domain` (one custom domain), `entrypoint`, `startCommand` (argv), `healthcheck`, `scaling`, `capabilities`, `volumes`, `variables {key, value, secret}` in launchroom syntax (`${{ secret(32) }}`, `${{db.DATABASE_URL}}`), `connections {to, style}`, `notes`, `files` (config files, D65), `provides` (connection variables, D65).
- Validation: `App\Support\Blueprints\BlueprintValidator` (pure; grammar, kinds vs sources, argv limits ≤ 256 items of ≤ 4 KiB, mount paths, capability allow-list, references point at keys).
- Apply: `App\Actions\Blueprints\ApplyBlueprint` (one transaction, only through user Actions: `AddService`, `UpdateServiceSettings`, `AddServiceVolume`, `CreateConnection`, `CreateVariable`, `AddDomain`; next free slug + reference rewrite; Public/App/Data column layout). `CreateProjectFromBlueprint` wraps it for new projects; `DeployEnvironment` deploys unless **Create without deploying**.
- Notes: `BlueprintNote {kind translated|ignored|refused|warning, field, line, message}` (`App\Enums\BlueprintNoteKind`), rendered by `features/blueprints/note-list.tsx`. This is the existing "line by line what became of your config" pattern, directly reusable for import previews.
- **Only one project, one environment (production) per blueprint.** Nothing creates several projects at once.

### 1.2 Compose import (D44, docs/17 §2)

- Routes (`routes/blueprints.php`): `GET projects/new/compose`, `POST projects/-/compose/preview` (pure, nothing stored), `POST projects/compose`. Controller `Http/Controllers/Blueprints/ComposeImportController.php`, Action `Actions/Blueprints/ImportCompose.php` (re-parses; preview never trusted).
- Parser `App\Support\Compose` (pure): `ComposeYaml` (≤ 256 KiB, ≤ 64 aliases, ≤ 20 000 nodes, depth ≤ 32, line index), `ComposeInterpolation` (full Compose rules; env values become project shared variables `${{shared.NAME}}`; secret-looking unknowns generated), `CommandLine` (argv tokenizer, shell syntax refused), `ComposeTranslator` (allow-list table docs/17 §2.3, `suggestedName()`). Sources: paste/upload, or a repository + branch (reads `compose.yaml|yml`, `docker-compose.yaml|yml` via the provider file API; `env_file` read from the branch).
- Well-known DB images become managed databases (postgres, mysql, mariadb as container by default, redis, valkey, mongo, clickhouse, bitnami/alpine variants, pgvector/postgis as flavours); repeated credentials become references; bind mounts refused or converted to empty volumes; host access refused; Traefik labels become "domains to add".
- UI: `pages/projects/new-compose.tsx` (765 lines), `features/blueprints/blueprint-canvas.tsx`.

### 1.3 Templates (D44, D65, D70, D106, D117)

- 18 YAML templates in `dashboard/resources/templates/` (schema `launchroom.template/v1`): django-postgres-celery, ghost, gitea, laravel-mysql-redis, listmonk, meilisearch, metabase, n8n, nextjs-postgres, plausible, pocketbase, postgres-pgvector, postgres-postgis, rails-postgres-sidekiq, supabase (8 image services, self-hosted 0.8.3), umami, uptime-kuma, versitygw (S3-compatible storage).
- Compiled by `App\Support\Templates\TemplateCompiler` through the Compose translator in strict mode; `make lint-templates`. `repositories:` lets a pasted upstream URL recommend the template (D70). `${generate:…}`, `${service.<key>.url}`, `${input.<id>}` expressions.
- Actions `CreateProjectFromTemplate`, `AddTemplateToEnvironment` (catalog on the canvas, staged); controllers `TemplateController`, `CatalogController`; UI `pages/projects/templates.tsx`, `features/templates`. `App\Queries\TemplateRoom` says whether it fits the roomiest server.

### 1.4 Config as code `launchroom.json` (D45, docs/18)

- Strict JSON, committed schema (`protocol`/site `public/schema/launchroom.v1.json`, served by `ConfigSchemaController`), own position-tracking parser (`App\Support\ConfigAsCode\JsonDocumentParser`), `ConfigSchema` (opis), `ConfigFileValidator`.
- Shape: `services.<slug>` with `kind` (`app | image | database | worker | cron`), `rootDirectory`, `image`, `engine`/`version`, `of`, `branch`, `enabled`, `build`, `deploy` (incl. `schedule {cron, timeZone}`, `commands`, `healthcheck`, `releaseCommand`, `seedCommand`), `scaling` (incl. `placement`), `variables` (literal, references, generators, or `{ "secret": true }`), `domains` (`"host"` or `{hostname, redirectTo}`), `volumes`, `connections`; `environments.<slug>` and `previews` overrides.
- Limits: file ≤ 256 KiB, nesting ≤ 16, ≤ 100 services, ≤ 200 variables/service, ≤ 20 domains and ≤ 10 volumes/service.
- It is an **overlay on an existing environment**, read from the repository at the deployed commit (`ConfigFileReader` → provider `fileAtRef`), applied as staged changes (`StageConfigFile`, `ApplyConfigFile`, `ApplyConfigFileOnPush`, `ApplyPreviewConfigFile`, `DryRunConfigFile`, `SyncConfigFile`). It does **not** create projects ("start a project from a repository's launchroom.json" is a roadmap item, docs/12). Has its own applier, not `ApplyBlueprint`.
- Export: `ConfigExporter` / `ExportEnvironmentConfig`, round-trip tested; UI Settings → Config file → Download; API `GET /environments/{e}/config`, `POST …/config/validate`, `POST …/config/diff` (dry run), `GET …/config/status`; CLI `launchroom config pull|validate|diff`. Never secret values. Doesn't manage shared variables, preview DB strategies, triggers, allow/deny lists, backup schedules (docs/18 §11).
- Table `environment_config_files`; `projects.settings.configFile`.

### 1.5 Git repository import ("New project", D70, D117, docs/08 §13)

- Routes (`routes/projects.php`): `GET projects/new` (`ImportController@create`), `GET projects/-/inspect`, `GET projects/-/plan-preview`, `POST projects/import`, `GET|POST projects/-/public-repository` (check / add public URL), `GET projects/-/image`, `POST projects/image`.
- Inspect: `App\Services\Projects\RepositoryInspector` (file list via provider; `RepositoryLayout` finds monorepo apps; reads `.env.example` keys; `DatabaseSuggestions` from `DB_CONNECTION` / URL schemes) → `RepositoryInspectionData {repository, branch, apps: InspectedAppData[] {rootDirectory, name, runtime, selected, envExample, envKeys}, databases: SuggestedDatabaseData[], complete}`. Plain git: no file API, inspection empty and detection happens in the plan task.
- Plan preview: daemon `plan` task (clone + Railpack plan) per app, "we detected…" (docs/04 §4): framework, commands, port, unset variables grouped Required/Common/Optional, `requiredSecrets`, volume suggestions, processes.
- Create: `App\Actions\Projects\ImportRepository` with `ImportRepositoryData {name ≤ 100, repository, branch, apps (1–12) ImportAppData {name, rootDirectory, port, framework, processes ≤ 6 ImportProcessData {name, command argv}, secrets ≤ 8 (SensitiveParameter), variables ≤ 100 ImportVariableData {key, value, secret}}, databases ≤ 6 ImportDatabaseData {engine, name, connectTo}, deploy}`. One transaction: project, apps, databases, connections (framework-aware names), secrets and `.env.example` values as production variables.
- Image: `ImageInspector` (registry read, `ExposedPorts`), `ImportImage` (`ImportImageData`).
- Public URL: `PublicRepositoryUrl` grammar, `PublicGitRemote` (smart HTTP ls-refs), `CheckPublicRepository`, `AddPublicRepository` (plain `git` connection, `auth_method=none`), `ConnectedRepositoryLookup` (a URL the team's connections already reach resolves through them).
- Limits: public-URL imports have no file API, so no `.env.example` inputs.
- UI: `pages/projects/new.tsx` (1161 lines), `features/new-project/*` (`new-project-start.tsx`, `repository-url-field.tsx`, `repository-list.tsx`, `env-example-inputs.tsx`, `database-picker.tsx`, `detected-port.tsx`, `import-plan-asks.tsx`, `image-import.tsx`, `start-cards.tsx`, `no-server-notice.tsx`).

### 1.6 Builder detection and presets (D6, D48, D88, D132, docs/04 §2–4)

- Order: explicit choice → Dockerfile/Containerfile → launchroom preset + Railpack → plain Railpack → opt-in AI-generated Dockerfile (D48, `Actions/Dockerfiles/*`). Never silently switches.
- Presets (Go, `daemon/internal/build/presets`): Next.js (adapter `@vantezzen/launchroom-next-adapter`), Auth.js, Nuxt, SvelteKit, Astro, React Router/Remix, TanStack Start, Angular SSR, Gatsby, Static SPA, Laravel, Symfony, plain PHP, Django, FastAPI/Flask/Litestar, Rails, Phoenix, JVM/Spring, .NET, Rocket, Node servers/Bun/Deno/Go, monorepos (pnpm/yarn/npm/bun workspaces, Turborepo, Nx).
- Preset outputs that matter for imports: suggested processes (workers/crons), release command, health path, `generatedSecrets` (APP_KEY, SECRET_KEY_BASE…, D86), `requiredSecrets`, `envAliases` (APP_URL ← PUBLIC_URL…), `volumeSuggestions`.
- Build settings: builder `auto|dockerfile|railpack|static`, `dockerfilePath`, `installCommand`, `buildCommand`, `railpackVersion`, `watchPaths`, root directory, Dockerfile `target`, no-cache (D132). Eject = download `railpack.json`.
- `Procfile` is read only as a fact (hibernation scheduler scan, `daemon/internal/build/schedulers.go`), not translated into workers.

### 1.7 Variables bulk paste / `.env` import (docs/06 §3.4)

- `App\Support\Variables\EnvFileParser` (dotenv without interpolation; refuses a file with syntax errors as a whole; suggests types from key patterns and value shapes), `EnvFileWriter`.
- Actions: `PreviewEnvImport` (no storage, values never returned), `ImportVariables` (targets; existing keys updated, rest created), `ApplyRawVariables` (raw editor replaces the env's rows, splits multi-target rows), `ExportEnvironment` (resolved env for `env pull`/`run`). Controllers `Variables/VariableImportController`, `RawVariablesController`.
- Secret-by-name rule `VariableType::suggestFor` (`*_KEY`, `*_SECRET`, `*_TOKEN`, `*PASSWORD*`, `*_DSN`); all writes go through `VariableStore::write()` + `SecretExposureGuard` (production-vs-preview rule, browser-inlined keys can't be secret).
- API/CLI: single-variable create/update/delete (`env:write`), `launchroom env set KEY=VALUE…`; no bulk `.env` endpoint in the API.

### 1.8 "Import from X"

- Nothing platform-specific exists in code: no API clients for other platforms, no parsers for their config files (`vercel.json`, `netlify.toml`, `Procfile` processes, `app.json`, `railway.json`, `fly.toml`, `render.yaml`, Coolify/Dokploy exports). The Supabase template is self-hosted Supabase, not a cloud project migration.
- The closest thing is the user guide `site/content/docs/migrate/from-another-platform.mdx` (manual, §8).

---

## 2. Databases

### 2.1 Engines and flavours (docs/04 §10, D47, D132)

- `App\Enums\DatabaseEngine`: `postgres`, `mysql`, `redis`, `valkey`, `mongodb`, `clickhouse`. Drivers in `App\Drivers\DatabaseEngines\*` (`DatabaseEngineDriver`, `DumpImport`, `ConnectionPart`, `DriverVariable`, `ConfiguredImages`).
- Versions (`config/launchroom.php` `database_engines`, digest-pinned): Postgres 18/17/16; MySQL 8.4 only (MariaDB only as a plain container, managed MySQL offered); Redis 7; Valkey 8; MongoDB 8.0/7.0; ClickHouse 26.8/26.3.
- Flavours `App\Enums\DatabaseFlavour`: `pgvector` (pg16-18, multi-arch), `postgis` (16-18, amd64 only; `FlavourAvailability`, placer restricts). Other Postgres extensions (timescale, pg_cron…) are not available.
- Credentials: generated per environment by the driver as ordinary variables (`POSTGRES_PASSWORD = ${{ secret(32) }}`, `DATABASE_URL` reference template). Databases are private, one replica.

### 2.2 Creation and placement

- `AddService` / `CreateService` (kind database) via canvas, blueprint or import. The scheduler places it; its volume pins it to that server afterwards. Clean typed stops (D42).
- **Import before first deploy** (docs/14 §12.9): `PrepareDatabaseForImport` starts only the database as a `prepare_import` deployment (lease `prepared_until`, 10 min, refreshed by the sheet), `EndDatabasePreparation` stops it; first real deploy finds the data. `App\Services\Transfers\DatabasePreparations`. This is exactly the "create without deploying, then load data" path imports need.

### 2.3 Backups and restore (D19, D25, D31, D34, D95–D99, docs/14)

- restic (bundled in launchroomd) to **S3-compatible destinations only** (team-level `backup_destinations`, instance-level for the control plane). Database backups = engine dump streamed from `docker exec` into `restic --stdin` (`postgres.dump`, `mysql.sql`, `redis.rdb`, `valkey.rdb`, `mongodb.archive`, `clickhouse.zip`). Volumes = tar via never-started helper.
- Restore: as a new service (default) or in place (typed confirm, safety snapshot `TakeSafetySnapshot`, dependents held by `RestoreHolds`). Swap after restore (`SwapRestoredService`). Redis/Valkey restore not supported (backup only).
- Restore sources: only snapshots in a configured destination tagged by launchroom (UI built from `restic snapshots --json` filtered by tags). A destination can adopt an existing restic repository password ("Use an existing repository password"), but restore lists need launchroom's tags, so foreign restic repositories are not a restore source.
- Models: `Backups/BackupDestination`, `BackupRun`, `BackupSchedule`, `RestoreRun`, `BackupVerification`, `WalArchive`, `DeletionRequest`. Actions: `StartRestore`, `AdvanceRestores`, `StartBackupRun`, etc.

### 2.4 PITR (D34, docs/14 §10)

- Postgres 15+ only, `basic_archive` into `<volume>/launchroom-wal`, launchroomd ships WAL to restic every 30 s, base backups via `pg_basebackup`. Restore to a time as new or in place (`restore` task kind `base_backup`). Not available as an import source.

### 2.5 Import and export (D55, docs/14 §12): the main data engine for imports

| Subject | From file | From URL | Export |
|---|---|---|---|
| Postgres | `pg_dump -Fc`, plain SQL (`.sql`, `.sql.gz`) | `postgres://`, `postgresql://` | `.dump` |
| MySQL | mysqldump/mariadb-dump SQL (`.sql`, `.sql.gz`) | `mysql://`, `mariadb://` | `.sql.gz` |
| MongoDB | `mongodump --archive` (gz either way) | `mongodb://`, `mongodb+srv://` with database | `.archive` |
| ClickHouse, Redis, Valkey | no | no | `.zip`, `.rdb` |
| Volumes | `.tar`, `.tar.gz`, `.zip` | no | `.tar.gz` |

- **Transfers** (`data_transfers`, `dtr_`, model `Transfers/DataTransfer`): 8 MiB chunks, resumable (`PUT …/chunks/{n}`, browser remembers id in localStorage, CLI in `~/.config/launchroom/uploads.json`), per-chunk SHA-256 + file digest over chunk digests, encrypted at rest (XChaCha20-Poly1305 per-transfer key wrapped by KEK), stored under `LAUNCHROOM_TRANSFERS_PATH`; disk must have size + 1 GiB free; upload kept 24 h after last use; swept by `launchroom:transfers:sweep`.
- **Import runs** (`data_import_runs`, `imp_`, `ImportRunStatus`: `waiting_for_safety_backup → holding → importing → succeeded | failed | cancelled`): `StartImport`, `AdvanceImports` (tick `launchroom:transfers:tick` + events), `CancelImport`, `FailStuckImports`, `InspectImportTarget`. Holds via `App\Services\Holds\Holds` (`HoldSource` per workflow; import/restore/move holds win over deployments). Export runs `data_export_runs` (`StartExport`, `CreateDownloadLink`, one-use 5-minute `lr_dl_` links).
- **URL sources**: sealed to the target server + pre-generated task id at submit (`sealed_source`, `$hidden`), never readable again; launchroomd pipes the source's dump tool into the restore in a throwaway `lr-import-<random>` container on the DB's environment network (firewalled like a workload). The source must be reachable from that network: private/mesh addresses blocked (`LR_FIREWALL_ALLOW_PRIVATE` to allow). "Check connection" = `db_import` mode `inspect`.
- launchroomd side (`daemon/internal/backup/sniff.go`, `importfilter.go`, `importarchive.go`): format and versions read from the file; newer dump into older major refused naming both; MySQL DEFINER/GTID filtered; `ALTER OWNER`/`GRANT` skipped; multi-database dumps refused; `replace` drops and recreates; volume archives converted entry by entry (no traversal, bomb guard 100x or 1 GiB), re-encoded by dockerd-guard (R35).
- Typed tasks (feature `dataTransfer`, local switch `LR_DATA_TRANSFERS`): `db_import` (`inspect`/`import`, engine `postgres|mysql|mariadb|mongodb`, source `file: TransferRef {id, sizeBytes, chunkBytes, chunks, sha256}` or `url` sealed `SOURCE_URL`, `replace`), `volume_import` (`replace|merge`, `stripComponents`, `owner`), `db_export`, `volume_export`. One attempt for imports, deadline 6 h (`launchroom.transfers.task_timeout_seconds`), heavy-backup slot. Daemon fetches chunks via `GET /daemon/v1/transfers/{dtr}/chunks/{n}` (signed), limiter 1,200/min/server. Schemas in `protocol/schema/v1/task.json` (`DbImportSpec`, `VolumeImportSpec`, `DbExportSpec`, `VolumeExportSpec`) and `task-completion.json`.
- Web routes `routes/transfers.php` (`ServiceTransfersController`, `TransferController`, `CopyController`, `DownloadController`); API `/api/v1` ability `data:transfer` (transfers, chunks, complete, imports, exports, links, downloads); CLI `launchroom db import <svc> <file> [--replace] [--keep-apps-running]`, `db export`, `volume export`.
- Permissions: `backups.manage` (owner/admin), audited `data.import_*`, `data.export_*`.
- UI: `features/data-transfer/import-sheet.tsx` (1001 lines; steps Source / Target / Review; upload with progress, speed, resume), `move-data-section.tsx`, `upload.ts` (chunked browser upload + SHA-256 fallback), `api.ts`.
- **Limits** (docs/14 §12.8): file must fit on the control-plane disk (and again on the target server); one database per dump; no PITR downloads; no Redis/Valkey/ClickHouse import; no volume import from a URL; no import from S3/object storage URLs; a URL import is a one-shot dump, no continuous replication.

### 2.6 Copy data between environments (D110, docs/14 §14)

- `data_copy_runs` (`cpy_`, `CopyRunStatus` `exporting → importing → succeeded | failed | cancelled`), `StartCopy`, `AdvanceCopies`, `CancelCopy`, `CopyPlanner` checks (same service, engine family, version, fork previews refused, stopped refused). Source point: latest backup, specific backup, or fresh dump. Chains export → import with replace + held dependents. Postgres, MySQL/MariaDB, MongoDB, volumes. Web only (API/CLI `launchroom db copy` is backlog), no data masking yet. Permissions R46.
- UI `features/data-transfer/copy-sheet.tsx`, `copy-run.tsx`. Activity kind `copy`.
- Preview "clone from another database" (D14, docs/14 §6): restore of latest backup into a preview DB, size guard `teams.settings.previewCloneLimitMb` (default 1024 MB), optional sanitize argv.

### 2.7 Temporary / external access (D61, D67, docs/03 §12)

- `access` task: listener on a random port in `LR_REMOTE_ACCESS_PORTS` (40100–40199), requester's IP allow-list, hard cap ≤ 4 h, idle 15 min; Postgres and Redis/Valkey only (temporary role, read-only default, TLS per access). SFTP into a volume (D67). Not usable for MySQL/MongoDB/ClickHouse. Never a permanent public database (R27).
- Data tab / console sessions over Reverb (D35, `session` task).

### 2.8 Data size limits summary

- Transfers: control-plane disk (size + 1 GiB), target server disk; 6 h task deadline; 8 MiB chunks (10 GB ≈ 1,250 requests); volume archive bomb guard. Preview clones 1024 MB default. Move plan downtime estimate `45 s + 2 × size / 20 MB/s`; copy estimate `30 s + 1 min per 1.5 GB`.

---

## 3. Server moves as a data engine (D56, D103, D104, docs/14 §13)

- Models `Moves/ServerMove` (`server_moves`, `smv_`, `ServerMoveStatus` `running → ready → completed`, cancelling/cancelled), `Moves/ServerMoveItem` (`server_move_items`, `smi_`: `kind` `MoveItemKind` `stateless | dump | files`, `position`, `status` `MoveItemStatus`, `failed_step`, `message`, `expected_bytes`, `copied_bytes`, `deployment_id`, `prebuild_deployment_id`, `backup_run_id`, `transfers` per volume `{volume, backup, export, import}`, `attempts`, `stopped_at`, `cutover_at`), `Moves/ControlPlaneMove` (`control_plane_moves`).
- Planner `App\Services\Moves\MovePlanner` (blockers, warnings, DNS records to change with `DnsCheck` live checks; DNS never changed by launchroom). Actions `StartServerMove`, `AdvanceServerMoves` (tick `launchroom:moves:tick` every 15 s + `AdvanceServerMovesJob` on task/deployment completion), `RetryMoveItem`, `StopMoveItem`, `CancelServerMove`, `RetireMovedServer`, `PrebuildForPlatform`; control plane: `StartControlPlaneMove`, `ClaimControlPlaneMove`, `PrepareHandover`, `StartHandover`, `CompleteHandover`, `TakeOverControlPlane`, `FinishMoveChecklist`; receiver `Http/Controllers/Moves/MoveReceiverController.php`; `install.sh --move`, `./launchroom move continue`.
- How data moves: stateful item steps `pending → building? → backing_up? → stopping (MoveHolds) → exporting (db_export / volume_export live) → cutover (placements + volume rows switch) → preparing (redeploy empty DB, or declare volumes via feature preparedVolumes) → importing (db_import / volume_import from the same transfer, DaemonTransfers::readable) → starting`. Logical dumps for Postgres/MySQL/MongoDB (cross-arch safe), tarballs for Redis/Valkey/ClickHouse and app volumes. Rollback keeps the untouched source volume. Shared builders `App\Services\Transfers\TransferRuns`.
- Relevance for imports: the item model (one row per service with kind, position, status, failed step, bytes, retry/stop) and the progress UI are the best existing template for a multi-service import run. But **both ends must run launchroomd** (source drains in launchroom's scheduler); it cannot pull from a non-launchroom host, and AGENTS.md rule 2 forbids SSH/rsync. A foreign source can only feed data in through D55 (uploaded file or a reachable connection URL).

---

## 4. Domains and DNS (docs/05 §5, D43, D47, D57, D126, D127, D128)

- Model `Domain` (`domains`, unique hostname install-wide, first come first served, no ownership verification). Actions `AddDomain(instance, hostname, actor, redirectTo?, withWww, redirect?)` (one hostname per call; `withWww` adds the `www` redirect in the same transaction), `RemoveDomain`, `VerifyDomain`, `SetWwwRedirect`, `UpdateDomainRouting`, `SetDomainHsts`, `RetryCertificate`, `ApplyDomainRoutes` (domain changes apply immediately, outside staged changes; new services keep them for the first deploy).
- Verification: `PublicDnsResolver` (UDP to 1.1.1.1/8.8.8.8), `DnsCheck` (`ok|proxied|mismatch|missing|unknown|error`), `EdgeReachability` (signed `/.well-known/launchroom/check/<nonce>`), `DnsZoneResolver` + `App\Enums\Domains\DnsProvider::fromNameserver` (zone and DNS host detection for provider-specific steps), background `launchroom:domains:verify`. Records shown: CNAME to generated hostname (with platform domain) or A/AAAA.
- Certificates: Caddy on-demand TLS for custom domains (ask answered by local launchroomd), DNS-01 wildcard only for the platform domain via a configured DNS provider (Cloudflare, Hetzner, Route 53, DigitalOcean, Porkbun, deSEC, Gandi, OVHcloud, netcup; credentials in `ingress_credentials`, read-only verify). Cert status reported per host (`domains.cert_*`, failure kinds).
- Routing per domain (typed, R49): redirect to URL (301/308, keepPath), www redirect, second port, response headers (≤ 32), IP allow-list (≤ 64), path rules to other services (≤ 16), environment protection with exceptions. Per-path redirect rules were rejected for now (D126). Custom wildcard domains (`*.customer.com`) don't exist (gap B15 in docs/notes/2026-11-ux-sweep/06-gaps.md; `Hostname` grammar has no `*`).
- Bulk: no bulk-add UI or API. Bulk paths that exist: `launchroom.json` `domains` (≤ 20 per service), blueprint `domain` (one per service), API `POST …/services/{s}/domains` one at a time (`domains:write`). launchroom never edits DNS records (only reads); the DNS provider token is used by Caddy for ACME only.

---

## 5. Services, processes, crons, volumes, health, build, environments, variables

- **Kinds** (`App\Enums\ServiceKind`, docs/04 §1): `app` (git), `image`, `database`, `worker` (parent app's image, own command), `cron` (parent app's image, `deploy.schedule {cron 5-field, timeZone IANA}`, D51; macros stored expanded and `timeoutSeconds` 60 s–24 h, Run now, D131; `cron_runs` history; `App\Support\Cron\CronGrammar` mirrors `daemon/internal/cronexpr`). Without a schedule a cron runs continuously. Missed runs are not caught up. **Blueprints have no cron kind** (roadmap: "Cron services in blueprints").
- Workers/crons share the parent's build and inherit its variables and connections (D101). Image services: any public registry (D129) or private registry credentials (D91, `registry_credentials`, envelope-encrypted).
- **Volumes**: named Docker volumes owned by a service, mount path rules (no host paths, R4), shared between services of an environment (D73), staged mount-path changes (D66), backed up by default (D97, live or pause consistency), SFTP access (D67). Actions `AddServiceVolume`, `AttachServiceVolume`, `UpdateServiceVolume`, `DetachServiceVolume`, `RemoveServiceVolume`. Models `Volume`, `VolumeMount`.
- **Health checks**: `HealthcheckSettings` http/tcp/none, path, expectStatus, start period, interval, timeout, failure threshold, restartAfterSeconds; probed from outside (Host = primary domain, D88). Probation + auto rollback in production (D89).
- **Runtime options**: entrypoint, capabilities (allow-list), shm, tmpfs, user (D130), stop signal/timeout, config files (D65), replicas/CPU/memory caps (D72), placement labels.
- **Environments** (`environments.kind` production/persistent/preview, `base_environment_id`, `triggers {branch, tagPattern, pullRequests}`): `CreateEnvironment` + `CopyEnvironmentIntent` (settings, empty volumes, fresh DB credentials, variables with fresh generated values). Staged changes and revisions (D13, D24, `environment_revisions`). Compare & promote (D20, `Actions/Promotions`). Protection (D128).
- **Previews** (D14, D28): per-PR environments, DB strategies empty + seed command or clone from backup; fork rules R20.
- **Variables** (docs/06 §3): precedence system < project shared (opt-in) < connection-injected < app's (for processes) < service targeted at env < preview branch override. Types `config`/`secret`. **Shared variables are project-level only** (`${{shared.KEY}}`); team-wide variable groups don't exist (gap B14). References `${{KEY}}`, `${{svc.KEY}}`, `${{shared.KEY}}`, environment-relative, broken references block deploys. Generators `secret(n)`, `secret(n, enc)`, `uuid()`, `jwt(role, KEY)`. Build vs runtime exposure automatic (NEXT_PUBLIC_*, VITE_* …). System variables (`PUBLIC_URL`, `DOMAIN`, `PRIVATE_URL`, `PORT`…) and framework aliases. Storage envelope-encrypted per project DEK (AD `var|team|project|row|version`).
- **Connections** (`connections` table, `CreateConnection`/`DeleteConnection`): canvas edge with `style` `url | laravel | parts` and `mode` private/public; injects connection-owned reference variables (`DB_HOST=${{postgres.PGHOST}}`, `DATABASE_URL`, `REDIS_URL`…); services can declare `connection_variables` (D65). Database engine exports `DATABASE_URL` + parts. Connected DBs add PHP drivers to Railpack builds (D71).

---

## 6. Secrets handling and long-running jobs

### 6.1 Rules that apply to third-party tokens

- R13 envelope encryption: KEK (`LAUNCHROOM_KEK`, a file) wraps per-row or per-project DEKs, XChaCha20-Poly1305 with associated data. Infrastructure secrets already stored this way: GitHub App keys, git connection tokens (`git_connections.access_token/refresh_token/oauth_client_secret/ssh_private_key`, per-row DEK, context `git_connection:<id>`), DNS provider tokens (`ingress_credentials` purpose `dns_token`), S3 credentials and restic passwords (`backup_destinations`), registry credentials (`registry_credentials`, `rgc_`), alert channel URLs, audit sinks, the AI provider key (D48), transfers in flight. `App\Services\Crypto\SealedColumns::MODELS` must list every table with a `wrapped_dek` (test enforces), so `launchroom:keys:rotate-kek` rewraps it.
- R12 `$hidden`, Data whitelists, reveal endpoints with policy + audit; R16 `#[\SensitiveParameter]`, log masking, audit never holds values; R5 every outbound request to a user-influenced URL goes through `SafeHttpClient` (scheme allow-list, resolve once and pin, no private ranges, no redirects, size/time limits; owner-only LAN override). A platform API client for imports must follow R5 (fixed API hosts, like `DnsProviderVerifier`).
- Sealing to daemons (R14, docs/03 §7.2): secrets reach launchroomd only sealed to its X25519 key per task at lease time (`TaskEnv`), e.g. `SOURCE_URL` for URL imports. Pattern to reuse for any credential a daemon needs during an import.
- Patterns for user-pasted credentials: OAuth with PKCE + refresh under a cache lock for GitLab/Gitea (`git_oauth_states`, docs/19 §4.1), access tokens as a fallback, write-only secret fields in forms (empty keeps the stored value), read-only verify call before saving.
- API tokens (D36, D113): team-bound Sanctum tokens, abilities (`read`, `deploy`, `env:read`, `env:write`, `secrets:read`, `domains:write`, `data:transfer`, `run`, `fix`, `update`); "Full access" includes later abilities; never grants servers/members/backups permissions. A new ability (for example `projects:import`) would be needed for API-driven imports.

### 6.2 How multi-step work is modelled

- **Status enums own transition tables** (`App\Enums\Contracts\HasTransitionTable`, `Enums/Concerns/HasTransitions`, model trait `HasStatusTransitions`, D78).
- **Deployments** (docs/04 §6): `deployments` + persisted `deployment_steps` (`DeploymentStepName`, `DeploymentStepStatus`), state machine `queued → building → releasing → rolling_out → health_checking → ready → routing → active`, event-driven `AdvanceDeployment` under a row lock, `DeploymentFactory` is the only constructor (purpose `release | prebuild | prepare_import`, D77), failure classes + explanations (`FailureExplanations`, one-click fixes).
- **Workflow runs advanced by ticks + completion events**: backups (`launchroom:backups:tick`), transfers/imports/copies (`launchroom:transfers:tick`, `AdvanceImports`, `AdvanceCopies`, events `ImportRunFinished`, `ExportRunFinished`), moves (`launchroom:moves:tick` 15 s), app updates, previews. `DaemonTaskFinished` listener syncs runs immediately. Long jobs on the `redis-long` lane (docs/10 §2 rule 4a).
- **Daemon tasks** (`daemon_tasks`, `DaemonTask`, `DaemonTaskStatus`): leases, heartbeats with a `progress` summary, `::progress::` JSON lines in task logs (phase, bytes, totalBytes, percent) for backup/restore/verify (docs/14 §7).
- **Holds** (`App\Services\Holds\Holds`, `HoldSource` per workflow, `HoldBlocker`) for stopping dependents during data loads.
- **Realtime**: Reverb channels (`routes/channels.php`, `App\Broadcasting\Channel`): Environment, Deployment, TeamServers, TeamSecurity, TeamBackups, Member, User; events `CanvasChanged`, `DeploymentStatusChanged`, `HoldChanged`, `ServerStatusChanged`, `Events/Transfers/*`, `Events/Backups/*`. Front end `liveReload()` background reloads; props without events poll.
- **Activity and audit**: `App\Queries\TeamActivity` (deploys, copies, promotions, rollbacks, open alerts), audit events via `RecordAuditEvent` (hash-chained, D50).

---

## 7. Git providers (D46, D70, docs/19)

- `App\Contracts\Git\GitProvider` per `GitProviderKind`: `github` (GitHub App via manifest flow, one per team; `github_installations`), `gitlab` (OAuth + PKCE or access token, gitlab.com or self-managed), `gitea` (Gitea and Forgejo; OAuth + PKCE or token), `git` (any git server: SSH with pinned host keys + generated ed25519 deploy key, or public HTTPS). Bitbucket is backlog. Codeberg works as a public URL (or as Forgejo).
- Tables `git_connections` (`gic_`), `git_repositories` (`gir_`), `git_ref_heads`, `git_pull_request_comments`, `git_oauth_states`; services store `GitSource {provider, installationId, repositoryId, fullName, cloneUrl?, branch, rootDirectory}`.
- Resolution: `GitProviders::repository($team, $id)` (team-scoped picker rows `ghr_…` / `gir_…`), `ConnectedRepositoryLookup` maps a pasted URL to an existing connection. This is the natural hook for imported projects that name `owner/repo` on GitHub/GitLab: match to an existing connection, else ask to connect or install the app on that owner.
- File API (`fileAtRef`, `tree`) exists for GitHub, GitLab, Gitea; not for plain git.

---

## 8. Existing notes about imports and migration

- User docs (site): `site/content/docs/migrate/index.mdx` ("Moving to launchroom": move apps one at a time, then move launchroom, then add a home build server), `migrate/from-another-platform.mdx` (manual six steps with Umami as example: create without deploying from template / Compose / repository; `docker exec … env > app.env` then paste into Variables; dump with engine tools, Import data before first deploy; deploy, add volume, import files tarball; check; lower TTL then switch DNS; clean up), `migrate/move-to-a-new-server.mdx`, `databases/import-and-export.mdx`, `databases/copy-between-environments.mdx`, `projects/templates-and-compose.mdx`, `projects/supabase.mdx`, `projects/variables.mdx`, `projects/domains-and-tls.mdx`, `projects/cron-jobs.mdx`. The guide assumes shell access to the old server, i.e. a self-hosted Docker source; nothing covers managed platforms that only expose an API.
- Contributor docs: docs/14 §12 intro ("the case that drove it: moving an app such as Umami from another platform without losing its data"), docs/14 §13 (move a temporary install), docs/01 (lessons from other platforms; non-goals: full-fidelity Compose, serverless/edge functions, build-output compatibility of a specific platform), docs/12 roadmap (only data in/out items, cron in blueprints, `launchroom.jsonc`, start from a repository's `launchroom.json`, save project as template, multi-environment export).
- docs/notes: `2026-11-ux-sweep/03-first-time-flows.md` flow 53 "Migrate from another platform" (P1, docs only), flow 13 ".env import", flow 28 "import data"; `06-gaps.md` B14 team variables, B15 custom wildcard domains; `2026-11-ux-round/servers.md` P8 source → target data move drawing (PlanetScale, Neon import steps on Mobbin); `2026-11-ux-round/projects.md` New project structure research. No prior design note for platform imports.

---

## 9. UI patterns to reuse

- **Wizard**: `components/patterns/wizard.tsx` (numbered steps, one open card, earlier steps collapsed to a summary line, URL carries the step; used by add server, import repository, get started). Also `pages/servers/create.tsx`, `pages/servers/enrollment.tsx`.
- **New project flow**: `pages/projects/new.tsx` + `features/new-project/*` (hero URL field that recognises the input kind live, start cards "Other ways to start", import step with per-app cards, Detected + Override, `.env.example` inputs, database picker, plan asks, NoServerNotice, Create and deploy / Create without deploying with disabled-reason beside the button).
- **Compose preview**: `pages/projects/new-compose.tsx`, `features/blueprints/blueprint-canvas.tsx` (Public · App · Data mini canvas), `note-list.tsx` (per-service notes with line numbers, refusals first). Best fit for "here is what we found in your old project and what each part becomes".
- **Template sheet**: `features/templates` (SidePanel with What you get, Resources, fits on server, sticky action row).
- **Data import sheet**: `features/data-transfer/import-sheet.tsx` (Source / Target / Review steps, resumable upload with progress, inspection result, "What will happen" numbered list, typed confirmation), `copy-sheet.tsx`, `copy-run.tsx` (live steps), `move-data-section.tsx`.
- **Move wizard and progress**: `pages/servers/move.tsx`, `features/moves/*` (`move-plan.tsx` "Moves without downtime" / "Stops briefly", `move-progress.tsx` grouped Needs you / Moving now / Up next / Not moving / Moved with Retry and Stop, `transfer-strip.tsx`, `cutover-steps.tsx`, `dns-records.tsx` + `dns-switch.tsx` (records to change with live checks, copyable values), `move-checklist.tsx`, `move-blockers.tsx`, `typed-confirm.tsx`, `continue-command.tsx`). Best fit for a multi-project import run and its DNS cutover.
- **Steps primitives**: `components/steps/step-list.tsx`, `step-card.tsx`, `run-strip.tsx`, `step-marker.tsx`; `components/patterns/live-wait.tsx`, `option-cards.tsx`, `choice-tiles.tsx`, `callout.tsx`, `typed-confirm-dialog.tsx`, `attention-summary.tsx`, `empty-state.tsx`, `learn-more.tsx`, `sheet.tsx`, `section.tsx`.
- **Setup / onboarding**: `pages/setup.tsx`, `pages/onboarding.tsx` (Get started checklist, `OnboardingChecklist` query), DNS provider cards in Settings → Network (credential form per provider with read-only verify: a ready pattern for "connect your old platform" token cards).
- Domain dialog with live DNS check and provider-specific steps (`features/domains`).

---

## 10. Gaps for imports

1. **No source-platform connectors**: no API clients, token/OAuth storage model or verify step for any other platform; no "import source" table (a `registry_credentials`/`git_connections`-style envelope-encrypted row would be new, plus a `SealedColumns` entry and R5 fixed-host clients).
2. **No parsers for other platforms' config** (`vercel.json`, `netlify.toml`, `Procfile` processes, `app.json`, `railway.json`/`railway.toml`, `fly.toml`, `render.yaml`, Coolify/Dokploy exports). Compose is the only foreign format; the blueprint + notes pipeline is the place to add translators.
3. **Blueprint is single-project, single-environment, no cron kind, one domain per service, no environments/previews settings, no triggers/branch per environment**, and nothing creates several projects in one run. No org-level or multi-project import, no batch run model with per-project/per-service items (closest: `server_move_items`).
4. **`launchroom.json` can't create a project** and the public API has no project/service creation or config apply (only `config/validate` and `config/diff`); no API ability for imports; no bulk variables endpoint.
5. **Team-wide variables don't exist** (only project shared variables), so org-level shared env from another platform has no target (gap B14).
6. **Data**: no Redis/Valkey/ClickHouse import; no volume import from URL; no object storage import (blob stores, S3 buckets) and no managed object storage service beyond the versitygw template; no import from a foreign restic repo or another platform's backup files beyond plain dumps; URL import is one-shot (no replication/CDC for near-zero-downtime cutover, no final delta sync); source must be publicly reachable from the target server; file must fit on the control-plane disk; MySQL only 8.4, no managed MariaDB; Postgres extensions limited to pgvector/PostGIS; no data masking; copy API/CLI missing.
7. **Moves can't pull from a non-launchroom host** (no SSH/rsync by rule 2); data from foreign hosts enters only through D55 files or connection URLs.
8. **Domains**: no bulk add, no custom wildcard domains (B15), no per-path redirect rules, launchroom never writes DNS records (DNS provider token is ACME-only), no domain ownership verification across teams; cutover DNS guidance exists only inside moves (`dns-records.tsx`) and single-domain dialogs.
9. **Serverless/edge functions, platform build output formats, platform-specific image optimization or KV/edge config** are non-goals (docs/01); imports must report them as notes, not translate them.
10. **Hosted auth/storage of a cloud BaaS project** (users, storage objects, edge functions, realtime config) has no migration path; the Supabase template only gives a fresh self-hosted stack, its database backed up as volumes without PITR.
11. **Cron fidelity**: no catch-up of missed runs, 5-field only, crons must be a `cron` service of an app (no standalone HTTP-ping crons that call a URL, which some platforms model).
12. **Docs**: the migrate guide is manual and assumes shell access to a Docker host; nothing in user docs for managed platforms that expose only an API or dashboard.
