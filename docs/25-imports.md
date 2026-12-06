# 25: Project imports

Decision **D134**. Bring whole setups from another platform into launchroom: apps, databases with their data, variables, domains, cron jobs and volumes, for one project, several or everything an account holds. Phase 1 reads **Dokploy, Coolify and Railway**. The design and its research are in `docs/notes/2026-12-imports/` (05-proposal is the source; this doc is what is built).

Principles:

1. **Read only at the source.** launchroom never changes, stops or deletes anything on the old platform.
2. **The old setup keeps serving** until the user switches a domain. An import creates a running copy on launchroom addresses first.
3. **One normalized model, many readers.** A reader only translates its platform's API into a `SourceInventory`. Grouping, links, the plan, the run and the UI are shared.
4. **The plan is pure, the run is resumable.** The planner is a pure function of the inventory, its values, the choices and the team's context; the run executes it as items with persisted steps.
5. **Reuse the engines.** Projects through `ProjectBlueprint` + `ApplyBlueprint` ([17](17-templates-and-compose.md) §1), data through D55 `db_import` ([14](14-backup-and-restore.md) §12) and `prepare_import` (D77), domains through `AddDomain`.
6. **Nothing is guessed silently.** Every link, grouping and translation carries its evidence; what can't be decided is a Needs-you question with one answer, never a broken app.

## 1. Pieces

```
ImportSource (token) ─► SourceReader::discover ─► SourceInventory + SealedValues ─► ImportPlanner::plan ─► ImportPlan ─► ImportRun + items
 isr_, sealed token      one class per platform    refs only      the vault          pure                   value-free     irn_ / iri_
```

| Piece | Where |
|---|---|
| Models | `App\Models\Imports\{ImportSource, ImportRun, ImportRunItem}` (`isr_`, `irn_`, `iri_`), migration `2027_04_01_100000_create_import_tables` |
| Inventory and plan Data | `App\Data\Imports\*` |
| Enums | `App\Enums\Imports\*` (status and step enums own their transition tables) |
| Vault and planner | `App\Support\Imports\{SealedValues, ImportPlanner, PlanMaterializer, PlannerContext, ConnectionString, HostnameIndex}` |
| Readers | `App\Services\Imports\Readers\SourceReader` (interface), `SourceReaderRegistry` (container tag `import.readers`, filled by `App\Providers\ImportsServiceProvider::READERS`), one directory per platform |
| Secrets storage | `App\Services\Imports\ImportVault`: the only class that seals and reveals import secrets |
| Fit check input | `App\Queries\Imports\ImportServers`: the team's app servers as `ImportServerData` (free memory measured like the template room, free disk, platform) |
| Policies | `App\Policies\Imports\*`: `projects.manage` and `secrets.reveal` in the team (owners and admins) |

## 2. Sources and readers

