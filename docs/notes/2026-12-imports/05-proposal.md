# Imports: design proposal (2026-12-05)

Bring whole setups from other platforms into launchroom: apps, databases with their data, variables, domains, cron jobs, volumes. One project, several, or a whole team at once. Based on the research in 01 (what launchroom has), 02 (hosted platforms), 03 (self-hosted platforms) and 04 (Mobbin).

Working decision number: **D134** (imports), with sub-decisions per phase.

---

## 1. Principles

1. **Read only at the source.** launchroom never changes, stops or deletes anything on the old platform. Every screen that touches the source says so once.
2. **The old setup keeps serving until the user switches a domain.** An import creates a running copy on a launchroom address first. Traffic moves per domain, after the user has checked the copy.
3. **One normalized model, many readers.** Each source only translates its API into one `SourceInventory`. Everything after that (grouping, links, plan, run, UI) is shared and source-agnostic.
4. **Plan is pure, run is resumable.** The plan is computed by a pure function from the inventory and the user's choices, and recomputed on every change. The run executes the plan as items with persisted steps, idempotent per step, like server moves.
5. **Reuse the existing engines.** Projects are created through `ProjectBlueprint` and `ApplyBlueprint` (D44). Data comes in through D55 (`db_import` from a sealed URL or a chunked upload) and databases are prepared with `prepare_import` (D77). Domains use `AddDomain` and the move page's DNS checks.
6. **Nothing is guessed silently.** Every inferred link, grouping and translation carries its evidence and appears in Review. What can't be read or translated becomes a "Needs you" item with one question, never a broken app.

---

## 2. Architecture

```
Source (token)      Reader (per platform)      Planner (pure)             Run (ticks + events)
ImportSource  ───►  SourceReader::discover ──► SourceInventory ──►  ImportPlan ──► ImportRun
 sealed token        fixed hosts, rate limit    normalized Data      projects,      items per project,
                                                                     data, domains  per database,
                                                                     Needs you      per domain
```

### 2.1 ImportSource (new model, `isr_`)

- `team_id`, `kind` (enum `ImportSourceKind`: `dokploy`, `coolify`, `vercel`, `netlify`, `heroku`, `railway`, `render`, `supabase`, `fly`, `caprover`, `portainer`, `docker_host`), `label`, `base_url` (self-hosted only), `account` (display: account or team name read during verify), `scope` (team or org id at the source), `token` envelope-encrypted per row (`wrapped_dek`, listed in `SealedColumns`), `verified_at`, `expires_at`.
- The token is deleted when the import run finishes, unless the user keeps the source for a later import. The done screen recommends revoking it at the source (and, for Coolify, turning the API off again).
- Policy: owner and admin only (it reads every secret of the old platform). Audited: `import.source_connected`, `import.source_removed`.

### 2.2 SourceReader (one class per platform)

`App\Services\Imports\Readers\{Kind}Reader implements SourceReader`:

