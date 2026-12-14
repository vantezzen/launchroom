# RS: design for the shared Next.js cache, bucket replication, external services, bot protection and DNS changes

Research note (2026-12-13), workstream RS of [brief.md](brief.md), owner items 3, 4, 7, 9 and 10. Read against docs/01 (non-goals), 04 §12.1, 05 §4 §5, 06 §3 §5, 14 §16 (D150), 22 §6 (web firewall, D147 rate limits), the cloud notes ([03](../2026-12-cloud/03-execution-model.md), whose fit test is binding, [04](../2026-12-cloud/04-review.md), [05](../2026-12-cloud/05-proposal.md)) and the code named below. Fit test columns: W word, P place, C connect, A apply, E environments, 1 one server, D desired state, Po portable.

Nothing here is built. Each section ends with what the owner has to decide; the list is repeated at the end with a build order.

---

## 1. Shared Next.js cache when replicas > 1

### Where we are

- The adapter (`packages/next-adapter`, vendored into `daemon/internal/build/nextadapter`) ships no cache handler on purpose: a Redis client would break "zero runtime dependencies". `LAUNCHROOM_NEXT_CACHE` is reserved; any value other than `local` makes the adapter warn (`cache-handler-missing`) unless `next.config` sets `cacheHandler`/`cacheHandlers` (kept, reported as `summary.next.cacheHandler`).
- The manifest warns about ISR routes without a shared handler; the dashboard drops `isr-cache-warning` at one replica (docs/04 §3).
- Scaling (replicas) is a `restart` change: same image, no rebuild (docs/04 §8). That matters for how the handler is wired.
- Next has two handler APIs (verified against nextjs.org, docs updated 2026-10-14): `cacheHandler` (singular, stable since 14.1: ISR, route handler responses, fetch cache, optionally images; methods `get`, `set`, `revalidateTag`, `resetRequestCache`) and `cacheHandlers` (plural, stable since 16.0: `'use cache'` as `default`, `'use cache: remote'` as `remote`; methods `get`, `set`, `refreshTags`, `getExpiration`, `updateTags`, with tag coordination across instances described in the docs). Next's own example (`examples/cache-handler-redis`) uses the `redis` npm client.

### Where the Valkey lives

| Option | For | Against |
|---|---|---|
| **A. A visible Valkey node, added and connected automatically** (recommended) | Passes every fit test point: it is a Database node with an edge, status, memory, logs. Users see what runs and what it costs. Works with previews, promotion, `launchroom.json`, blueprints and server moves as any database does. No hidden service to explain. | One more node on the canvas the user didn't draw. Needs a cache profile on Valkey (no persistence, eviction, no backups), see below. |
| B. Reuse a Valkey/Redis the app already connects to | No extra memory. | Queues (BullMQ, Sidekiq, Laravel Horizon) need `noeviction`; a cache needs `allkeys-lru`. Sharing either loses jobs when the cache evicts, or fills memory and makes the queue refuse writes. Only safe when that Valkey already uses an eviction policy, which launchroom can't know from the app. |
| C. A hidden per-project cache | No canvas change. | Fails P ("nothing a project runs may be hidden"), has no status or memory line, surprises on server moves and backups. The review's yardstick (no loose pieces) rules it out. |
| D. A per-server shared cache (a system container) | One Valkey for every app on the server. | Cross-team and cross-project data in one process, a new system container class, key isolation by convention only, fails P and the guard's model. No. |

**Recommendation: A**, one cache node per Next.js app service (slug `<app>-cache`, display name "web cache"), never shared with queues. B only as an explicit choice in the review ("Use `redis` instead"), offered when the connected Valkey's engine settings already say `allkeys-lru` (which they don't today, so not in the first version).

### How it is created

- **Trigger**: a staged change that sets replicas above 1 on an App service whose last build used the deployment adapter (`summary.next` present) and has no own `cacheHandler`/`cacheHandlers`. A second server alone changes nothing: replicas are counted per service, not per server.
- **In the same staged change set**, as separate rows the user can discard: "Add web cache (Valkey, 64 MB)" and "Connect web to web cache". Review & apply shows them with one line why: "Replicas of a Next.js app share pages and revalidations through it." Discarding them stores the service setting **Shared cache: off** so the next scale-up doesn't add them again (Settings → Scale, "Shared cache: automatic / off").
- **Existing multi-replica Next apps** at the update: no automatic change (nothing is staged without the user). The service's Scale settings and the existing warning offer "Add a shared cache" which stages the same two rows.
- **The connection** is a new connection style for Valkey targets from a Next.js app: `LAUNCHROOM_NEXT_CACHE=redis` (a build variable, see wiring) and `LAUNCHROOM_NEXT_CACHE_URL=${{web-cache.REDIS_URL}}` (runtime, secret by reference). Ordinary connection-owned rows: deleting the edge removes them.

### Wiring the handler (packages/next-adapter, launchroomd build)