- `ImportSourceKind` lists every platform the design names (dokploy, coolify, railway, heroku, vercel, netlify, render, supabase, fly, caprover, portainer, docker_host). The registry says which have a reader; the UI shows the rest as not available yet.
- `import_sources`: `kind`, `label`, `base_url` (self-hosted panels), `account` and `scope` read during verify, the token envelope-encrypted per row (`import_source|<team>|<public id>|token`, listed in `SealedColumns`), `allow_private_network` (owner-only LAN override, R5), `keep`, `verified_at`, `expires_at`. The token is deleted when the run finishes unless `keep` is set.
- `SourceReader::verify(SourceConnection): SourceAccount` (account name, granted scopes, missing scopes with a reason) and `discover(SourceConnection, SealedValues, DiscoveryProgress, ?DiscoveryCheckpoint): DiscoveryResult`. Readers seal every value into the vault as they read it. A rate limit (Railway's free plan allows 100 requests an hour) ends the call with `DiscoveryResult::paused(checkpoint, resumeAt)`; the run stores the checkpoint sealed and calls again later with the same vault.
- Failures are `SourceReaderFailed` with a typed reason (`unreachable`, `unauthorized`, `missing_scope`, `api_disabled`, `rate_limited`, `unexpected_response`) and one user-facing sentence that never holds the token, a value or a response body.
- HTTP goes through `SafeHttpClient`: fixed hosts for hosted platforms, the user's address for panels, documented endpoints only. Contract tests run against recorded, scrubbed responses in `dashboard/tests/Fixtures/imports/{kind}/`.

### 2.1 Readers (phase 1)

`App\Services\Imports\Readers\{Dokploy,Coolify,Railway}\*`, registered in `ImportsServiceProvider::READERS`. Shared pieces in `Readers\Support`: `PanelClient` (GET to a panel's address through `SafeHttpClient`, the private-network override only when the source has it, 20 s timeout, the client's response cap, no redirects: a 3xx is "enter the panel's final address") and `SourceValues` (image version and flavour, connection URLs, generated-domain suffixes, tolerant field access). Refs are the platform's own ids, so a second import finds what the first created.

**Dokploy** (`DokployReader`, `DokployDiscovery`, `DokployVariables`; tRPC over REST, `GET <panel>/api/<router>.<procedure>`, header `x-api-key`):

- Verify: `settings.getDokployVersion` (not a version string: "not Dokploy"), `organization.all` (the key owner's role in the organization its projects belong to; `project.all` too when the user is in several). A member's key is a missing scope `owner or admin`: members only see what is shared with them, so the import would silently miss the rest.
- Discover: `organization.all`, `project.all`, `server.all` and `destination.all` (both optional), then `project.one` per project (environment and project `env`) and one `.one` per service (`application`, `compose`, `postgres`, `mysql`, `mariadb`, `mongo`, `redis`), which already carry domains, redirects, mounts, ports, basic auth and backups; `schedule.list` per app and stack; `backup.listBackupFiles` (`{prefix}/{appName}/`) per database backup. About 25 requests for the dev topology.
- Apps: git source (GitHub, GitLab, Gitea, Bitbucket, custom git URL), branch, build path, builder (Nixpacks, Dockerfile with file and stage, Railpack, static; Heroku/Paketo buildpacks as `buildpacks`), image apps (`private` when a registry or login is set; credentials are never returned), command and args as one start string, replicas, the first domain's port, build args and build secrets as variables when the app doesn't set the same key. Compose stacks: the raw `composeFile` (never the converted one), its `.env`, domains with their `serviceName`. A stack whose file lives in git and a Swarm stack get an unsupported note.
- Variables: `.env` text parsed like launchroom's paste; `${{project.KEY}}` and `${{environment.KEY}}` become shared references (environment wins over project on a clash, with a warning), `${{KEY}}` a reference to the same service, `${{vault.…}}` makes the variable unreadable.
- Domains: `host`, `path`, `port`, compose `serviceName`; `*.traefik.me`/`*.sslip.io` are generated. The two redirect presets (to-www, to-non-www, escaped dot or not) become the www redirect; other regexes, middlewares, forward auth, custom certificates and path rewriting are unsupported entries.
- Databases: engine, version and flavour from `dockerImage`, `appName` as hostname, users (root first for MySQL/MariaDB, whose URL logs in as root so every logical database can be dumped), the database name. With an `externalPort` the URL points at the panel's host (or the remote server's address) and is public; without one it is the internal URL with unlock `dokploy_external_port`. libSQL is listed (no managed engine).
- Backups: S3 destinations with their keys (sealed), the three newest dump files per backup (newest first, `takenAt` from the file name), path style unless the provider is AWS. Encrypted destinations are skipped with a warning.
- `sourceHosts`: the panel host, remote servers' addresses, `.traefik.me`, `.sslip.io`.
- Rate limit: a key created through Dokploy's API keeps better-auth's limit (10 requests a day) and is then rejected exactly like a wrong key (401). Verify says so in its message; a 401 after a successful verify says the key stopped partway and how to create one without the limit.
- Gaps: server-level and Dokploy-server schedules (host scripts, never run by launchroom), compose volumes from live containers (the YAML is the source), volume backups, preview deployment settings (a note).

**Coolify v4** (`CoolifyReader`, `CoolifyDiscovery`; `GET <panel>/api/v1/…`, `Authorization: Bearer`):

- Verify: `/version` (plain text; anything but v4 is refused), `/team`, and the lists `/databases`, `/applications`, `/services` to see whether sensitive fields come back. 401 is a wrong token; 403 "API is disabled." is `api_disabled` with the steps (Settings → Advanced → API Access), the IP allow-list refusal too; "exceed your current role" (a member's token) and "Missing required permissions" are missing scopes; without `read:sensitive` the account lists it as missing and discovery refuses to start.
- Discover: `/team`, `/servers`, the three lists, `/projects` and `/projects/{uuid}` (environments), `/projects/{uuid}/envs` and `/projects/{uuid}/environments/{name}/envs` (shared variables), then per application `/applications/{uuid}`, `/envs`, `/storages`, `/scheduled-tasks`; per service the same; per database `/databases/{uuid}`, `/backups` and, for Redis-likes, `/envs` (their password); `/s3-storages/{uuid}` once per storage.
- Environments: `production` (else the first) is production; resources are matched by `environment_id`.
- Applications: git repository (GitHub/GitLab/Bitbucket URLs, `owner/name` with the source type, Coolify's placeholder `coollabsio/coolify` on non-git apps ignored), branch, base directory, build pack (Nixpacks, Dockerfile with location and target, Railpack, static), install/build/start commands, pre-deployment command as release (post-deployment is unsupported), the first exposed port, the health path when health checks are on, image apps (`dockerimage`), Compose apps (`docker_compose_raw`, `docker_compose_domains`). Basic auth, custom docker run options and GPUs are unsupported entries.
- Services (Compose): `docker_compose_raw`, child applications' `fqdn` as domains of that compose service, scheduled tasks with their `container`; `SERVICE_FQDN_*`/`SERVICE_URL_*` variables are dropped (the domains replace them), `SERVICE_PASSWORD_*` and the other generated values are kept so the data's passwords still match.
- Variables: locked ones (`is_shown_once`) are unreadable; `{{project.KEY}}`/`{{environment.KEY}}` stay shared references with the rendered `real_value`, `{{team.KEY}}`/`{{server.KEY}}` are copied as values with a warning, `${KEY}` naming another variable of the same resource is a reference; preview rows only when the app has preview deployments on.
- Domains: `fqdn` URLs with path and port; `redirect: www|non-www` becomes the www redirect; `*.sslip.io`, `*.nip.io`, `*.traefik.me` and a server's wildcard domain are generated.
- Databases: every standalone type with its user, password, root password and database fields; `internal_db_url`, or `external_db_url` when `is_public` (then also `host:public_port` as a hostname); unlock `coolify_make_public` otherwise.
- Backups: executions with `status: success`, `s3_uploaded: true` and the S3 copy not deleted; the object key is the execution's local path without its leading slash (Coolify uploads `<bucket>/data/coolify/backups/…`); the storage's keys and path style from `/s3-storages/{uuid}`.
- `sourceHosts`: the panel host, servers' addresses and public IPs (not `host.docker.internal`), the public database hosts, `.sslip.io`, `.nip.io`, `.traefik.me`, wildcard domains.
- Gaps: file storages of Compose services, `{{team.*}}` and server-scoped shared variables as references, hand-written proxy routes, databases inside Compose services (no API reaches their data: the plan asks for a dump or an empty start), KeyDB/Dragonfly/ClickHouse data.

**Railway** (`RailwayReader`, `RailwayDiscovery`, `RailwayInventory`, `RailwayReferences`, `RailwayApi`, `RailwayRateLimiter`, `RailwayQueries`; `POST https://backboard.railway.com/graphql/v2`, fixed host, `Authorization: Bearer`):

- Verify: one document with `apiToken { workspaces { id name } }` and `me`. `me` answers for an account token (every workspace it reaches) and fails for a workspace token (one workspace, then the account's scope is that workspace's id). `SourceConnection::$scope` limits an account token to one workspace. A project token is refused with the reason.
- Discover in few large documents, each a step of the checkpoint: `projects(workspaceId, first, after)` paged per workspace, `project(id)` (services with repo triggers, environments with service instances and volume instances, `primaryEnvironmentId`), then per environment and up to six services one document with `variables` rendered and `unrendered: true`, `domains` and `tcpProxies` (shared variables with the first). Pull request environments (`isEphemeral`) aren't read further. The dev fixture project takes 6 requests.
- Rate limit: `RailwayRateLimiter` keeps a per-token budget (cache key from a hash of the token) of `X-RateLimit-Limit` requests an hour, 100 until Railway sent a limit, and blocks until the reset once `X-RateLimit-Remaining` is 0 or Railway answers 429 (`Retry-After`, `X-RateLimit-Reset`). Discovery then returns `paused(checkpoint, resumeAt)`; the checkpoint holds the steps' answers with values as vault refs, so a resume sends only the missing requests.
- Services: database templates are recognized by image (Postgres incl. PostGIS/pgvector/TimescaleDB, MySQL, MariaDB, MongoDB, Redis, Valkey, ClickHouse) and become databases with users, logical database, private host and TCP proxy `host:port` from their own variables; the URL is `DATABASE_PUBLIC_URL` (or the engine's `*_PUBLIC_URL`, or one built from the proxy) when a TCP proxy exists, else the private URL with unlock `railway_public_networking`; size from the volume. Other services: repo (`github`), branch from the environment's repo trigger, root directory, builder, build/start/pre-deploy commands, health path, replicas, `cronSchedule` (kind `cron`), image services, volumes, domains (service domains generated, custom domains kept with their target port); a service without repo or image (`railway up`) and a TCP proxy on an app are unsupported entries.
- Variables: `RAILWAY_*` keys are dropped (used for hostnames only). A null rendered value is a sealed variable (unreadable). Placeholders become references: `${{shared.KEY}}` shared, `${{Service.KEY}}` targets that service by name, `${{KEY}}` the same service; `RailwayReferences` names the part (database URL/host/port/user/password/database keys of each template, `RAILWAY_PRIVATE_DOMAIN` → private host, `RAILWAY_PUBLIC_DOMAIN` → public host, `PORT` → port, any other key by value). A placeholder without a launchroom counterpart (`RAILWAY_TCP_PROXY_*`, an unknown service) keeps the rendered value with a warning.
- Refs: the service id in production, `<service id>@<environment id>` in other environments.
- `sourceHosts`: `.railway.internal`, `.proxy.rlwy.net`, `.up.railway.app`, `.railway.app`.
- Gaps: the fixtures come from Railway's documented shapes, not a live account (README in the fixture folder); how sealed variables appear in `variables` is undocumented (null assumed, a missing key is handled the same way); more than 100 services in a project are cut with a warning; volume contents and buckets aren't read.

## 3. The inventory and the planner

### 3.1 SourceInventory

`SourceInventory {source, account, readAt, projects[], sourceHosts[], warnings[]}` → `SourceProject {ref, name, environments[]}` → `SourceEnvironment {ref, name, isProduction, services[], databases[], sharedVariables[]}`. Services carry git, image, build, Compose, commands, port, health path, replicas, a cron schedule, scheduled tasks, volumes, domains, variables, the hostnames others reach them by, explicit dependencies and typed unsupported features. Databases carry engine, version, image and flavour hints, hostnames, logical databases, users, size and `DataAccess` (a dumpable connection URL, whether it is public, the unlock step, S3 backup files).

**Values are refs.** Every field that can hold a secret (variable values and templates, database passwords, connection URLs, file contents, Compose files, S3 keys) is a ref like `v12` into `SealedValues`. The inventory, the choices and the plan therefore serialize, log and render as they are; the vault never serializes its values (JSON gives a count, `var_dump` shows refs, `serialize()` throws) and `export()` is only called by `ImportVault` to seal it.

`readable: false` on a variable is "the source doesn't hand out this value" (Railway sealed variables, Coolify locked ones). Railway keeps references unrendered: `template` is the text with placeholders and `references[]` says what each reads, by a neutral `ReferencePart` (`url`, `host`, `port`, `user`, `password`, `database`, `private_host`, `public_host`, `value`), so the planner never parses platform syntax.

### 3.2 Choices and context

`ImportChoices {everything, projects[], leaveOut[], importAgain[], names{}, answers[]}` hold refs only: a pasted value is sealed into the run's vault first and answered by its ref. `PlannerContext` is what the caller read from the database: database engines, the team's servers as `ImportServerData` (free memory as the scheduler measures it, free disk, platform), the replica memory estimate, repositories the team's git connections reach (by `provider:repository`), registries with sign-in details, taken project names, domains in use, refs an earlier import created, and the scope stored in `imported_from`.

### 3.3 Steps

`ImportPlanner::plan(inventory, values, choices, context): PlanResult {plan, values}`. Deterministic; Review recomputes it on every change.

1. **Hostname index** of the production environments' services and databases (Dokploy app names, Coolify uuids, `*.railway.internal`, a proxy's `host:port`; `host:port` wins over a bare host).
2. **Links**, strongest first, each with an evidence sentence (`InferredLink`):
   - **explicit**: reference placeholders, declared dependencies;
   - **hostname**: a variable value is a URL to an indexed host (also JDBC), or a `*HOST` key names one, with its `PORT`, `USER(NAME)`, `PASS(WORD)` and `DATABASE`/`NAME`/`DB` siblings grouped by prefix;
   - **credentials**: a URL at an unknown address (an IP, a public proxy) logs in with a known database's user and password (`hash_equals`).
   A service reading a shared variable inherits that variable's links.
3. **What is imported**: chosen projects minus left-out items, items an earlier import created (unless imported again), items that can't be imported (serverless, the platform's own services, no repository or image, engines launchroom doesn't manage). A database a chosen app uses comes along from an unchosen project ("comes along because blog uses it").
4. **Grouping** by union-find: items of one source project start together, every link joins its two ends. **A central database is always one launchroom project** with every app that uses it, also when they use different logical databases on it (owner decision; launchroom has no connections between projects and no global database). The project takes the name of the source project with most items (items that only came along don't count) and says why projects were joined.
5. **Translation** into one `ProjectBlueprint` per project:
   - apps with git become app services (their own repository and branch per service, root directory, builder: Dockerfile, static and Railpack carry over, Nixpacks and buildpacks become launchroom's detection with a note); a worker or cron built from the same code as an app of the project becomes its worker or cron (one build, D101), else a worker becomes its own app; a cron without such an app can't be imported;
   - images become image services (a private registry without sign-in details asks `registry_credentials`);
   - Compose stacks go through the Compose import (D44); their `.env` values that point at something imported become references first, the stack's services are renamed into the project;
   - scheduled commands of an app become its crons (`[shell, "-c", command]` in a new container of the app's image, macros like Coolify's `daily` expanded, timeouts clamped to 60 s to 24 h); a command in shell syntax as a start or release command runs through `sh -c`, as at the source;
   - volumes are created empty (`volume_data` offers an upload), host folders become volumes, file mounts become config files;
   - custom domains are kept (the platform's own addresses are dropped; `www.x → x` collapses into x with its www redirect; a redirect to a domain outside the service becomes a note);
   - **variables** become launchroom references when they point at something imported with them, keeping the source's scheme, path and extra query (TLS and replica-set settings are dropped: the database is reached privately); everything else keeps its value by ref (`PlannedLiteral`), and a value that still names the source (`sourceHosts`) or something not imported is a warning;
   - databases become managed databases: pgvector and PostGIS become flavours, other extensions ask `unsupported_extension`, MariaDB stays MariaDB at its version when launchroom offers it (D135; MySQL stays MySQL), KeyDB and Dragonfly become Valkey, versions map to the closest configured one with a note, extra logins are a warning (one launchroom user owns every imported database).
   The blueprint must pass `BlueprintValidator`; an invalid one is a bug (`LogicException`).
   - **persistent environments** (§3.5): lasting non-production environments become `PlannedEnvironment`s of the project.
6. **Data, volume and domain items** (§4).
7. **Needs-you questions** (§5) and the **fit check** (memory for the replicas, disk for the data plus 20 % and 1 GiB, amd64 for PostGIS; the chosen server or the roomiest one that fits, else `choose_server` naming both numbers).

### 3.4 Plan

`ImportPlan {projects[], services[], data[], volumes[], domains[], links[], questions[], warnings[], environments[]}`, value-free. `PlannedProject {key, name, blueprint, sourceProjects, fit, literals, joinedBecause, notes}`: its blueprint carries `''` where a value goes; **`PlanMaterializer::blueprint(project, values)` puts the values back right before `ApplyBlueprint`** and its result is never stored. `PlannedService` says per source item where it went or why not (`ready`, `needs_you`, `cant_import`, `left_out`, `already_imported`). Created services keep `services.imported_from {source, project, ref, scope}` (`BlueprintOrigin`), so a second import of the same source marks those items "Already imported".

### 3.5 Persistent environments

A lasting non-production environment of a source project (staging) becomes a launchroom **persistent environment** of the planned project; a pull request's environment (`SourceEnvironment::$ephemeral`, set by the reader, or a name like `pr-12`, `preview`, `review-3`) stays preview settings with a note. The user leaves one out with its ref in `ImportChoices::$leaveOut`.

- Items of the environment are matched to production's imported ones, strongest evidence first: the same ref (Railway keeps a service's id across environments; the reader writes `<id>@<environment>`), the same name, the name without the environment's own name (Coolify and Dokploy keep separate resources like `acme-web-staging`), or the only production item of the same kind built from the same repository and root directory, the same image, or the same database engine. The last two leave a note with the evidence; items without a match are listed in a note. An environment with no match isn't created (note).
- `PlannedEnvironment {key "env:<project key>:<slug>", project, name, source (env ref), literals, notes}`. The run creates it from production (`CreateEnvironment` + `CopyEnvironmentIntent`: settings, empty volumes, fresh database credentials, variables with fresh generated values), then writes `literals` targeted at it: only values that differ from production's, by ref. A variable production turned into a reference needs no override (references are environment-relative, so they point at the environment's own databases). A value the source doesn't hand out keeps production's value (warning note).
- Each matched database gets its own `PlannedDataItem` with `environment` = the environment's key (key `data:<db ref>:<db>:<env key>`), copied by URL when the source database is public, from its backup file when there is one, else it starts empty with a note (no reach question for a non-production copy). Its domains aren't moved (note); the environment gets its own launchroom addresses.

## 4. Data

- One `PlannedDataItem` per logical database: the dump engine (`postgres`, `mysql`, `mariadb`, `mongodb`), the path (`url` from a connection URL the source opens to the internet, else `backup_file` from the newest S3 dump the source wrote (a note names its time), else the `reach_database` question; `upload`, `empty` from its answer), the source URL's ref (with that logical database in its path), the backup file, the unlock step, the expected bytes.
- **Several logical databases on one server** (D134.2): one database service holds them all; each is copied with `db_import` `targetDatabase` into a database named after it. Names that aren't identifiers (`[A-Za-z0-9_]{1,63}`, no system database) get a derived name (`shop-prod` → `shop_prod`, used once, with a note), and every consumer's URL is rebuilt from the service's references with that name: `postgresql://${{pg.PGUSER}}:${{pg.PGPASSWORD}}@${{pg.PGHOST}}:${{pg.PGPORT}}/app2`. References inside a value resolve like any other (docs/06 §3.1), so the URL follows credential rotation. With one logical database it lands in the service's own database and consumers use `${{pg.DATABASE_URL}}` or the parts.
- Redis-like databases start empty ("Used as a cache"); a persistent one asks `persistent_redis`. ClickHouse starts empty in phase 1.
- A database that isn't reachable from outside the source yet asks `reach_database` (wait: copy) with the platform's unlock step (Dokploy external port, Coolify "Make it public", Railway public networking).

## 5. Needs-you questions

`NeedsYouQuestion {id, type, wait, subject, title, choices, project?, detail?, answer?, …facts}`. The id (`type:subject[:detail]`) is stable across plans, so answers survive recomputation. Each type names its choices, its default and what it holds back (`NeedsYouWait`: `start`, `deploy`, `copy`, `nothing`).

| Type | Choices (default first) | Waits |
|---|---|---|
| `value_unknown` | provide_value (vault ref), leave_empty | deploy |
| `choose_server` | use_server | start |
| `name_taken` | use_suggested_name (default), rename | nothing |
| `domain_taken` | leave (default), move_here | nothing |
| `reach_database` | check_again, upload, start_empty (a database inside a Compose stack: upload, start_empty, its own `choices`) | copy |
| `registry_credentials` | credentials_added | deploy |
| `volume_data` | upload, start_empty | deploy |
| `persistent_redis` | start_empty, keep_at_source | start |
| `unsupported_extension` | without_extension, keep_at_source | start |
| `cron_schedule` | set_schedule (text), keep_at_source | start |
| `pick_repository` | pick_repository (picker id) | start |

`ImportPlan::canStart()`: something is imported and no `start` question is open.

## 6. Runs

### 6.1 Rows

- `import_runs`: `status` (`ImportRunStatus`: discovering → planning → running ⇄ needs_you → finished | finished_with_issues, cancelled from any open state; a retried item reopens finished_with_issues), the source kind and label copied (the source may be removed), `inventory`, `vault` and `checkpoint` sealed under the run's own key (`import_run|<team>|<public id>|<column>`, deleted 7 days after the end, `purged_at`), `discovery` (`{phase, done, total, failure, missing}`), `resume_at` (a rate-limited reading continues then), `choices`, the frozen `plan`, counters for the hero, `started_by`, `advanced_at` and `resumed_from` (the last move before a gap of 5 minutes: "Picked up where it stopped at …").
- `import_run_items`: `kind` (`project`, `database`, `volume`, `domain`), plan `key`, `project_key`, `position`, `depends_on` (plan keys), `step` and `status`, `failed_step`, `message`, bytes, created ids (`project_id`, `service_id`, `data_import_run_id`, `deployment_id`, `domain_id`), `daemon_task_id` (the task the current step waits for), `state` (`ImportItemState`: services by blueprint key, the environment, the deployments of the deploy step, the prepared databases, the server and purpose of the task, counts, the question it waits for; ids and counts only), `resume_at`, `attempts`. Persistent environments are project-kind items keyed `env:…` with the same steps.
- Steps (`ImportItemStep`, only to the next step of the same kind, `advanceTo()`, `ItemFlow::through()`): project create → prepare → wait_for_data → deploy → health → ready; database reach → copy → verify → done; volume upload → fill → filled; domain dns → live. Status (`ImportItemStatus`): pending → running ⇄ waiting → done; failed → pending (retry from the failed step, one attempt more) | skipped.
- Audited: `import.source_connected`, `import.source_removed`, `import.started`, `import.finished`, `import.cancelled`, `import.item_skipped`, and `project.imported` per created project (never a token or value).

### 6.2 Engine

Connecting a source (`ConnectImportSource`) checks the token with one read (`SourceVerifier`: reader failures and missing scopes are field errors, `scopes.<n>` per scope), seals it and opens a run. Discovery runs on the long lane (`DiscoverImportSourceJob`, one per run, `DiscoverImportSource` under a cache lock): progress goes to `discovery` and is nudged every 2 seconds; a rate limit stores the checkpoint and the vault and continues at the source's time; a failure stops with the reader's sentence (`unauthorized`/`missing_scope` offer Reconnect, `PUT imports/sources/{s}/token`, which continues from the checkpoint). Complete: the inventory and vault are sealed, the first plan is computed with the default choices (`ImportPlans`: the planner's context from the database) and the run moves to planning. Choices and answers recompute the plan; a pasted value is sealed into the vault first.

`StartImportRun` refuses without an app server or with an open `start` question (`StartRules`), recomputes the plan with the team as it is now, freezes it, seals the values it refers to (`PlanResult::$values`) and creates the items. `AdvanceImportRuns` moves every running run under its row lock, its items locked too, from `launchroom:imports:tick` (every 15 s) and `AdvanceImportRunsJob` (after a db_import task an item waits for finished, `AdvanceImportsOnTask`, and after deployments, `AdvanceImportsOnDeployment`); the tick also dispatches readings that paused or whose job got lost. Every step re-reads what it waits for and records the ids it creates before it moves on, so a second tick or a restart continues.

- **Project** (`AdvanceProjectItem`). create: `PlanMaterializer` puts the values back right before `CreateProject` + `ApplyBlueprint` (never stored; one savepoint, so a refusal leaves nothing), without the blueprint's domains (the domain items add them), and records the created services by blueprint key. An environment item waits for its project and creates the environment from production (`CreateImportedEnvironment`), then writes its literals targeted at it (`ImportVariables`). prepare: the databases of the environment that get data start alone (`PrepareDatabaseForImport`, refreshed every tick while their data comes in). wait_for_data: waits until every data item of the environment is done or skipped (a failed one says "retry or skip it") and every `deploy` question of the project is answered (status waiting with the question); then the preparations end, values pasted while the run waited are written to production (`ImportVariables`), and it deploys (`DeployEnvironment`). deploy → health → ready follow the deployments; a failed one fails the item with its message; a retry deploys again. Creating, preparing and deploying take one of the team's `launchroom.imports.concurrent_projects` slots (default 3; `ImportSlots`).
- **Database** (`AdvanceDatabaseItem`, tasks from `ImportDataTasks`). Empty path or "Start empty": done at once. An open `reach_database` question: waiting. Upload: waits for a dump uploaded for this item from the run page (`imports.items.upload`, an ordinary D55 upload linked by `data_transfers.import_run_item_id`), then copies it like a copy from the source (db_import `import` with the file and the item's `targetDatabase`; the item's leased task may read the file, `DaemonTransfers`), and verifies; a failed copy waits for a new upload. Without a target database a D55 import on the service's Data tab counts too. Else, once its environment is prepared: reach (db_import `inspect` with the source and `targetDatabase`), copy (`import` with `replace`; one import item copying per server at a time), verify (`inspect` of the target: empty, or fewer tables than the copy reported, fails). The source is a connection URL revealed from the vault, or a presigned GET link to the source's backup file (`PresignedUrl`, query-string SigV4, `launchroom.imports.presign_seconds`), sealed as `SOURCE_URL` to the server for a reserved task id; neither is stored readable. A remote file's `maxBytes` is its listed size times 1.5, at least 1 GiB more, capped (`remote_max_bytes`, 100 GiB, when the size is unknown). A remote file or a target database needs `projectImports` on the server ("Update launchroomd on … first"). Progress for the transfer bar comes from the task's `::progress::` lines (`ImportCopyProgress`). A failed reach records the reach question, so answering it retries the item. **Check again** reads the source once more first (`ImportSourceRecheck`, outside the lock): when the database is open to the internet now, its new connection URL goes into the run's inventory (planning recomputes from it) and into the vault refs the frozen plan's copies use (running); still closed, the answer is refused with the reason.
- **Volume** (`AdvanceVolumeItem`): "Start empty" is done at once; "Upload" waits for the first deploy (the volume then has its server), then for a D55 volume import into it that succeeds.
- **Domain** (`AdvanceDomainItem`): added with its www redirect as soon as the project exists (`AddDomain`), then done at `dns`; `live` once its DNS check passes (the background check, or Check now on the cutover page, `VerifyDomain`). A domain another service took since the plan was frozen adds a `domain_taken` question to the frozen plan and waits for an explicit answer: "Move it here" removes it there first (`RemoveDomain`), "Leave it" skips the item.

The run settles from its items: ended when every item settled (with issues when one failed or was skipped), needs_you while one waits or failed, else running. When it ends (`FinishImportRun`), the source's token is deleted unless the source is kept and no other open run uses it, and the end is audited. `launchroom:imports:purge` (daily) deletes inventory, vault and checkpoint 7 days after the end (`PurgeImportRuns`). No step after discovery calls the source, so a revoked token can't stop a started run.

Retry (`RetryImportItem`) puts a failed item back to pending at its failed step and reopens a run that ended with issues; a project whose deploy failed deploys again only the services that failed (`RedeployService`), since the first deploy applied the project. Skip is offered on failed rows and on a database waiting for an upload. Skip (`SkipImportItem`) needs `confirmed` for a database (its apps then start on an empty database) and never cuts off a running step; a skipped project skips what belongs to it. Cancel (`CancelImportRun`) cancels open items (a copy already running on a server finishes there, unused), ends the preparations, keeps created projects and deletes the token unless kept.

**Copy latest data** (`CopyLatestData`, cutover): a database copied from the source runs its copy again with replace once the user confirmed the app at the source is stopped; `FollowLatestCopies` follows it (also on ended runs), The launchroom apps that use the database (its dependents, `Holds::dependentsOf`) are held from the click until the copy ended (`LatestCopyHolds`, a `HoldSource` of kind `import`): the copy starts once they stopped (within `transfers.hold_timeout_seconds`, else nothing is copied), and when it ends the hold ends and they start again with the fresh data. The confirmation says so.

### 6.3 Routes and pages

| Method + path | Name | What |
|---|---|---|
| GET `imports` | `imports.index` | `imports/index` (`ImportsIndexPageData`) |
| GET `imports/new?source=` | `imports.create` | `imports/new` (`ImportNewPageData`: every platform as a tile, `SourceGuide` copy) |
| POST `imports/sources` | `imports.sources.store` | connect (`ConnectImportSourceData`) and start reading |
| PUT `imports/sources/{importSource}` | `imports.sources.update` | keep after the run |
| PUT `imports/sources/{importSource}/token` | `imports.sources.token` | Reconnect |
| DELETE `imports/sources/{importSource}` | `imports.sources.destroy` | disconnect (refused while a reading runs) |
| POST `imports/sources/{importSource}/runs` | `imports.sources.runs.store` | another import from a kept source |
| GET `imports/{importRun}` | `imports.show` | `imports/discover`, `imports/plan` (`?step=choose\|review`) or `imports/run`, by status |
| GET `imports/{importRun}/cutover` | `imports.cutover` | `imports/cutover` |
| PUT `imports/{importRun}/choices` | `imports.choices` | `SaveImportChoicesData` |
| POST `imports/{importRun}/answers` | `imports.answers` | `AnswerImportQuestionData` (planning and running) |
| POST `imports/{importRun}/start`, `/discover`, `/cancel` | `imports.start`, `imports.discover`, `imports.cancel` | |
| POST `imports/{importRun}/items/{importItem}/retry`, `/skip`, `/copy-latest`, `/check` | `imports.items.*` | |

Controllers (`App\Http\Controllers\Imports\*`) authorize with the import policies; `{importSource}`, `{importRun}` and `{importItem}` are team-scoped bindings and an item must belong to the run in its path (`RouteScope::importItem`). Page props are `App\Data\Imports\Pages\*` built by `App\Queries\Imports\*Page`: names, kinds, counts, steps and flags, never a value or a token. The shared prop `import` (`ImportSidebarData`) is the current team's newest running import for people who may import.

### 6.4 Realtime and notifications

- `imports.<team>` (`Channel::TeamImports`, authorized by `ImportRunPolicy::viewAny`) carries `import.changed` (`ImportChangedData {teamId, runId, status, notice}`) on every run or item change, discovery progress included: a nudge, the pages reload their props. `notice` (`finished`, `needs_you`) is set once when the run ends or starts waiting on the user.
- Notification channels (docs/15 §3.5) can subscribe to `import_finished` and `import_needs_you` (`AlertDeliveryEvent`, webhook types `import.finished`, `import.needs_you`); the delivery names the run (`alert_deliveries.import_run_id`) and carries counts and the source's label only (`NotifyImportRun`, `AlertMessages::forImport`).

### 6.5 Cutover

Per imported domain (`ImportCutoverPage`): who serves it now from its latest DNS check (`ok` → launchroom serves it, `proxied` → switching, else the old platform), the service's launchroom address to open first, the A/AAAA records of the team's edges, and Check now. The databases copied from the source offer Copy latest data. launchroom never changes DNS records. The TTL hint shows while a domain still points at the old platform (the DNS check reads no TTL).

## 7. Security

R50 in [09](09-security.md). Tokens are envelope-encrypted per row, owner/admin only, never sent to a server (servers get only sealed per-task URLs), deleted after the run by default. Values live only in the vault and in sealed task environments; Inertia props, logs and stored plans carry keys, kinds and "has a value" flags. `tests/Feature/Imports/ImportSecretsTest.php` proves it for JSON, `var_dump`, Inertia responses, log entries and stored rows.

## 8. Phase 1 limits

- Lasting environments become persistent environments (§3.5); pull request environments stay preview settings. Preview values arrive as preview-targeted variables when a source marks them. A staging database launchroom can't reach starts empty.
- Verify compares table counts, not row counts (launchroomd reports no row counts yet); the UI and messages say tables.
- launchroom crons need an app built from a repository as parent (docs/04), so a scheduled job of an image app at the source is refused with a note.
- No same-server installs (phase 3), no HTTP "Request a path" crons (phase 2), no Redis or ClickHouse data, no volume contents (upload only), no object storage, no API or CLI (phase 2).
- A cron runs in a new container of its app's image; commands that relied on the running container's files behave differently (a note says so).
- App-to-app links become references, not canvas connections.

## 9. Tests

- Planner: `tests/Unit/Imports/ImportPlannerTest.php` with inventories built like a reader would (`tests/Support/ImportInventories.php`): a central database used by three Dokploy projects, two logical databases on one server, Railway references with a sealed value, a Coolify Compose stack with a standalone database, a value still pointing at the source, credential links, choosing, re-imports, names, domains, crons, volumes, repositories, engines, the fit check, determinism and validity. Readers add fixture-based inventories.
- Readers: `tests/Feature/Imports/Readers/{Dokploy,Coolify,Railway}ReaderTest.php` replay the fixtures through `Http::fake` keyed by each folder's `manifest.json` (`tests/Support/RecordedSource.php`; an unknown request fails the test), check verify's typed failures, the inventory, that no seeded secret leaves the vault, and run the planner on each inventory (the Dokploy central database as one project with both logical databases, Coolify's locked value as a question, Railway's explicit links and the rate-limit pause and resume). `LiveSourcesTest.php` runs the Dokploy and Coolify readers against the dev panels (`make up-import-sources`) and compares the result with the fixtures; it is skipped unless `LR_LIVE_DOKPLOY_URL`/`_KEY` and `LR_LIVE_COOLIFY_URL`/`_TOKEN` are passed in.
- Models, transitions and the policy matrix: `tests/Feature/Imports/ImportModelsTest.php`. Secrets: `ImportSecretsTest.php`. Blueprint extensions: `tests/Unit/Blueprints/BlueprintExtensionsTest.php`, `tests/Feature/Blueprints/BlueprintExtensionsTest.php`.
- Persistent environments: `tests/Unit/Imports/ImportPlannerEnvironmentsTest.php`. Presigned links: `tests/Unit/Imports/PresignedUrlTest.php` (the AWS example).
- Run engine against a fake launchroomd (`tests/Support/ImportRuns.php`): `tests/Feature/Imports/ImportRunEngineTest.php` (create, prepare, reach/copy/verify, deploy, finish; failed copy and Retry; ticks and a restart create nothing twice; skip with confirmation; cancel; kept source; domain taken mid-run; value pasted while running; no server; notifications; Copy latest data; purge; a staging environment end to end; backup files from presigned links; too old a launchroomd). Sources and discovery with a fake reader (`tests/Support/FakeSourceReader.php`): `ImportSourcesTest.php` (connect, scopes, field errors, private network, roles, rate-limit pause and resume, token revoked mid-reading, removal). Pages, props without values, roles × routes, other teams, broadcasts and the channel: `ImportPagesTest.php`.

## 10. Decisions

- **D134** (2026-12-05): see the decision log.