- `verify(token, baseUrl): SourceAccount` (account name, scopes we got, missing scopes as typed reasons).
- `discover(source): SourceInventory`, paginated, behind a per-source token-bucket limiter (Railway's free plan allows 100 requests per hour, so discovery reports progress and resumes).
- HTTP through `SafeHttpClient`. Hosted readers have a fixed host allow-list (like `DnsProviderVerifier`). Self-hosted readers take the user's URL, with the owner-only LAN override for a panel on a private address.
- Only documented endpoints. No undocumented Heroku services, no scraping.
- Repo config files are read through the team's git connection (`ConnectedRepositoryLookup`) when the API lacks something: `vercel.json` (crons, redirects), `netlify.toml` and `_redirects`, `Procfile`, `app.json`, `railway.json/toml`, `render.yaml`, `fly.toml`. These parsers are pure and live in `App\Support\Imports\ConfigFiles`.
- Contract tests per reader against recorded, scrubbed API responses in `dashboard/tests/Fixtures/imports/{kind}/`. A reader change without a fixture change fails review.

### 2.3 SourceInventory (Data, normalized)

```
SourceInventory { source, account, readAt, projects: SourceProject[], warnings }
SourceProject   { ref, name, environments: SourceEnvironment[] }
SourceEnvironment { ref, name, isProduction, services: SourceService[], databases: SourceDatabase[] }
SourceService   { ref, name, kind app|static|worker|cron|image|compose,
                  git {provider, repo, branch, rootDir}?, image?, build {builder, dockerfile, target, commands}?,
                  start, release, port, healthPath, replicas, schedule?, volumes[], domains[], variables[],
                  hostnames[] (how others reach it), unsupported[] (typed: serverless, edge, forms, …) }
SourceDatabase  { ref, name, engine, version, flavour?, hostnames[], databases[], users[],
                  access: DataAccess (see §4), sizeBytes?, volumes[] }
SourceVariable  { key, value? (sealed), readable bool, secret bool, reference? (source syntax, unrendered),
                  environments[] }
SourceDomain    { hostname, redirectTo?, www?, path?, dnsHost (the source when it hosts DNS) }
```

- Values are held sealed from the moment they are read: the inventory is stored encrypted on the run (per-run DEK), never logged, and deleted 7 days after the run finishes.
- `readable: false` is the "value unknown" state: Vercel and Netlify secret variables, Railway sealed variables, every Fly secret, Coolify locked variables.

### 2.4 ImportPlanner (pure)

`App\Support\Imports\ImportPlanner::plan(SourceInventory, ImportChoices): ImportPlan`. No database access, no HTTP, fully unit tested with inventories built from the fixtures.

Steps, in order:

1. **Hostname index.** Every database and service hostname the inventory knows (Dokploy `appName`, Coolify `uuid`, CapRover `srv-captain--<app>`, compose service names, Railway `*.railway.internal`, platform public proxy hosts).
2. **Link inference** (strongest first, each with evidence text):
   1. explicit links (Railway `${{Postgres.DATABASE_URL}}` unrendered references, Heroku add-on attachments, Render `fromDatabase`, compose `depends_on`, Coolify `connect_to_docker_network`);
   2. a variable value containing an indexed hostname (URL forms incl. JDBC, and `*_HOST` with sibling `*_PORT/_USER/_PASSWORD/_NAME` keys grouped by prefix);
   3. matching credentials (user, password, database equal to a known database's) for apps that use an IP or a public proxy host;
   4. shared network membership (plain Docker and Portainer only; on Dokploy and Coolify everything shares one network, so it means nothing there).
3. **Grouping into launchroom projects.** Start from the source's own projects. Then join every set of apps that share one database into one project (union-find over links). This is the central-database rule: apps from three Dokploy projects that all use `postgres-main` become one launchroom project, named after the largest source project, with a line in Review saying why. launchroom has no cross-project connections and gets no global database. There is no split option (owner decision 4).
4. **Translation** into one `ProjectBlueprint` per project (with the blueprint extensions in §2.5), with `BlueprintNote` rows: translated, ignored, refused, warning. Linked variable values become launchroom references (`DATABASE_URL=${{postgres.DATABASE_URL}}`), keeping extra URL query parameters around the reference. A value that still points at the old platform after this (a public proxy host, a `*.railway.internal` name of something not imported) becomes a warning: "Still points at Railway".
5. **Data items** per database (§4), **domain items** per hostname (§6), **cron items** (§2.5).
6. **Needs you.** Every decision the plan can't make, as typed questions with one inline answer each (§7.3).
7. **Fit check** against the team's servers (memory, disk for data plus a safety margin, architecture, e.g. PostGIS amd64 only) via the existing `TemplateRoom` logic.

The plan is recomputed on every change in Review, so the screen always shows the real result of the user's choices.

### 2.5 Blueprint extensions (needed anyway, roadmap items)

- `kind: cron` with `schedule {cron, timeZone}` and `timeoutSeconds`, on a parent app (D51, D131).
- Several domains per service, with redirect and www (today one `domain`).
- Variables per environment kind: production values, plus preview values as preview-targeted variables (docs/06 precedence), so Vercel and Netlify preview values come across.
- A source reference per service (`origin {source, ref}`), stored on the created service as `imported_from` for re-import detection and the "Imported from Dokploy" line on the service.

Blueprint stays one project per blueprint. The run applies several blueprints.

### 2.6 ImportRun and items (new, modelled on server moves)

- `import_runs` (`irn_`): `team_id`, `import_source_id`, `status` (`ImportRunStatus`: `planning → running → needs_you → finished | finished_with_issues | cancelled`, transition table), the sealed inventory, the frozen `ImportPlan`, `started_by`, counters for the hero.
- `import_run_items` (`iri_`): `kind` (`project`, `database`, `volume`, `domain`), `position`, `depends_on` (a database item waits for its project item; a project's deploy waits for its data), `status`, `failed_step`, `message`, `expected_bytes`, `copied_bytes`, created ids (`project_id`, `service_id`, `import_run_id` of D55, `deployment_id`), `attempts`.
- Project item steps: `create` (ApplyBlueprint without deploy) → `prepare` (databases start alone, `prepare_import`) → `wait_for_data` → `deploy` → `health` → `ready`.
- Database item steps: `reach` (inspect via `db_import` mode `inspect`) → `copy` (`db_import` with `replace` into the prepared database) → `verify` (row counts per table for Postgres and MySQL, document counts for MongoDB, compared with the source when the inspect step could read them) → `done`.
- Advanced by `launchroom:imports:tick` every 15 s and by `DaemonTaskFinished` / deployment events, under a row lock, like `AdvanceServerMoves`. Each step records the ids it created, so a retry or a restart continues instead of creating twice.
- Concurrency: data copies use the server's heavy-backup slot (one at a time per server); project creation and deploys run in parallel up to a team limit (default 3). A whole-org import of 40 projects is just a longer queue.
- Retry and Skip per item. Skipping a database leaves it empty and its apps deployed against an empty database only after a confirm; skipping a project skips its items.
- Cancel stops queued items; created projects stay (listed on the run) so nothing half-made disappears without the user seeing it.

---

## 3. Sources and what each brings

| Source | Connect | Config | Variables | Data path | Gaps the user fills |
|---|---|---|---|---|---|
| Dokploy | URL + API key (owner or admin) | full API | clear text | public DB port (URL import), or its S3 backup files | external port to open; Redis starts empty |
| Coolify v4 | URL + token (`read`, `read:sensitive`); API must be turned on | full API | clear text, except locked | public DB port, or its S3 backups | locked values |
| Railway | account or team token | GraphQL; unrendered references | clear text, except sealed | turn on Public Access per DB (TCP proxy) | sealed values; volume files |
| Heroku | token, `read-protected` scope | Platform API + `Procfile`/`app.json` from repo | clear text | `pg:backups` URL (60 min link) or direct SSL connection | git link (pick repo), Scheduler jobs (no API) |
| Vercel | team token | API; crons from the API | clear text, except Secret | Marketplace DB connection string from its variables | Secret values; serverless-only code is flagged |
| Netlify | token | API + `netlify.toml`/`_redirects` | clear text, except secret (non-dev) | Netlify Database connection string | secret values; Functions/Forms flagged |
| Render | API key (read only possible) | API + `render.yaml` | clear text | `connection-info` external URL (IP allowlist) | allowlist entry for the launchroom server |
| Supabase | fine-grained token | API, mapped to the self-hosted Supabase template | API keys | temporary read-only login role via the session pooler | Storage objects (S3 keys from its dashboard), function secrets |
| Fly | read-only token | `fly.toml` + Machines API | none readable | `fly mpg proxy` run by the user, or upload | all secret values |
| CapRover | URL + password (session token) | `appDefinitions` | clear text | published port, or upload | volumes |
| Portainer | URL + API key | stack compose files | clear text | published port, or upload | everything outside the stack file |
| A Docker host | add it as a launchroom server | read-only inspection task (phase 3) | from `docker inspect`, diffed against the image | same-host copy (phase 3) | host crontabs |

Supabase is special: a project becomes the self-hosted Supabase template (D44) plus a full dump including the `auth` and `storage` schemas restored with the Supabase roles present. This needs its own verification and comes last among hosted sources.

---

## 4. Data

### 4.1 Paths, best first

1. **Connection URL, pulled by the target server** (exists, D55). launchroomd pipes the dump tool into the restore in a throwaway container. Fastest, no file on the control plane, works for any size within the 6 h deadline. Needs the source reachable from the target server; the reach step tests it before anything else and, if it fails, shows the platform-specific unlock steps (Dokploy external port, Coolify "Make it public", Railway Public Access, Render allowlist with the server's IP, Supabase session pooler).
2. **A dump file at an HTTPS URL** (new: `db_import` source `remote_file`). For Heroku `pg:backups` links and S3 objects (Dokploy and Coolify write their backups to S3, and Dokploy's API returns the destination keys). launchroomd streams the file straight into the restore, with the same format sniffing as uploads (Dokploy's `.sql.gz` files are custom-format dumps, so the content decides, not the name). The URL is sealed to the server like `SOURCE_URL`. Presigned S3 URLs are generated by the dashboard from the destination keys and never stored.
3. **Upload** (exists): the user runs one documented dump command and drops the file in. The fallback for Fly and anything private.

### 4.2 Engines

- Postgres, MySQL/MariaDB, MongoDB: all three paths.
- Redis, Valkey, KeyDB, Dragonfly: start empty by default ("Used as a cache, so it starts empty"). A persistent Redis (AOF on, or used as a queue) gets a Needs-you question. RDB import is a later addition.
- ClickHouse: not in phase 1; noted.
- Postgres extensions: pgvector and PostGIS map to flavours (D132); TimescaleDB and others are a Needs-you with "Keep it on the old platform for now" as the answer.
- Credentials: the launchroom database keeps launchroom-generated credentials, and every linked consumer gets a reference. The old password is never reused. Extra roles from a central database are a warning with the list of roles.

### 4.3 Writes during the copy

The first copy runs while the old app keeps serving. Before switching a domain, the cutover screen offers **Copy latest data**: the user puts the old app in maintenance or stops it at the source (we say exactly where), launchroom re-runs the copy with replace, then the domain is switched. Logical replication for near-zero downtime is a later phase, only for Postgres sources that grant a replication role.

### 4.4 Volumes and object storage

- No platform offers a volume download. Volumes are created empty with a Needs-you row offering an upload (`.tar`, `.zip`, D55) and the one command that makes the archive on the old host.
- Object storage (Supabase Storage, Railway buckets, Vercel Blob) is a later phase. Phase 1 lists it on the done screen as "Stays on Supabase" with the reason.

---

## 5. Edge cases and how they resolve

### 5.1 Grouping

| Case | Result |
|---|---|
| Central database used by apps of several source projects, same logical database | One launchroom project with all those apps and the database. Review says which apps joined and why. |
| Central database server, each app with its own logical database (`/app1`, `/app2`) | One launchroom project (owner decision 4). The database server is imported once with all its logical databases. |
| App linked to two databases that other apps also use | The union of everything connected becomes one project. Review shows the chain. |
| Compose stack plus separate databases it reaches by hostname | The stack's services and the databases join one project; compose services go through the D44 translator. |
| A database nobody links to | Imported as its own project (or into a chosen one), marked "No app uses this". |
| App that talks to another app by internal hostname | Same project, a connection, the value becomes `${{api.PRIVATE_URL}}` style. |
| Environments: Railway environments, Heroku pipeline stages, Coolify environments, Vercel preview | Production becomes the launchroom production environment. A second long-lived environment (staging) becomes a persistent environment. PR environments become preview settings, not copies. |

### 5.2 Things that don't map

| Case | Result |
|---|---|
| Serverless-only code (Vercel `api/` without a framework, Netlify Functions, Supabase Edge Functions) | "Can't import" with the reason, before the run. |
| Host networking, privileged, devices, Docker socket mounts (Portainer agents, watchtower, the old proxy) | Refused with the D44 notes; infrastructure containers are skipped as "Part of the old platform". |
| Bind mounts to host paths | An empty volume with an upload row. |
| Locally built image without a git source | "Can't import": needs the repository. |
| Private registry image | Needs you: registry credentials (D91). |
| Traefik middlewares | Known ones translate (https redirect, www redirect, strip prefix, basic auth with a readable password, IP allow-list); the rest are notes. bcrypt basic auth hashes need a new password. |
| Platform's own subdomains (`traefik.me`, sslip.io, `*.vercel.app`, `*.up.railway.app`) | Dropped; launchroom gives its own address. |
| Wildcard domains | Note until custom wildcard domains exist (B15). |
| Vercel crons (an HTTP GET on a path) | A cron service that requests the path on the app (see open question 3). |
| Heroku Scheduler, Netlify scheduled functions without schedule in the repo | Needs you: "Add the schedule" with the command prefilled when known. |

### 5.3 Conflicts and limits

| Case | Result |
|---|---|
| Domain already used by another launchroom project | Needs you: "Move it here" (owner/admin) or "Leave it". |
| Project name taken | Next free name, editable in Review. |
| Database bigger than free disk on the target server | Needs you: pick another server or free disk; the fit check names both numbers. |
| Newer major version than launchroom offers | Needs you with the D55 message; offer the newest supported version only when a dump of that version restores (Postgres dumps of newer majors are refused). |
| Same source project imported twice | Detected through `imported_from`; Review marks it "Already imported" and leaves it out unless the user adds it as a second copy. |
| Source token expires or is revoked mid-run | Items that still need the source pause with "Reconnect Railway"; data copies already sealed to a server continue. |
| Rate limit hit | Discovery and runs back off and show "Waiting for Railway's rate limit, continues at 14:20". |
| Control plane restarts mid-run | Ticks resume from persisted steps; the run page shows "Picked up where it stopped at 14:02". |

---

## 6. Domains and cutover

- Domains are added to the imported services during the run (`AddDomain`, several per service) but serve nothing until DNS points at launchroom. Each service is reachable on its launchroom address from the start.
- The cutover page per run lists every hostname with the source that serves it now and a two-box diagram (old platform, launchroom) with a "serves traffic" pill.
- Order per domain: **Open launchroom address** and confirm it works, optional **Copy latest data**, then the DNS records (A or CNAME, copy buttons, provider help through the existing `DnsZoneResolver`), then a live wait until the check turns green (existing `DnsCheck` and `EdgeReachability`). Lower the TTL a day ahead is a hint shown when the current TTL is above 1 hour.
- When the source hosts the DNS (Vercel DNS, Netlify DNS), the records shown are its records, and the hint says where to change them there. launchroom never writes DNS records (unchanged rule).
- Certificates are issued on first request after the switch (on-demand TLS), so a domain has a gap of seconds. More than 40 domains under one registered domain in a week shows the Let's Encrypt limit as a warning.

---

## 7. Experience

Full design in 04 §Synthesis. Summary of the flow and the decisions it encodes:

### 7.1 Entry points

- New project → **Import from another platform** (beside repository, template, Compose).
- First-run setup's last step and the empty projects page: one quiet row "Moving from another platform? Import your projects".
- ⌘K "Import projects".

### 7.2 Steps

1. **Source**: logo tiles in three groups (hosted, self-hosted panels, a Docker host). One line per tile of what comes across.
2. **Connect**: one token field, "Where to find it" as a path under the label, a box **What launchroom can do with it** (read-only rows) and the sentence "launchroom only reads from Dokploy. Nothing there is changed." Missing scopes fail in place with the exact scope.
3. **Choose**: a count sentence ("Found 6 projects with 11 apps, 4 databases and 9 domains"), **Everything / Choose projects**, source project cards with ready / needs a choice / can't import per item.
4. **Review**: a stat strip of what gets created, one mini canvas per launchroom project (same nodes as the canvas), the grouping line where apps were joined, **Needs you** with only the decisions, everything else folded ("21 of 24 map without changes"), and a consequence line ("Copies about 14 GB. Your apps on Dokploy keep running until you switch domains."). Primary **Start import**.
5. **Import run**: its own page, a sidebar entry while it runs, a notification when done or when it needs the user. Hero count, a step list per project, a transfer bar per database, Retry and Skip on items.
6. **Done**: never greener than its worst row; next steps as rows; **Switch domains**.
7. **Cutover**: §6.

### 7.3 Needs-you question types

`value_unknown` (paste the value; key, environments and last change shown), `choose_server`, `name_taken`, `domain_taken`, `reach_database` (unlock steps per platform, Check again), `registry_credentials`, `volume_data` (upload or start empty), `persistent_redis`, `unsupported_extension`, `cron_schedule`, `pick_repository` (Heroku). Each type has one component; the list is the only place a run waits on the user.

### 7.4 New components

`CountSentence`, `ScopeRows`, `SourceProjectCard`, `TrafficSwitch`, `TransferBar`, the run page shell. Reused: `Wizard`, `ChoiceTiles`, `OptionCards`, `LiveWait`, `StepList`, `AttentionSummary`, `HeroCard`, canvas nodes, `note-list`.

---

## 8. Security

- New R-entry in docs/09: import sources hold tokens that read every secret of another platform. Envelope-encrypted per row, owner/admin only, deleted after the run by default, never sent to launchroomd (servers get only sealed per-task URLs).
- Inventories and plans with values are sealed per run, `$hidden`, never in Inertia props: the browser receives keys, kinds and "has a value" flags, never values.
- Readers follow R5: fixed hosts for hosted platforms, `SafeHttpClient` with the LAN override for self-hosted panels, response size limits, timeouts, no redirects off the host.
- Presigned S3 URLs for backup files are created right before the task and sealed into it.
- Nothing ever runs on the old platform's hosts. No SSH, no exec into foreign containers. Same-host reading of foreign Docker state (phase 3) is a read-only typed inspection task with its own guard allow-list and R-entry.

---

## 9. API and CLI

- Ability `projects:import` (included in Full access, D113).
- `POST /api/v1/imports/sources`, `GET …/sources/{s}/inventory`, `POST /api/v1/imports` with choices, `GET /api/v1/imports/{run}` with items, `POST …/items/{i}/retry|skip`, answers to Needs-you questions.
- CLI `launchroom import` (interactive: pick source, paste token, choose, review in the terminal, follow progress) and `launchroom import status`.
- Phase 2.

---

## 10. Phases

1. **Engine plus Dokploy, Coolify and Railway.** ImportSource, readers for Dokploy, Coolify and Railway, inventory, planner with link inference and grouping, blueprint extensions (cron kind, several domains), ImportRun with items, data path 1 (URL) and 2 (S3 backup files), Needs you, the full UI flow, cutover page, docs on the site, contract fixtures, an e2e test against a Dokploy and a Coolify running in the dev stack.
2. **Hosted platforms with good APIs.** Heroku, Vercel, Netlify, Render, the "Request a path" cron, the repo config parsers, data path 2 for Heroku backups, preview values, API and CLI.
3. **The hard ones.** Supabase (template + auth/storage schemas), Fly, CapRover, Portainer, a Docker host via read-only inspection, same-host installs (side-by-side mode with the old proxy on 80/443, scoped firewall exception or stopped-source volume copy), Redis RDB import, object storage, logical replication for Postgres.

Each phase ends with the full gates and a real e2e import.

---

## 11. Owner decisions (2026-12-05)

1. **Phase 1 sources: Dokploy, Coolify and Railway.** Railway moves from phase 2 into phase 1, to prove the reader design on a GraphQL API with reference variables and sealed values.
2. **Same-server installs: phase 3.** Phase 1 supports a new server while the old one keeps running.
3. **HTTP crons: a new "Request a path" cron**, run by launchroomd as a typed HTTP request to the app's private address. Built with the Vercel reader (phase 2).
4. **Central database: always one project.** No split option, also when the apps use separate logical databases on that server. `split_central_database` is dropped from the Needs-you types, and §5.1's second row reads "One launchroom project".
5. **Source tokens** (not asked back, proposal default): deleted when the run finishes, with an opt-in to keep the source connected.