- **Handler code**: two modules in the adapter package, `cache-handler.js` (the `cacheHandler` class) and `use-cache-handler.js` (the `cacheHandlers` object for `default` and `remote`), with a **built-in RESP2 client over `node:net`** (AUTH, GET, SET with PX, DEL, MGET, HSET/HGETALL for tag timestamps, pipelining on one socket, 100 ms command timeout, reconnect with backoff). About 300 lines; it keeps "zero runtime dependencies", which removes the README's reason for not shipping one, and the vendored, checksum-pinned delivery stays as it is.
- **Failure behaviour**: the handler must never fail a render. Any error or timeout is a miss (`get` returns `undefined`, `set` swallows its error, per Next's error-handling guidance), and after three failures in a row it uses a bounded in-memory LRU of its own for 30 s before trying the socket again. So the app keeps serving when the cache node or its server is down; it only loses sharing.
- **Keys**: entries under `lrn:<deploymentId>:<key>` (opaque Next keys kept whole, as the docs require), so a new deployment never serves HTML that points at the previous deployment's assets. TTL from `expire` (no TTL for `Infinity`), entries over 8 MB skipped. Tag timestamps in one hash per service (`lrn:tags`), read once per request in `refreshTags`, written in `updateTags`/`revalidateTag`; tags stay valid across deployments so `revalidateTag` after a deploy still works. `images.customCacheHandler` stays off (image entries are large; local disk is fine).
- **Injection, build time**: when the build sees `LAUNCHROOM_NEXT_CACHE=redis`, `modifyConfig` sets `cacheHandler` and `cacheHandlers.{default,remote}` to the handler files and `cacheMaxMemorySize: 0` for the singular handler; `finalize` makes sure the files are inside `.next/standalone` (to verify against 16.2 and 16.4: whether Next's trace includes a handler path outside the project; if not, the adapter copies the files into `<distDir>` before the build and points the config there). A user's own handler still wins (`cache-handler-kept`).
- **Why build time and not always-on**: an always-injected handler that falls back to Next's default when no URL is set would have to import Next internals (`next/dist/server/lib/incremental-cache/file-system-cache`, `cache-handlers/default`), which move between minors. Build-time injection costs one rebuild, and the change that adds the cache deploys anyway (the build variable changes the build key, the plan says "Rebuild: shared cache"). Scaling later between 2 and 5 stays a restart.
- **Build-time prerenders**: with a custom handler, the first request for a prerendered page is a miss and renders once per deployment (then shared). Seeding the handler from the build output (as some community handlers do) is a later improvement; check how the adapter-era `server/route-cache` seeds interact first.
- **`summary.next.cacheHandler`** becomes `false | "launchroom" | "own"`; the plan chip reads "Shared cache (web cache)".

### The cache node

- A Valkey database with a **cache profile** (a `DatabaseFlavour`-like setting of the Valkey engine, the pgvector/PostGIS precedent D132): `maxmemory` from the node's size (default 64 MB, previews 32 MB), `maxmemory-policy allkeys-lru`, `save ""`, `appendonly no`. Backups page: "A cache: nothing to back up." No PITR, no copy-data, major upgrades recreate it empty. Memory cost: Valkey idles at about 8 to 10 MB plus the configured maximum, so about 75 MB at the default.
- Placed like any database (one replica, its own server); replicas on another server reach it through ambassadors over the mesh (docs/05 §3). If that server goes down, the handler degrades to local caches (above).
- **Previews**: the node is part of the graph, so previews get it empty like other stateful services, at 32 MB, and it hibernates and wakes with the app's group (D115). A preview running one replica still uses it, which is harmless.
- **Back to one replica**: nothing is removed automatically (launchroom never removes a node with data on its own). The node keeps working (it also survives app restarts) and shows a calm line "Only needed with more than one replica" with **Remove**, which stages the node and edge removal (and a rebuild without the handler).

### Fit test

W pass (Valkey database, connection), P pass (a visible node), C pass (an edge with a framework-aware style), A pass (staged rows), E pass (graph copy, previews empty), 1 pass (only appears with replicas > 1), D pass (an ordinary workload; nothing new in the protocol), Po pass (Redis protocol; the handler is plain JS that also works off launchroom with `LAUNCHROOM_NEXT_CACHE_URL`).

### Cost

- Adapter: M (two handlers, RESP client, tests against a real Valkey in `make test-next-adapter`, version matrix 15.4 to 16.4 for `cacheHandlers` availability: on 15.x only the singular handler is set).
- launchroomd: S (vendor the new files; the build variable is already passed through; `summary.next` field change in `state/build_results.go`).
- Dashboard: M (cache profile on the Valkey engine driver, the staging hook on replica changes, connection style, Scale setting, canvas line, plan chip, docs/04 §12.1 and the site page).
- Protocol: none beyond the summary field. Caddy: none.

### Security

The cache holds rendered HTML and data, including anything an app renders per user if it marks it cacheable (the same risk as today's local cache, now shared across replicas). Valkey is password-protected, on the environment network only, never public (no domain allowed on a cache-profile node). Anyone who can write to it can poison pages, which is why it is never shared with other services by default. The URL reaches the app as a secret reference, never in the build output (runtime variable).

### Owner decisions

1. Approve option A (a visible node, one per app) and the 64 MB default.
2. Build-time injection (one rebuild when the cache is added) instead of an always-on handler that depends on Next internals.
3. Keep the node when replicas return to 1 (recommended), or stage its removal automatically.

---

## 2. Bucket replication to multiple servers

### Constraints

- versitygw (the only `StorageEngine`) has no replication. It does have bucket event notifications (`--event-webhook-url`, Kafka, NATS, RabbitMQ; versitygw wiki "Global Options"), which an event-driven sync could use.
- A Bucket service is placed like a database: one replica, pinned to its volume's server. Volume backups (restic) cover it; D150 can put an environment's files at a provider.
- `object_copy` (docs/03 §13.7, `internal/objectcopy`) already streams, does multipart above 64 MiB and skips objects whose size and ETag match, recording the source ETag as `lr-source-etag` metadata, so multipart copies compare correctly. It never deletes. Its skip check is one HEAD per object, which is fine for a move and too slow for a sync every few minutes on many objects.
- MinIO community edition: maintenance mode December 2025, repository archived in 2026, `minio/minio` images removed from Docker Hub in September 2026 (several reports, e.g. vonng.com, stormdevelopments.ca). Not an option.

### Options

| Option | Consistency and failover | Cost | Verdict |
|---|---|---|---|
| **A. Standby copy**: a second versitygw workload of the same Bucket service on another server, kept in sync by launchroomd; promoted by hand | Asynchronous. Apps always talk to the primary (read-after-write as today). RPO = sync interval (default 1 min). Failover is a staged action. | M | **Recommended for 1 to 2 servers** |
| A2. A with event-driven sync (versitygw webhook to launchroomd) | RPO seconds | A + S to M: a receiver reachable from the environment bridge (the WAF events precedent uses host networking; a bucket container is on a bridge, so it needs a gateway listener like the build network's registry forwarder) | Later, if one minute is too much |
| B. Garage as a second storage engine (`StorageEngine::Garage`, replication factor 2) | Synchronous quorum. With RF 2 in `consistent` mode, one node down leaves the data **read-only** (writes fail); `degraded`/`dangerous` modes keep writing but lose read-after-write. True multi-node, geo zones. | L: a clustered workload (one Garage node per server knowing the others, `rpc_secret`, RPC port over the mesh, layout changes on add/remove server), a new shape for the dashboard and launchroomd. AGPL-3.0 image (fine unmodified). Missing S3 features apps may use: versioning, object lock, bucket policies, notifications. Engine switch needs a copy. | Later, for 3+ servers |
| C. SeaweedFS | `filer.sync` between clusters, async active-active | L+: master, volume, filer and S3 components; heavy for one or two servers | No |
| D. MinIO site replication | Active-active | Archived, no images | No |
| E. Backups and D150 as the answer | RPO = backup schedule, RTO = restore time; or the provider's durability with D150 | None | Already there; say it plainly in the UI either way |

### Recommended design (A)

- **Where**: Bucket Settings → Source → **Copy on another server**: pick a server (only offered when the team has another server with the Run apps role). Staged change. The node shows "Copy on fra-2, in sync" or "Copy on fra-2, 4 min behind".
- **Workloads**: the standby is a second placement of the same service instance with its own volume and the same engine root keys. It is not routed, not a connection target, and has no domain. It is excluded from the normal "one replica" rule by a role on the placement (`standby`), not by a second service.
- **Sync, as desired state**: a NodeState list on the primary's server, `bucketMirrors[] {workload, buckets, target {meshAddress, port}, keys (sealed), intervalSeconds}`, behind daemon feature `bucketMirror`. launchroomd runs it in its own loop (like the cron minute loop), so syncing continues while the dashboard is down (fit 7). Each pass lists both sides (ListObjectsV2, both in memory, compared by size and source ETag, no HEAD per object), copies the difference with `objectcopy`, then deletes on the standby what the primary no longer holds. A pass that would delete more than 10 % of the standby's objects (or more than 1,000) stops and reports instead: a mass deletion on the primary is a job for backups, not something to mirror at once. Copies take the heavy-work slot like backups.
- **Report**: `Report.bucketMirrors[] {workload, lastPassAt, lagSeconds, objectsBehind, error}`; alert `bucket_copy_behind` after 30 minutes behind.
- **Failover (manual)**: when the primary's server is offline, the bucket's page and the server-down flow (docs/14 §5.3) offer **Serve from the copy on fra-2**: a staged change that makes the standby the primary placement. Apps keep the same variables (the endpoint is the service slug through ambassadors, keys are the same), so they only follow the routing change. Shown before confirming: "Files written in the last N minutes before fra-1 went offline may be missing." When fra-1 returns, its old workload is not started (placements changed) and its volume is kept as "left behind on fra-1"; a one-time comparison lists objects that exist only there with **Copy them over** (an `object_copy` task, nothing deleted). Then the user can make fra-1 the new standby.
- **No automatic failover**: two nodes have no quorum; a network split would leave two primaries taking writes. Same stance as databases (no HA Postgres by default).
- **Previews**: never get a standby (empty buckets, nothing to protect). Not promoted (a placement setting of the instance, `never` like D150's backing). A bucket at a provider (D150) can't have a standby: the provider keeps the files.
- **Backups**: still from the primary only.

### Fit test

W pass ("copy", a Bucket setting), P pass (an option of a node), C pass (unchanged), A pass (staged), E pass (lasting environments only), 1 pass (offered only with a second server), D pass (a NodeState list, runs without the dashboard), Po pass (S3).

### Cost

- launchroomd: M (`internal/objectcopy` gains a listing diff and a delete pass with the safety cap; a mirror loop; report fields; integration test with two versitygw workloads on two dind servers over the mesh).
- Protocol: NodeState list, report fields, feature flag, schema and fixtures.
- Dashboard: M (standby placement in the placer and scheduler, settings, status, failover action and the left-behind comparison, alert, docs/14 new section, docs/04 §10). Caddy: none.
- Memory: a second versitygw (about 30 to 50 MB) plus the disk of a full copy.

### Security

The standby holds the same data and the same root keys; the copy runs over the encrypted mesh only. Keys reach launchroomd sealed to the server like D150's copy tasks. The delete cap limits what a compromised or buggy primary can wipe on the standby in one pass; backups stay the real protection.

### Owner decisions

1. Standby copy with manual failover for 1 to 2 servers (recommended), Garage later for 3+.
2. Default interval (1 minute) and whether deletions are mirrored at all (recommended: yes, with the cap).
3. Whether the event-driven variant (A2) is worth a listener on the bridge gateway.

---

## 3. A general external service node

### Shape

A canvas node that runs nothing and provides connection variables per environment: a remote Postgres, Postmark, Resend, SES, a SaaS API key set. The cloud notes named it the best unused extension point (03 §2, §4); the review rated it "maybe later" because shared variables (docs/06 §3.1) already hold `RESEND_API_KEY` once per project and because a node "runs, has a status, logs and resources" (fit test P).

What the node adds over shared variables: it is visible on the canvas next to what uses it, an edge gives framework-aware names (Laravel `MAIL_*`, `DB_*` parts from a URL), per-environment values without a variable matrix, a defined preview story, and an import target.

### How it differs from D150's Bucket backing

| | Bucket at a provider (D150) | External service |
|---|---|---|
| Node | A Bucket that can also run locally | A node that never runs |
| Per environment | "On this server" or a provider | Values only; no local mode |
| Previews | Default: their own local bucket | No local stand-in: separate values, or left out (below) |
| Backups | "The provider keeps the files" | Same message |
| Variable names | The Bucket's fixed `S3_*` | Defined by the preset |

Rule to keep the model clean: **things launchroom can run (databases, buckets) get an "at a provider" backing on their own kind; things it doesn't run (email APIs, SaaS) are external services.** A remote Postgres sits in between; see "Databases" below.

### Word

The fit test asks for an existing word. Candidates: "External service" (uses "service", says what it is), "Service elsewhere", "Provider" (D150 already says "At Cloudflare R2"). **Recommendation**: the Add sheet entry **External service** ("Connect your apps to something that runs elsewhere"), the node line **At Postmark** (or "At db.example.com") and 0 MB, consistent with D150. Internally `ServiceKind::External`.

### Presets

| Preset | Fields (secret in bold) | Provided variables and connection styles |
|---|---|---|
| Postmark | **server token**, from address | `POSTMARK_API_TOKEN`; Laravel `MAIL_MAILER=postmark` + its token name; SMTP style (`smtp.postmarkapp.com`, token as user and password) |
| Resend | **API key** | `RESEND_API_KEY`; Laravel `MAIL_MAILER=resend` + key; SMTP style (`smtp.resend.com`) |
| Amazon SES | region, **access key id**, **secret** (or SMTP credentials) | AWS SDK names; Laravel `MAIL_MAILER=ses`; SMTP style |
| SMTP (any) | host, port, user, **password**, TLS | `SMTP_URL`, `MAIL_*` for Laravel, `EMAIL_URL` for Django (django-environ) |
| Postgres URL | **URL** (parsed into parts on save) | Same styles as a Postgres database: `DATABASE_URL`, Laravel `DB_*`, parts; adds `pdo_pgsql` to PHP builds like a connected database (D71) |
| MySQL URL, Redis URL | **URL** | As the matching engine |
| Key/values | up to 16 rows, each marked secret or not | The keys as written |

Framework variable names per preset must be checked against each framework's current config before shipping (Laravel's Postmark and Resend key names changed between versions).

### Secrets

Values are ordinary per-environment variable rows of the node (secrets envelope-encrypted, masked, never serialized, docs/06 §3.5) plus `services.connection_variables` (D65) generated from the preset, so connections store references (`${{mail.POSTMARK_API_TOKEN}}`) and the resolver needs nothing new. Editing needs `variables.write`. The audit records field names only.

### Previews and environments

Per environment, the node's values are its own (production's token is not staging's). For previews, a setting on the node with three choices:
- **Use staging's values** (default when a lasting non-production environment has values),
- **Leave out**: the connection injects nothing in previews; the edge is drawn dashed with "Not in previews". This needs one resolver rule: references to an external service that has no values in this environment resolve to "absent" instead of failing the deploy, only for connection-owned rows, so a hand-written `${{mail.KEY}}` still fails loudly,
- **Use production's values**: off and locked while "production secrets must differ from preview" is on (docs/06 §3.7), the D150 rule.

Compare & promote: the preset and non-secret fields promote; secret values are `never` promoted (like domains and D150's backing).

### Health and status

No workload, so no logs, metrics or memory bar; the Logs and Metrics tabs say "Runs at Postmark: no logs here." Status, so the node doesn't look broken:
- **Configured** (values present for this environment) or **Missing values**.
- **Check** (on save and on demand, not on a schedule): a preset-specific read-only call through `SafeHttpClient` and the address guard (R5: public addresses only, the owner-only private-network override as in D150): Postmark `GET /server`, Resend `GET /domains`, SES `GetAccount`, SMTP `EHLO` + `STARTTLS` (no AUTH, nothing sent), Postgres/MySQL/Redis a TCP connect and TLS handshake (no login: the dashboard isn't where the app runs, and a login from the control plane is a new egress path for database credentials), key/values none. Result "Reachable, checked 2 min ago" or "Postmark refused the token". Scheduled checks are left out to avoid the dashboard calling third parties on a timer.

### Compile and protocol

The node has no `WorkloadSpec`; `DeploymentFactory::assertRunsSomething` refuses deployments as for a D150 bucket. Connections to it add no startup ordering, no network path and no ambassador. launchroomd learns nothing: **no protocol or daemon change.**

### Config as code, blueprints, imports

- `launchroom.json`: `services.mail: {"external": {"preset": "postmark", "values": {"FROM": "..."}}}`; secret values are never in the file (as for variables today); missing secrets show as "Missing values" after apply.
- Blueprints and templates: the preset and non-secret fields; secrets as inputs.
- Imports (docs/25): a database the user chooses not to copy ("Keep using it where it is") becomes an external service with the Postgres/MySQL/Redis URL preset in production, and previews **Leave out** by default (the importer can't create safe preview values). Email provider variables found in imported env (`POSTMARK_*`, `RESEND_API_KEY`, `MAIL_*` pointing at a known host) can be offered as an external service instead of loose variables.

### Databases

A remote Postgres as an external service has no local preview database. The alternative is D150's pattern on Database ("Production: at Neon. Previews: on this server"), which the review deferred until buckets prove it: it keeps local previews but needs "at a provider" exceptions in backups, PITR, upgrades, copy-data, imports and moves. Recommendation: Postgres URL preset now (imports need it), database backing later if users ask for local previews of remote databases.

### Fit test

W pass ("External service"), P soft fail (doesn't run; covered by the defined status and an explicit owner decision, as the review asked), C pass, A pass, E pass (per environment, defined preview choices), 1 pass (optional), D pass (nothing to converge), Po pass (env vars, SMTP, provider HTTP APIs).

### Cost

Dashboard M: `ServiceKind::External` and its predicates, a source Data with the preset, preset definitions (fields, variables, styles, check), the Add sheet entry and form, settings page, canvas glyph and line, connection styles, the "absent" resolver rule, promotion rules, `StageConfigFile`, `BlueprintValidator`/`ApplyBlueprint`, `ImportPlanner`, API and CLI, docs/04 §1, 06 §3.2, 18, 25 and the site. launchroomd, protocol, Caddy: none.

### Security

Credentials stay sealed variables. The check is the one new outbound path: fixed hosts per preset, or user-given hosts only through the address guard with a short timeout and size cap, no redirects to other hosts, no login for databases. A "Leave out" preview never sees production values.

### Owner decisions

1. May a node exist that never runs (fit test P)? Recommended yes, with the status above.
2. The word: "External service" with "At <provider>".
3. Preview default: staging's values, else Leave out; production's values only by opt-in under the secrets policy.
4. The rule "runnable kinds get a backing, the rest are external services", with remote databases as an external preset first.

---

## 4. Managed bot protection at the edge

### Goal

"Bot protection: on" on a domain: the edge shows a short proof-of-work page to browser-looking clients that haven't passed yet, the way the Anubis template does, without a separate service in front of the app.

### Anubis today

- MIT, Go, about 25k stars, frequent releases (v1.29 latest; v1.28 added WebAssembly proof-of-work with a JS fallback). Deployable as a reverse proxy or in subrequest mode (`forward_auth` to `/.within.website/x/cmd/anubis/api/check`).
- Its policy: weight-based rules; known search engines and "keep the internet working" paths (robots.txt, favicon, well-known) allowed; generic `Mozilla`/`Opera` user agents get weight and a challenge (metarefresh at low weight, proof-of-work difficulty 2 to 6 above); returns 200 for challenge and deny pages; in-memory store by default; the same Ed25519 key needed on every instance of a domain.
- Embedding: `github.com/TecharoHQ/anubis/lib` can't be consumed as a Go module today, because its `go:embed` assets are generated and git-ignored (issue #1587). The community Caddy modules (`crishoj/caddy-anubis`, `marpisco/caddy-anubis`, `kot.pink/caddy-anubis`) build from a prepared checkout and are young.
- launchroom's catalog template (`dashboard/resources/templates/anubis.yaml`, v1.28.2) is a proxy service in front of one app.

### Options

| Option | For | Against |
|---|---|---|
| A. Anubis as a system container on each edge, Caddy `forward_auth` to it for protected routes | Upstream maintains challenges and crawler rules | A new system container class (guard, pinned image, updates, health), one loopback round trip per protected request, policy file and `REDIRECT_DOMAINS` generated per edge, its own store and key handling. Against the owner's "without a separate service" in spirit. |
| B. Anubis compiled into launchroom-caddy | One process | Not buildable as a module today (#1587), a large and fast-moving dependency in the pinned edge image, community wrappers of uncertain maintenance. |
| **C. launchroom's own Caddy module `lr_bot_check`** (recommended) | The rate-limit precedent (D147: our own ~300-line module because the upstream one didn't fit). Stateless, typed config, fits the edge's modes and metrics. Can reuse Anubis's MIT crawler lists as pinned data with attribution. | We own the challenge page, the JS worker and the crawler list updates (with releases, like CRS). |
| D. Cloudflare Bot Fight Mode / Turnstile | Free, better signals | Only behind Cloudflare; the D47 token can't change zone security settings (a wider credential); Turnstile is a form widget needing app code, not an edge challenge. |

**Recommendation: C**, plus a line on domains Through Cloudflare (D147): "Cloudflare's Bot Fight Mode does this before requests reach your server" with a link; both can be on.

### Design of C

- **Setting** (domain routing editor, next to the IP allow-list and rate limits; custom and generated domains): **Off**, **Log only** (counts who would be challenged), **On**. Excluded paths (≤ 16, canonical-target matching like rate-limit exceptions). Applies instantly like other routing changes, audited, `projects.manage`. Previews: protected previews already require a session (forward auth), so the setting is copied but has no effect there.
- **Who is challenged** (first version, no weights): a request with a browser user agent (`Mozilla/`) and no valid pass cookie, method GET or HEAD, `Accept` including `text/html`. Everything else passes to the next layer: API clients, webhooks (Stripe, GitHub), `fetch` calls from a page that already passed (they carry the cookie), WebSocket upgrades (cookie), POSTs. Rate limits and the firewall still apply to them. This matches Anubis's core idea: scrapers pretend to be browsers; honest bots say who they are.
- **Always allowed**: `/robots.txt`, `/favicon.ico`, `/sitemap*.xml`, `/.well-known/*` (ACME, launchroom's checks), and verified crawlers: Googlebot, Bingbot, DuckDuckBot, Applebot and the like by user agent **and** their published address ranges (a list pinned in launchroomd and vocabulary.json, refreshed with releases like `CloudflareRanges`; user agent alone is trivially forged). A **Block AI crawlers** toggle (default off) denies the self-identified AI crawler user agents from Anubis's list with 403.
- **Challenge**: a 200 page from the edge (`Cache-Control: no-store`, `X-Robots-Tag: noindex`, no third-party assets, design-system styling, `prefers-reduced-motion`, text "Checking your browser, this takes a moment." with a live region for screen readers) that runs SHA-256 proof-of-work in a Web Worker (WebCrypto; difficulty 4 by default, about a second on a phone) and posts to `/.well-known/launchroom/challenge`. A `<noscript>` meta-refresh tier passes clients without JS after a short delay at the cost of weaker protection (Anubis's metarefresh idea), so text browsers and some assistive setups aren't locked out. The page names the site, never launchroom's brand in a way that reads as an ad.
- **State, stateless**: the challenge is an HMAC over `{host, client prefix (/24 or /64), random, issuedAt}`; the pass cookie `__lr_pass` (HttpOnly, Secure, SameSite=Lax, per host) is an HMAC over `{host, issuedAt, user-agent hash}`, valid 7 days. Not bound to the address, so phones that change networks keep it. No store, so it works across edges and reloads with one key: a per-team secret the dashboard generates and sends sealed in `IngressSpec` to every edge of the team (an `IngressSecret`, like DNS credentials), rotated by `launchroom:keys:rotate-kek`-style rotation with the previous key accepted for 7 days.
- **Order in the route** (docs/22 §6.3, docs/05 §4): allow-list → rate limits → **bot check** → web firewall → preview forward auth → upstream. A challenged request costs no CRS evaluation and no app time.
- **Cost per request**: one cookie HMAC verification (microseconds) for passed visitors; one SHA-256 check per solved challenge; the challenge page is a few KB served from memory. No measurable latency budget issue; still measured in a `TestBotCheckPerformance` like the firewall's.
- **Rendering**: typed `RouteSpec.botCheck {mode, excluded[], blockAiCrawlers}`, validated on both sides, feature `botCheck` announced only while the pinned Caddy carries a label `io.vantezzen.launchroom.botcheck=1`; an edge without it serves the route unprotected and the domain names the server to update (fail open: a layer against abuse, not an access boundary, like the firewall and rate limits). No module config text crosses the protocol.
- **Counts**: access line var `lr_bot` (`challenged`, `passed`, `denied`, `detected`), request metrics `botChallenged`/`botDenied`, shown on the service's Web firewall page and the Security page next to rate limits. The request trace explains an edge-served challenge (origin `edge`).
- **Multi-edge**: stateless with the shared team key, so a visitor who passed on one edge passes on the other.
- **The Anubis template**: keep it for a release with a note "Bot protection on a domain does this without a service" and a hint on services created from it ("Turn on Bot protection on shop.example.com, then remove this service"); afterwards hide it from the catalog (existing services keep running; a team template copy still works).

### Fit test

W pass ("Bot protection", a domain setting), P pass (a route option, F), C n/a, A pass (instant, like domains), E pass (per environment's domains), 1 pass, D pass (`RouteSpec` field, module in the pinned image), Po pass (the app sees ordinary requests; nothing to integrate).

### Cost

- Caddy image: M (module about 500 to 800 lines with the challenge page and worker, golden configs, unit tests).
- launchroomd: S to M (render, feature label, crawler range list, key file in Caddy's data volume as for DNS credentials, metrics).
- Protocol: `RouteSpec.botCheck`, `IngressSpec` secret, vocabulary lists, fixtures.
- Dashboard: M (routing editor card, team key generation and rotation, counts, Security page line, trace explanation, template hint, docs/05 §5, docs/22 new §6.9, site page).

### Security and accessibility

- Proof-of-work raises the cost of mass scraping; it doesn't stop a determined, well-funded crawler with a headless browser. The help text says so, as the firewall's does.
- Forged crawler user agents are caught by the range check; real crawlers outside the list see the challenge page (noindex), so indexing for niche search engines may suffer: Log only first shows that.
- The team key is a secret: sealed in transit, written as a file in Caddy's data volume, never logged. A leaked key lets someone mint pass cookies for that team's domains until rotation.
- Accessibility: no puzzles, automatic, works with screen readers in JS browsers, a no-JS tier, reduced motion. Users on old devices wait longer; difficulty stays at 4.

### Owner decisions

1. Own module (C) instead of running Anubis (A).
2. Default for new domains: Off (recommended for the first release, with Log only showing what it would do) or On.
3. Block AI crawlers as a separate toggle, default off.
4. Retire the Anubis template after one release.

---

## 5. Easier Cloudflare DNS changes

### Domain Connect

- **What it is**: an open protocol (domainconnect.org, spec 2.3) where a service provider publishes a template of DNS records (`providerId.serviceId.json` in github.com/Domain-Connect/Templates) and sends the user to their DNS provider, which shows "apply these records?" and writes them. Discovery: `_domainconnect` TXT record in the zone → `GET {urlPrefix}/v2/{domain}/settings`.
- **Flows**: synchronous (a browser redirect to `{urlSyncUX}/v2/domainTemplates/providers/{providerId}/services/{serviceId}/apply?domain=…&host=…&<variables>&redirect_uri=…&sig=…&key=…`) and asynchronous (OAuth: the service provider registers as an OAuth client **with each DNS provider**, gets a token, applies templates by API later).
- **DNS providers live** (domainconnect.org/dns-providers, checked today): IONOS, Cloudflare, GoDaddy, Vercel, WordPress.com, NameSilo, Plesk, Simply.com, Domain Chief, FENO, Glauca. Not listed: Namecheap, Hetzner, OVHcloud, Porkbun, Gandi, Route 53, DigitalOcean, deSEC, netcup.
- **Cloudflare** (developers.cloudflare.com/dns/reference/domain-connect): **synchronous flow only**; `syncPubKeyDomain` mandatory and every apply URL **signed**; `warnPhishing`, `hostRequired`, `multiInstance` and async fields ignored; no APEXCNAME. Onboarding: a merged template PR, then an email to domain-connect@cloudflare.com with the template links, the `syncPubKeyDomain` FQDNs, a logo and default proxy status; Cloudflare enables the UI flow. Template updates sync within about eight hours.
- **Template submission**: PR to Domain-Connect/Templates, linted by `dc-template-linter` (passing templates get `automerge-possible`, otherwise manual review). Variables are `%name%` placeholders (`%ip%`, `%target%`), plus `%host%`, `%domain%`, `%fqdn%` and `@`.

### Does it fit a self-hosted product with many installs?

The template itself fits: one `vantezzen.launchroom` template with variables (`%ip4%`, `%ip6%`, `%target%` for a CNAME to the install's platform domain) serves every install; redirect URIs don't need registering when the request is signed. **The signature doesn't fit.** Cloudflare requires a signed URL; the public key lives in a TXT record under the template's `syncPubKeyDomain` (a vantezzen domain), named by the `key` parameter. So:
- A private key shipped with launchroom is public (open source), and anyone could sign "point example.com at my address" links that Cloudflare shows as coming from launchroom: a phishing tool with launchroom's name on it.
- Per-install keys need vantezzen to publish one TXT record per install under its domain: a registration service run by vantezzen, a dependency every install calls home to, and an abuse surface (anyone can install launchroom and register). That contradicts principle 2 and docs/01's "no hosted edition concerns" unless the owner wants a hosted component.
- A central signing service that signs whatever installs ask is a signing oracle: same phishing problem as a shipped key.
- The async flow would need OAuth client credentials per DNS provider, which again can't ship in open source, and Cloudflare doesn't offer it.

**Verdict: don't build Domain Connect now.** Revisit only if launchroom ever runs a hosted account service for other reasons. On the marketing rule: a template submission is a protocol registration (the repo exists for exactly that), not ad space in another project's docs; still flag it to the owner, since it puts the launchroom name in a public list.

### Alternatives

| Option | What the user does | For | Against |
|---|---|---|---|
| **A. "Set up DNS for me" through a DNS provider token** (recommended) | Once: create a token (a prefilled link), paste it. Then per domain: **Apply records**, review the diff, confirm. | Works for every D47 provider (Cloudflare, Hetzner, Route 53, DigitalOcean, Porkbun, deSEC, Gandi, OVHcloud, netcup) with the same UI; the token already exists for many installs (DNS-01). No third party, no call home. | A token with DNS Edit can change every record in its zones; must be scoped and used narrowly. |
| B. Cloudflare "deep link" to the zone's DNS page | Click, add records by hand | No credential | Still manual; deep-link placeholders (`?to=/:account/:zone/dns/records`) to verify |
| C. Copy records | Copy, paste into the provider | Exists today (records table, provider steps from D126) | Manual |

**Recommendation: A, with B and C kept as the manual path.**

### Design of A

- **Token**: the existing D47 credential (instance-level, Settings → Network → Certificates) when its verifier shows it covers the domain's zone. For teams that shouldn't use the instance token, a **team-level DNS access** credential (Settings → Domains, team admins) per provider, envelope-encrypted like D47, purpose `dns_records`. The Cloudflare form offers a prefilled token link: `https://dash.cloudflare.com/profile/api-tokens?permissionGroupKeys=[{"key":"zone","type":"read"},{"key":"dns","type":"edit"}]&accountId=*&zoneId=all&name=launchroom` (developers.cloudflare.com token templates; the docs' former `zone_dns` key is wrong, the correct key is `dns`, cloudflare-docs #29825). Template URLs can't preselect one zone, so the form says: "Under Zone Resources, pick Specific zone and choose example.com." The verifier lists the zones the token reaches and shows them ("This token can change DNS for example.com and shop.dev"), warning when it reaches all zones of the account.
- **Applying**: on a custom domain whose DNS check isn't `ok` and whose zone (D126 `verification.zone`) the token covers, **Set up DNS** opens a diff computed from the provider's current records: "Add CNAME shop → web-production.myapp.apps.example.com", "Replace A @ 203.0.113.9 with 198.51.100.4". For Cloudflare a toggle "Through Cloudflare (orange cloud)", default from D147's guidance (off for the platform wildcard, user's choice for custom domains). Confirm writes only those records, then runs the DNS check.
- **What launchroom may touch**: only A, AAAA and CNAME records for hosts that are domains of the team (and the platform wildcard and dashboard host for instance owners), never MX, TXT (other than ACME, which Caddy does), NS or records of other hosts. Records it writes carry a comment "launchroom: <domain id>" (Cloudflare record comments; other providers where supported) so later changes and removals find their own records. Removing a domain offers "Remove its DNS records too" (default off). Conflicting records (a CNAME next to A records, an existing MX at the apex for a CNAME) are shown and never deleted silently.
- **Where the call runs**: in the dashboard (PHP, `SafeHttpClient` to the provider's fixed API host, as `DnsProviderVerifier` does today), audited `domain.dns_records_applied` with record names and types, no values of other records. launchroomd and the protocol don't change.

### Fit test (A)

W pass (domain, DNS), P pass (a domain action), A instant (like domains), E pass, 1 pass (optional), D n/a (DNS is outside the servers; the dashboard calls the provider like D47's verification), Po pass.

### Cost

Dashboard S to M: a records writer per provider behind one interface (`DnsRecordWriter`; Cloudflare and Hetzner first, then the other D47 providers), team-level credential, diff and apply UI on the domain, the prefilled Cloudflare link, audit, docs/05 §5 and the site. launchroomd, protocol, Caddy: none.

### Security

The token is a powerful credential: stored like D47's, never shown again, team-scoped where possible, verified to the zones it reaches. launchroom writes only the record types and hosts above, shows a diff before every change and records it. An attacker with dashboard admin rights could already point domains elsewhere through routing; the new capability is changing records of other hosts in the zone, which the host restriction prevents in code (and tests).

### Owner decisions

1. Skip Domain Connect (signature model doesn't fit independent installs) unless a hosted vantezzen key service is wanted.
2. Allow team-level DNS tokens in addition to the instance-level D47 token.
3. Which providers get "Set up DNS" first (recommended: Cloudflare and Hetzner).

---

## Owner decisions (all)

1. **Next cache**: a visible Valkey node per Next app, added in the same staged change as replicas > 1, 64 MB, build-time handler injection; kept when replicas return to 1.
2. **Buckets**: a standby copy on another server with manual failover and mirrored deletes under a safety cap; Garage only for 3+ servers later.
3. **External service**: allow a node that never runs; word "External service" / "At <provider>"; preview default staging's values else Leave out; remote databases as a preset first.
4. **Bot protection**: launchroom's own Caddy module, default Off with Log only available, separate "Block AI crawlers", retire the Anubis template after one release.
5. **DNS**: no Domain Connect; "Set up DNS" through a scoped provider token, team-level tokens allowed, Cloudflare and Hetzner first. Confirm the Domain Connect template question is closed (no submission).

## Recommended build order

1. **Shared Next.js cache** (adapter M, dashboard M, no protocol): asked for directly, self-contained, removes a documented warning.
2. **Set up DNS through a provider token** (dashboard S to M, no protocol): visible on every new custom domain, reuses D47 and D126.
3. **External service node** (dashboard M, no protocol): unlocks email providers and "keep using it" imports.
4. **Bot protection** (Caddy M, launchroomd S to M, dashboard M): Log only first, next to rate limits.
5. **Bucket standby copy** (launchroomd M, dashboard M, protocol): needs two-server integration tests; the largest risk, so last.

## Owner decisions (2026-12-13)

1. Build as recommended: the Next.js cache (visible Valkey node when replicas > 1), the external service node, the bot protection Caddy module, the bucket standby copy.
2. Cloudflare DNS: the scoped token "Set up DNS" (prefilled token link, DNS permission only, a diff before every change, only A/AAAA/CNAME for the team's own hosts). No Domain Connect.
3. The Anubis template **stays** in the catalog next to the domain's bot protection.
