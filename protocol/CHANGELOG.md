# Protocol changelog

All changes to launchroomd ↔ dashboard contract. Format: one section per protocol version, newest first. Mark breaking changes **BREAKING**.

## v1 (unreleased)

### Point-in-time restores that can't work (2026-12-28, D176)

Additive.

- Failure class `archive_unusable`, on a failed `restore` task of kind `base_backup`: the base backup is missing or broken, or Postgres can't replay the archive. Any other failure may be tried again. launchroomd from before doesn't send it, so its failures all count as worth another try.

### Databases opened with a token (2026-12-28, D182)

Additive. New daemon feature `accessRate`, always announced.

- `AccessSpec.viaToken?` (database only) and `AccessSpec.connectionsPerMinute?` (1 to 300, only with `viaToken`): new connections a minute from one address. Without them it stays 20.
- With `viaToken`, `AccessStatus.events[]` of type `connected` carry a `count`: one per address and heartbeat.
- With `viaToken`, `AccessStatus.connectionLimit?` (1 to 32): connections the Postgres role may hold at once.

### Database passwords and connections (2026-12-28, D180)

Additive. New daemon features `dbPassword` and `dbConnections`, always announced.

- Task `db_password` (`dbPassword`), spec `{workload, engine: postgres | mysql | mariadb | redis | valkey | mongodb, password, other, keepOther?}`. `password` and `other` are sealed task tokens (purposes `db_password`, `db_password_other`). Afterwards the service's own login signs in with `password`; with `keepOther` also with `other` (MySQL, MariaDB, Redis, Valkey). Running it again is safe. Result `dbPassword` `{otherValid, refusal?}`, also reported with a failed task that carries a `refusal`: `login_refused`, `root_refused`. A refusal means nothing changed; another failure means nobody knows.
- `Report.metrics.workloads[].connections?` and `maxConnections?` (`dbConnections`): client connections in use and allowed of managed Postgres, MySQL and MariaDB databases, read once a minute.

### Hashed files of apps served by the edge (2026-12-27, D171)

Additive. New daemon feature `edgeAssets`, announced together with `edgeStatic`.

- `BuildSummary.assets?` `{root, path, version?, headers?}`: the image's folder of files that never change under their name, the URL path the app serves it at, the id in the build's URLs (`?dpl=`) and the response headers the app sets on every file.
- `routes[].assets?` `{path, versions: [{site, version?}], headers?}`: 1 to 6 versions, newest first, each `site` in `NodeState.staticSites`. The edge answers GET and HEAD from these files; anything else goes to the app. Not valid on stopped, maintenance, redirect, static or client-certificate routes.

### Storage (2026-12-26, D170)

Additive. New daemon feature `storage`, announced only with Docker 26 or newer and when dockerd-guard reads the host's mount table. Documents without the new fields are byte-equal to before, and existing volumes keep their spec hash.

- `NodeState.storages[]?` `{id: sto_, installation: ins_, kind: disk | mount, filesystem, uuid?, mountPoint?}`, at most 32. `uuid` is required for `disk` (ext4, xfs, btrfs), `mountPoint` for `mount`.
- `volumes[].storage?` and `deleteVolumes[].storage?`: must be declared in `storages`. `deleteVolumes[].copy?`: an old copy left by a move. Its id may still be declared or named twice, its name never.
- `deleteVolumes[]` also deletes a volume with neither a service nor an environment label (created before its workload), when its id, server and storage match. One of the two alone, or another value, is still refused.
- `Report.volumeDeletions[]` is unique by `name`, no longer by `id`: a volume and its old copies share the id.
- Task `storage_setup`, spec `{storage, action: create | adopt | format, disk?, expect?}`, result `storageSetup` with `marker` or a typed `refusal`.
- Task `volume_copy`, spec `{volume, service, environment, source, target, pass: live | final}`, result `volumeCopy` with `verified` (final pass only) or a typed `refusal`. `TaskHeartbeat.copy?` `{doneBytes, totalBytes}`.
- `Report.storage?`: declared storages with state, space and folder sizes, other disks and mounts of the server (`found`), or `unavailable` (`docker_version`, `mount_table`, `unsupported_host`).
- `server_test` spec `storage?` and `verify_restore` spec `storage?`: where to test and where to put the throwaway data.
- `BackupResult.liveBytes?`: the data's size on disk when the backup ran.
- `fileDetails?` `{files, skipped?, missing?: unavailable | not_in_backup}` in `BackupResult`, `RestoreResult`, `VerifyResult`, `DataExportResult` and `DataImportResult`, volumes only: how many files kept their extended attributes ([docs/14](../docs/14-backup-and-restore.md) §9.12). Volume snapshots made with them carry the tag `details:v1`. An import has it only when the archive carried attributes.
- `VolumeUsage.name?` for old copies. Workload failure codes `storage_missing` and `storage_mismatch`.
- `VolumeCopyRefusal` `target_differs`: a file read back from the target's disk isn't what was read from the source.
- `StorageFolder.lastChangedAt?` and `VolumeUsage.lastChangedAt?`: the newest modification time in the folder, from the same measurement as the size. Only volumes on a storage have it.
- `FileDetails.missing` `not_copied`: a copy of another platform's volume takes only the files.
- Feature `storageClaims` ([docs/03](../docs/03-daemon-protocol.md) §14.5): `volumes[].claim?`, `NodeState.goneServers[]?`, `Report.storage.storages[].claims[]?`, failure code `storage_claimed` (phase `pending`).
- Feature `streamTransfer` (docs/03 §14.6): `TransferTarget.stream?`, `VolumeImportSpec.stream?`, the documents `TransferAck` and `TransferStream` with their two endpoints, `files` and `contentBytes` in the export's result, `chunks`, `sha256`, `contentBytes` and `verified` in the import's, `TaskCompletion.streamRefusal?`.
- Feature `networkStorage` (docs/03 §14.7): storage `kind: nfs` with `host`, `port`, `exportPath`, `nfsVersion`, `allowPublic?`; `StorageSetupResult.address?` and `checks?`; setup refusals `address`, `public`, `unreachable`, `denied`, `version`, `not_writable`, `owner`, `sync`; `Report.storage.storages[].address?`, `addressSince?`, `problem?`.
- With `storageClaims`, a taken-over database is stopped (docs/03 §14.8): `NodeState.takenOver[]?` `{volume, name, storage, epoch, by}`, event reason `taken_over` with `takeover {volume, by, epoch, way}`.
- Disks from another server (docs/03 §14.2, §14.3): the marker's `server?`, setup actions `take_over` and `fork`, `expect.server?`, setup refusals `other_installation`, `marker_version`, `other_server`, `claimed`, `duplicate`, and `found[].blocked` `duplicate`.
- `WorkloadFailure.claimedBy?`: the server a `storage_claimed` workload waits for. `Report.storage.storages[].moved?` `{from, to}`: a network storage answers at another address, and this server still waits for the old one; `address` stays the old one. The sentences in `message` are unchanged.
- `volumes[].claim.mode` `shared` is refused for a volume that a workload with `buckets`, `walArchive`, `meilisearch` or `stop.noInit` mounts.

### Usage of launchroom's own parts, database maintenance, table counts (2026-12-26, D169)

Additive. New daemon features `systemUsage`, `dbMaintenance` and `schemaCounts`, always announced.

- `Report.metrics.host[].components[]?` (`systemUsage`): `{component, cpuCores?, memMb?}` for launchroom's own containers on the server, summed per part, each part once: `web_traffic` (Caddy), `builds` (BuildKit, also still in `buildCpuCores`), `private_network`, `registry`, `dashboard`, `dashboard_database`, `dashboard_cache`, `server` (launchroomd and dockerd-guard), `tasks` (short-lived containers). A part whose usage can't be read is left out. Names of containers or processes are never reported.
- Task `db_maintenance` (`dbMaintenance`), spec `{workload, engine: postgres, action: inspect | vacuum | vacuum_full, table?}`; `table` is required for `vacuum_full` and not valid for `inspect`. launchroomd owns the SQL and looks the table up in the catalog. Result `dbMaintenance` (`DbMaintenanceResult`): sizes, live and dead rows and the estimated reclaimable space of the 50 largest tables, free space, sizes before and after. It is also reported with failed tasks that carry a `refusal`: `no_space` (with `neededBytes`, `freeBytes`), `space_ran_out`, `free_unknown`, `table_missing`, `locked`, `busy`.
- `SessionCommand.skipCounts?` (`schemaCounts`, `schema` only): the table list without waiting for exact row counts; the same command without it brings them and runs beside the other commands. Result frames gain `timedOut?` for commands stopped by a time limit.

### CPU steal, disk wait and the server test (2026-12-21, D168)

Additive. New daemon features `hostSteal` and `serverTest`, always announced.

- `Report.metrics.host[].stealPct?` and `iowaitPct?` (`hostSteal`): the share of all CPUs' time the hypervisor gave to other guests (`/proc/stat` steal) and the share spent idle with disk I/O outstanding (iowait), 0–100, minute averages. `cpuPct` keeps its meaning (everything but idle and iowait, so steal is part of it) for dashboards that don't read the new fields.
- Task `server_test` (`serverTest`), spec `{}`: about a minute of CPU and disk measurements in launchroomd's own code (no containers, no external tools), one at a time per server, phases and sizes fixed by launchroomd. Result `serverTest` (`ServerTestResult`): `startedAt`, `durationMs`, `arch`, `cpu {cores, singleMbps, allMbps, singleSpreadPct, stealPct?}`, `disk {writeMbps?, readMbps?, randomReadIops?, fsyncP50Ms?, fsyncP99Ms?}`, `diskSkipped?` (`low_space`, `failed`).

### Keyed build secrets hash (2026-12-14)

Not breaking (same field, same shape).

- `BuildResult.secretsHash` and the Railpack `secrets-hash` build-arg are HMAC-SHA256 under a key random per launchroomd process, no longer a plain SHA-256 of the build variable values, so the digest (recorded in the image's provenance) can't be used to test guesses of a value. The dashboard no longer stores it in `deployments.plan`.

### Build caches per trust domain, clone address rules (2026-12-14)

Additive. New daemon feature `buildCacheScopes`, always announced.

- `BuildInputs.cacheScope?` (`buildCacheScopes`): `preview` or `fork`, omitted for lasting environments. launchroomd derives the mount cache key from it (`<service>`, `<service>.preview`, `<service>.fork.<environment>`) and fails a build whose `cacheKey` differs (`config_error`). Registry cache: `cache/<service>:buildcache` (lasting), `cache/<service>:preview`, none for `fork` (its registry token can't reach `cache/<service>`). Dockerfile builds get `BUILDKIT_CACHE_MOUNT_NS` = the key and always use BuildKit's built-in frontend (`# syntax=` is ignored); `BUILDKIT_*` build args are never passed. The dashboard puts the feature into the required features of preview and fork builds (docs/04 §5).
- `RepoSpec.privateNetwork?`: the git connection an instance owner allowed on a private network. launchroomd resolves every clone remote itself and dials only checked addresses: public ones, private and loopback ones only with `privateNetwork` (or in `LR_FIREWALL_ALLOW_PRIVATE`), metadata and mesh never; http redirects only to the same origin. Hosts in `LR_BUILD_INSECURE_GIT_HOSTS` skip the check. Older launchroomd versions ignore the field.

### Backup endpoint address check (2026-12-14)

Additive. New daemon feature `backupEndpointCheck`, always announced.

- `BackupDestination.privateNetwork?` (`backupEndpointCheck`): an instance owner allowed this s3 endpoint on a LAN or mesh address. launchroomd resolves the endpoint before restic runs and sends restic through a loopback CONNECT proxy that dials only checked addresses: public ones, private ones only with `privateNetwork` (or in `LR_FIREWALL_ALLOW_PRIVATE`), loopback, link-local and reserved ranges never. Hosts in `LR_BACKUP_INSECURE_HOSTS` skip the check. Not valid for local destinations. The dashboard renders it only for servers with the feature (docs/14 §3).

### Response binding, task replay protection (2026-12-14)

Negotiated per request (header), no daemon feature.

- **Response signatures are bound to their request** (SIGNING.md §3.1): with `X-LR-Response-Binding: v1` on the request, `X-LR-Signature` covers `launchroom-response/v1\n<method>\n<@path>\n<@query>\n<keyid>\n<nonce>\n<body>`. launchroomd always asks and refuses raw-body signatures; the dashboard keeps raw-body signatures over JSON documents for launchroomd versions without the header and answers their transfer chunk requests `426` (chunks are never signed over their bytes alone). `state.json` keeps the binding next to the signature. Vector: `fixtures/signing/response-bound.json`.
- `TaskLease.serverId?` and `TaskHeartbeatResult.serverId?`: the server the task is leased to; sent only to requests with response binding, and required (equal to the server's own id) by launchroomd versions that send it. Fixture `task-lease.build.json` carries it.
- launchroomd starts no task whose `leaseExpiresAt` passed more than 60 s ago and never starts the same `(taskId, attempt)` twice (`<data>/tasks-started.json`, kept until the deadline).
- Enrollment key sets hold at most 16 keys.

### Basic hardening status (2026-12-14, D164)

Additive. New daemon feature `hardeningStatus`, always announced.

- `HostHealth.hardening?`: `{securityUpdates, fail2ban}`, each `HardeningState` `on`, `off` or `unknown`. Read from the host's process list (`unattended-upgrade-shutdown`, `fail2ban-server` in `/proc/<pid>/cmdline` of the host PID namespace); omitted when launchroomd can't see the host's services (PID 1 not systemd, launchroomd PID 1, a Mac). `securityUpdates` is `unknown` outside Debian and Ubuntu. A server without the feature shows "Unknown" with a hint to update.
- Fixture: `report.hardening.json`.

### Meilisearch (2026-12-13, D161)

Additive. New daemon feature `meilisearch`, always announced.

- `DatabaseEngine` value `meilisearch` (value feature `meilisearch`) in backup, restore, verify_restore, db_import and db_export tasks; `DataFormat` value `meilisearch_dump`. `db_import` into meilisearch takes `file`, `remote_file` and `workload` sources (no `url`, `same_host` or `targetDatabase`); every load stops the workload while a throwaway imports the dump (docs/14 §18).
- `WorkloadSpec.meilisearch?` (`meilisearch`): `{port, masterKeyEnv, keys: [{uid, access: search|admin}] (1 to 4, unique uid)}`; launchroomd creates the keys under these uids through the keys API after every start.
- `WorkloadIssue.kind` `search_keys`; `WorkloadEvent.reason` `data_load` (a stop for a load).
- Fixtures: `node-state.meilisearch.json`; sniff vector `meilisearch-dump-1.60`.

### Standby copies of Bucket services (2026-12-13, D160)

Additive. New daemon feature `bucketMirror`, announced when launchroomd can reach workload containers (exec and volume support; not gated by `LR_DATA_TRANSFERS`).

- `NodeState.bucketMirrors?` (`bucketMirror`): `[{id, workload, target, targetServer, interval, reclaim?, approvedDeletes?}]` (≤ 256, unique `id`). `id` is the Bucket service's instance (`sin_`); `workload` a serving workload of the same NodeState with `buckets` (its buckets, port, region and key variable names are used; nothing secret is in the entry); `target` the copy's S3 port published on another server's mesh address (launchroomd's policy floor: 100.64.0.0/10, port 31000 to 32999, nothing else is dialed); `targetServer` must differ from `serverId`; `interval` 30s to 1h; `reclaim` copies objects only the copy holds to the primary before the first pass (never overwriting); `approvedDeletes` (0 to 10,000,000) lets a pass delete that many objects although the delete guard would hold them back.
- Delete guard: a pass deletes nothing when the deletions are more than a tenth of the copy's objects and more than 10, and reports `guard`.
- `Report.bucketMirrors?`: `[{id, state: syncing|idle|failing, lastPassAt?, lastSyncedAt?, objects, bytes, objectsBehind, bytesBehind, pendingDeletes, guard?, reclaimedAt?, reclaimed?, error?, errorSince?}]`; `lastSyncedAt` is when the last complete pass started; `error` is required while failing.
- vocabulary.json: feature `bucketMirror`; field feature `NodeState.bucketMirrors`; limits `bucketMirrors` (256), `bucketMirrorMinSeconds` (30), `bucketMirrorMaxSeconds` (3600). Fixtures: `node-state.bucket-mirror.json` (primary side), `node-state.bucket-standby.json` (the copy's workload: no network aliases, mesh-published, allowed from the primary's mesh address), `report.bucket-mirrors.json`, `invalid/node-state.bucket-mirror-invalid.json`.

### Bot protection at the edge (2026-12-13, D158)

Additive. New daemon feature `botCheck`, announced while the edge's running Caddy carries the bot check module (label `io.vantezzen.launchroom.botcheck=1`).

- `RouteSpec.botCheck?` (`botCheck`): `{mode: on|log, except?: [routePathPrefix ≤ 16]}`; refused on redirect, stopped, maintenance, client-certificate and protected routes.
- `IngressSpec.botCheck?` (`botCheck`): sealed IngressSecret, new purpose `bot_check` with `key`, `keyId` and optionally `previousKey` + `previousKeyId`; the team's key, the same on every edge of the team.
- `RequestMetricSample.botChallenged?`, `botPassed?`, `botFailed?`, `botCrawler?`, `botDetected?` (each ≤ `requests`, their sum too).
- Request trace: payload tag `0x13` bot (1 byte, 1 to 6); decoders skip unknown tags, fixtures `trace/valid/bot-challenged.json`, `bot-crawler.json`, `invalid/bad-bot-outcome.json`.
- vocabulary.json: feature `botCheck`, limit `botCheckExcept` (16), ingress secret purpose `bot_check`. Fixture: `node-state.bot-check.json`.

### Shared Next.js cache (2026-12-13, D155)

Additive, no feature flag (a `BuildSummary` field; older dashboards ignore it).

- `NextBuildInfo.cacheHandlerSource?` (`launchroom`, `own`): whose cache handler the build uses, the adapter's shared cache (`LAUNCHROOM_NEXT_CACHE=redis`, adapter 0.3.0) or a `cacheHandler`/`cacheHandlers` from `next.config`. Only with `cacheHandler: true`. The `nextjs` preset leaves out `isr-cache-warning` when `LAUNCHROOM_NEXT_CACHE` is a build variable and the adapter applies.

### Proxy addresses for older Python servers (2026-12-13, D154)

Additive, no feature flag (a `BuildSummary` field value; the dashboard updates before its servers).

- `EnvAliasSource` `TRUSTED_PROXY_ADDRESSES`: the environment network's gateway and the mesh IPs of the team's approved edges, single addresses without CIDRs. The Django and python-web presets alias `FORWARDED_ALLOW_IPS` to it instead of `TRUSTED_PROXY_CIDRS` when the app pins gunicorn below 25 or uvicorn below 0.30.
- `BuildSummary.image` is now `{}` for Railpack builds (no user, no exposed port), so the dashboard's first render of a built workload is final. A workload launchroomd replaces itself reports `phase: pending` (message "replacing the container: its settings changed") until the new container is observed, never the old one's exit.
- vocabulary.json: build recipe `django5 python-web4` (SQLite apps migrate at start, `STATIC_ROOT` and WhiteNoise through the settings shim).

### Public entry for servers behind NAT (2026-12-13, D151)

Additive, no feature flag (a report field; older dashboards ignore it).

- `Report.host.publicAddresses.behindNat?`: the detected public IPv4 is on none of the host's own interfaces (virtual interfaces such as Docker bridges and `tailscale0` don't count), so a router or a provider's 1:1 NAT sits in front. A hint for the dashboard's signed reachability check of the server's address on port 80 (the existing `/.well-known/launchroom/check/<nonce>`, with the IPv4 address as the host), never a verdict on its own. Fixture: `report.behind-nat.json`.

### Bucket backing moves (2026-12-13, D150)

Additive. New daemon feature `objectCopyBackings`, announced with `dataTransfer` (and `objectCopy`).

- `ObjectSource.kind` `workload` (`objectCopyBackings`): `{workload, port, path?, region, accessKeyEnv, secretKeyEnv, bucket, prefix?}`, a bucket of a workload of the verified NodeState read on its own container address with the keys of its own env. `s3` and `urls` sources refuse these fields.
- `ObjectTarget.kind?` `workload` (default when absent) or `s3` (`objectCopyBackings`): `{kind: s3, endpoint, region, bucket, prefix?, pathStyle?, credentials}`, dialed through the remote file rules, keys a TaskEnv sealed to the server and task with exactly `TARGET_ACCESS_KEY_ID` and `TARGET_SECRET_ACCESS_KEY`. The bucket must exist (`createBucket` refused); no local disk check. A workload target refuses `endpoint`, `pathStyle` and `credentials`. `ObjectTarget.workload`, `port`, `accessKeyEnv` and `secretKeyEnv` are now optional in the schema (required for workload targets by validation).
- vocabulary.json: feature `objectCopyBackings`; value features `ObjectSourceKind.workload`, `ObjectTargetKind.s3`. Fixture: `task-lease.object-copy-backing.json`.

### Static sites served by the edge (2026-12-13, D149)

Additive. New daemon feature `edgeStatic`, announced while the edge's running Caddy shows the static volume (`lr-system-static`, mounted read-only at `/srv/launchroom/static`) that launchroomd writes (`LR_STATIC_DIR`, default `/static`).

- `NodeState.staticSites?` (`edgeStatic`): `[{id, image, root, service}]` (≤ 1024, unique ids). `id` (`staticSiteId`, 64 lowercase hex) is the SHA-256 of `"<image>\n<root>"`, checked by launchroomd; `image` must be an app image of launchroom's registry (`127.0.0.1:5000/apps/…`); `root` a `containerPath`. launchroomd pulls the image, copies `root` out of it through a never-started container (dockerd-guard class `static`, no network, no mounts, no start, no upload), adds `.zst` and `.gz` copies, and deletes a site's files 2 minutes after it left the list.
- `RouteSpec.static?` and `RoutePath.static?` (`edgeStatic`): `{site, spa?, base?}`: the route (or path) is served by `file_server` from the site (must be listed in `staticSites`) instead of proxied; no upstreams; never with `stopped`, `maintenance`, `redirect` or `clientAuth`. Lookup: path, path + `.html`, path's `index.html`; a miss is `/index.html` (200) with `spa` except under hashed asset folders, else the site's `/404.html` (404), else the edge's 404 page. `base` is stripped first. Hashed assets get `Cache-Control: public, max-age=31536000, immutable`, everything else `no-cache`; both get `X-Content-Type-Options: nosniff`.
- `Report.staticSites?`: `[{id, state: pending|ready|failed, files?, bytes?, failure?: image|no_root|too_large|too_many_files|disk|internal, message?}]` for the listed sites. Limits: 1 GiB and 100,000 files per site; a copy stops below 512 MiB of free disk.
- `BuildSummary.static?` `{root, spa?, base?}` (a static build the edge can serve) and `.staticKept?` (`own-caddyfile`, `workspace`, `start-command`, `turned-off`, `unknown-server`: why a static site keeps its container); never both. Decision `edge-static` in the `static-spa` preset (version 2) and the new `static-files` preset (Railpack's staticfile provider); in `disabledDecisions` it keeps the container.
- vocabulary.json: feature `edgeStatic`; field features `NodeState.staticSites`, `RouteSpec.static`, `RoutePath.static`; build recipe `static-spa2 static-files1`. Fixtures: `node-state.static-site.json`, `report.static-sites.json`.

### Cloudflare in front and rate limits at the edge (2026-12-13, D147)

Additive. New daemon features `cloudflareTrust` (announced unless `LR_CLOUDFLARE_IPS=off`) and `rateLimit` (announced while the running launchroom-caddy carries the label `io.vantezzen.launchroom.ratelimit=1`).

- `RouteSpec.rateLimit?` (`rateLimit`): `{mode: block|log, rules: [{prefix?, requests 1-100000, windowSeconds 1-3600}] (1-8, unique), except?: [RoutePathPrefix] (≤ 16, unique)}`. Never on redirect, stopped, maintenance or client-certificate routes.
- `RequestMetricSample.rateLimited?` and `.rateDetected?`: requests over a rate limit in the minute (block: answered 429; log only: would have been), both within `requests`.
- `Report.host.features` may list up to 128 features (was 64).
- vocabulary.json: features `cloudflareTrust`, `rateLimit`; field feature `RouteSpec.rateLimit`; limits `rateLimitRules`, `rateLimitExcept`, `rateLimitRequests`, `rateLimitWindowSeconds`; `cloudflareRanges` (the ranges pinned in this release). Fixture: `node-state.rate-limit.json`.
- No protocol change, behaviour: edges trust `CF-Connecting-IP` from Cloudflare's ranges only, match allow-lists on the resolved client address and send apps and forward auth a single `X-Forwarded-For` plus this edge's `X-Forwarded-Proto` and `X-Forwarded-Host`.

### Major database upgrades (2026-12-13, D148)

Additive. New daemon feature `dbUpgrade`, announced with `dataTransfer`.

- `DbImportSource.kind` `workload` (`dbUpgrade`) with `workload` (a `WorkloadID`): another database workload of this server's verified NodeState on the target's environment network, read with the credentials of its own sealed env. Imports only; engines `postgres`, `mysql`, `mariadb`; not the target itself; no `targetDatabase`, no `profile`; `parallel` allowed (Postgres). launchroomd copies every database the source holds (its own first; Postgres' `postgres` database only when it holds anything; names outside `databaseIdent` refuse the copy) with the target image's client tools in the import throwaway, then counts every table's rows exactly on both sides and fails on any difference. The source is only read.
- `DataImportResult.databases?` (how many databases were copied) and `.verified?` (true after a matching count); `tables` and `rows` are then exact.
- vocabulary.json: feature `dbUpgrade`; value feature `ImportSourceKind.workload`; field feature `DbImportSource.workload`. Fixture: `task-lease.db-upgrade.json`.

### The final copy of an import (2026-12-07, D145, imports phase 3)

Additive. New daemon feature `finalCopy` (always announced).

- `DbImportSpec.parallel?` (`finalCopy`): imports only, engine `postgres`, a `url` or `same_host` source, no profile. launchroomd dumps the source with `pg_dump --format=directory --jobs=N` into a staging volume (`lr-stage-<12 hex>`, `launchroom.helper=import-stage`, mounted at `/stage` in the import throwaway) and restores it with `pg_restore --jobs=N`; N is `LR_IMPORT_JOBS` (default `max(1, min(4, cores - build slots))`), at most two per CPU of the throwaway and at most 6. Fewer than 2 jobs, too little disk where Docker keeps volumes, or a source that refuses a parallel dump: one stream as before, with a warning.
- `DataImportResult.rows?` (rows from the engine's statistics, or MongoDB documents, the target holds) and `.jobs?` (0 to 6; absent for one stream). `sourceBytes` now also carries a `url` or `same_host` source's database size (Postgres, MySQL) in inspections and imports.
- Progress lines: phase `dumping` (op `import`, bytes staged so far, `totalBytes` the source's size).
- NodeState `routes[].maintenance?` (`finalCopy`): the edge answers with its maintenance page (503, `Retry-After: 30`, refreshing) instead of proxying; no upstreams, not with `stopped`, `redirect` or `paths`.
- vocabulary.json: feature `finalCopy`; field features `DbImportSpec.parallel`, `RouteSpec.maintenance`.

### Same-host data: the import relay and foreign volume copies (2026-12-07, D142, imports phase 3)

Additive. Two new daemon features, both announced only while dockerd-guard reports the host switch on, imports run (`LR_DATA_TRANSFERS`) and, for the relay, the firewall is enforced: `importRelay`, and `foreignVolumeCopy` (only with the switch's volumes part, `LR_HOST_INSPECTION=read,volumes`).

- `DbImportSource.kind` `same_host` (`importRelay`): `url` (sealed TaskEnv with `SOURCE_URL`; only its login, database and parameters count) and `sameHost {name, port}` (`ForeignObjectName`, grammar `foreignObjectName`, 1 to 65535). Never an address: launchroomd resolves `name` to a running foreign container or swarm task exposing `port` and relays the import throwaway's connection to it from `lr-system-import`'s gateway (`LR_IMPORT_SUBNET`, default `10.232.2.0/24`, port 15433). Redis and Valkey are read by launchroomd itself.
- `VolumeImportSpec.foreignVolume?` (`foreignVolumeCopy`): another platform's volume, copied read-only while every container using it is stopped; exactly one of `file` and `foreignVolume`; no `stripComponents`; not in inspections.
- launchroomd ↔ dockerd-guard (not dashboard-facing): import throwaways (`launchroom.helper=import|import-check`) may join `lr-system-import` beside their environment network; the new helper class `foreign-read` (`lr-xvol-<12 hex>`, the volume helper image, no network, no capabilities, one foreign local volume without driver options mounted read-only at `/data`, never started, no upload or exec) exists only while the switch allows volume reads.
- vocabulary.json: features `importRelay`, `foreignVolumeCopy`; grammar `foreignObjectName`; value feature `ImportSourceKind.same_host`; field features `DbImportSource.sameHost`, `VolumeImportSpec.foreignVolume`. Fixture: `task-lease.same-host.json`.

### Side-by-side installs (2026-12-07, D141, imports phase 3)

- Feature `ingressStandby`.
- NodeState `system.caddy` is now `CaddySpec`: `SystemContainer` plus `ingress` (`standby`|`public`, omitted: public). In standby the edge Caddy listens on the local `LR_INGRESS_STANDBY_PORTS` (default `127.0.0.1:18080`, `127.0.0.1:18443`) and gets certificates only for the internal CA and for hosts at or below `ingress.dns.domains` (DNS-01 only). Only while enabled.
- Report `ingress.mode` (`standby`|`public`: where the applied config listens) and `ingress.standby {httpPort, httpsPort, ports: [{port, free, process?}]}` (80 and 443; only in standby; `process` only for a port in use).
- Report `host.runtime.swarm` (`inactive`|`worker`|`manager`).
- Fixtures `node-state.standby.json`, `report.standby.json`.

### Host inspection (2026-12-07, D143, imports phase 3)

Additive. New daemon feature `hostInspection`, announced only while dockerd-guard reports the host switch on (`LR_HOST_INSPECTION` in the install's `.env`, before `LR_HOST_INSPECTION_UNTIL`).

- `Report.host.runtime.hostInspectionUntil?` (`hostInspection`): when the switch ends; absent while it is off.
- New task `host_inspection` (`hostInspection`), spec `HostInspectionSpec {sealTo}` (an `x25519:` key the dashboard made for the task). Pinned to one server, one attempt.
- `TaskResults.hostInspection`: `HostInspectionResult {docker {version, swarm: inactive|worker|manager, rootless}, containers[] (≤ 500 ForeignContainer), volumes[] (≤ 1,000 ForeignVolume), networks[] (≤ 200 ForeignNetwork), sealed, truncated?, inspectedAt}`. `sealed` is `crypto_box_seal(sealTo, JSON {containerId: {env?, labels?, cmd?, entrypoint?}})`; variable names (`envKeys`) and the names of sealed labels (`sealedLabels`) are in clear, their values never. ForeignContainer flags: `socket_mount`, `privileged`, `host_network`, `host_pid`, `host_ipc`, `devices`, `cap_add`.
- launchroomd ↔ dockerd-guard (not dashboard-facing): requests with `X-Launchroom-Scope: foreign` meet the foreign allow-list (docs/09 R53, §6.2); the guard's status endpoint reports `hostInspection {read, volumes?, until}`.
- vocabulary.json: feature `hostInspection`; task feature `host_inspection`; field feature `Report.host.runtime.hostInspectionUntil`. Fixtures: `task-lease.host-inspection.json`, `task-completion.host-inspection.json`.

### Bucket services and object copies (2026-12-07, D144, imports phase 3)

Additive. Two new daemon features: `bucketService` (announced unconditionally) and `objectCopy` (announced together with `dataTransfer`, under the local `LR_DATA_TRANSFERS`).

- `WorkloadSpec.buckets?` (`bucketService`): `{port, accessKeyEnv, secretKeyEnv, region, buckets: [{name, public?}]}` (1 to 16 buckets, S3 DNS-style names, unique). Once the container runs and its probe passed, launchroomd creates missing buckets through the S3 API on the container's own address with the keys named from the workload's sealed env; `public` puts the fixed policy that allows anonymous `s3:GetObject` on `<name>/*` only, otherwise the bucket policy is removed. Never deletes a bucket or an object. Once per container and spec, retried with backoff; a failure that held a minute is the new `WorkloadIssue.kind` `bucket_setup`.
- New task `object_copy` (`objectCopy`), spec `ObjectCopySpec {mode: inspect|copy|scan, source?, target?, scan?, maxBytes?, maxObjects?}`. `ObjectSource {kind: s3|urls}`: s3 is `endpoint` (S3Endpoint), `path?` (new grammar `s3Path`, the API's path on the endpoint), `region?`, `bucket` (new grammar `objectBucket`), `prefix?`, `pathStyle?` and `credentials?` (a TaskEnv sealed to the server and task with `SOURCE_ACCESS_KEY_ID`, `SOURCE_SECRET_ACCESS_KEY`, optional `SOURCE_SESSION_TOKEN`; none: anonymous); urls is `database: URLDatabase {engine: postgres|mysql|mariadb, workload, database?}` and `prefixes` (1 to 16, new grammar `urlPrefix`). `ObjectTarget {workload, port, path?, region, accessKeyEnv, secretKeyEnv, bucket, prefix?, createBucket?}`. `URLScanSpec {database, prefixes}`.
- `TaskResults.objectCopy`: `ObjectCopyResult {mode, objects?, bytes?, largest?, overLimit?, sampleKeys? (≤ 5), present?, copied?, copiedBytes?, failed?, failures? (≤ 8 {key, reason}), columns? (≤ 256 {table, column, prefix, rows, capped?}), columnsScanned?, columnsSkipped?, durationMs}`.
- Progress lines (`::progress::`, op `object_copy`, phases `listing`, `copying`, `scanning`, `done`) gained optional `objects` and `totalObjects`.
- vocabulary.json: features `objectCopy`, `bucketService`; task feature `object_copy`; field feature `NodeState.workloads[].buckets`; grammars `objectBucket`, `s3Path`, `urlPrefix`. Fixtures: `node-state.bucket-service.json`, `task-lease.object-copy.json`, `task-completion.object-{copy,inspect,scan}.json`.

### Redis and Valkey imports (2026-12-07, imports phase 3)

Additive. New daemon feature `redisImports`, announced together with `dataTransfer`; the dashboard sends `db_import` with engine `redis` or `valkey` only to servers that announce it (`DbImportSpec::requiredFeatures()`).

- `DbImportSpec.engine` accepts `redis` and `valkey` (never with `targetDatabase`). Sources: `file` and `remote_file` (an RDB, gzipped or not) and `url` (`redis://`, `rediss://`; `ssl_cert_reqs=none` skips the certificate check). launchroomd restores every key into the running database with `RESTORE … REPLACE ABSTTL` through its client's `--pipe` mode; a URL source is pulled by launchroomd itself under the remote-file address rules, as a `SYNC` snapshot or key by key (`SCAN`/`DUMP`/`PTTL`) when SYNC is refused. `replace` is `FLUSHALL`.
- `DataImportResult.keys?` (the target's keys, all databases) and `.sourceKeys?` (the source's, when known).
- `DataFormat.redis_rdb` is now also an import format.
- vocabulary.json: feature `redisImports`. Fixtures: `sniff/databases.json` gained RDB samples (Redis 7.2, 7.4 gzipped, 8.6, Valkey 8.1, no aux fields, a damaged header) with `rdbVersion`, and RDB compatibility rows. Design: docs/14 §12.3.

### Security patches at build time (2026-12-06, D140)

Additive. New daemon feature `securityPatches`, announced unconditionally; the dashboard sends the new fields only to servers that announce it.

- `BuildInputs.securityPatches [SecurityPatch]` (≤ 64, build tasks only; a plan task with patches is refused): `{ecosystem, name, version, fixed}`. Dependencies: `npm` (npm package grammar `npmPackage`) and `packagist` (`composerPackage`); runtimes as the inventory names them: `binary` `node`, `python`, `ruby` and `go` `stdlib`. `version` and `fixed` follow the new grammar `patchVersion` (`1.2.3`, optional `-pre`, optional `v` or `go` prefix); `fixed` is newer than `version` and on its line: the same major for packages (same major and minor below 1.0), the same major and minor for runtimes. Unique by (ecosystem, name, version).
- `BuildSummary.securityPatches [SecurityPatchResult]` (≤ 64): the patch as sent plus `status` (`applied` with `to` ≥ `fixed`, or `skipped` with `reason`) and `source?` (RelPath: the repository file that still asks for `version`, a lockfile or the runtime's pin). Reasons: `dockerfile`, `not_found`, `already_fixed`, `no_lockfile`, `unsupported`, `own_override`, `own_install_command`, `several_lines`, `resolution_failed`, `install_failed`, `not_verified`, `no_release`, `set_in_launchroom`.
- `InventorySource.patches [InventoryPatch]` (≤ 64): `{ecosystem: npm|packagist, name, from, to}`, the applied patches of the build the image came from; the inventory reports the lockfile's `from` as `to`.
- How launchroomd applies them (docs/04 §15): runtimes by planning again with Railpack's version variable set to the newest release of the line; npm (overrides), pnpm (`pnpm.overrides`), yarn 1 and berry (`resolutions`) and Composer (`composer update --with`) inside the install step of the Railpack plan, checked after the install from the lockfile. Dockerfile builds skip every patch.
- vocabulary.json: grammars `patchName`, `npmPackage`, `patchVersion`; limit `securityPatches` (64); field features `Task(build).spec.securityPatches`, `Task(inventory).spec.source.patches`.
- Fixtures: `task-lease.build-security.json`, `task-completion.build-security.json`, `task-lease.inventory-patched.json`.

### Request-a-path crons (2026-12-06, D139)

Additive. New daemon feature `cronRequest`, announced unconditionally:

- `NodeState.cronRequests [CronRequestSpec]` (≤ 1024): `{id, service, environment, deployment, target, method: GET|POST, path (HTTPPath, never "//…"), host?, headers? (Sealed), schedule (ScheduleSpec)}`. No container: at every due minute launchroomd sends one HTTP request to a serving, ready workload of `target` (≠ `service`) in the same environment on this server, at its container address and port (never through the edge, never to another host, no proxy, no redirects, `User-Agent: launchroom-cron/1`, POST with an empty body). `host` is sent like `HealthSpec.host` (Host, X-Forwarded-Proto https, X-Forwarded-Host). Timeout: `schedule.timeoutSeconds`, else 1 h. A run still going makes a due minute skip; missed minutes aren't caught up. Ids are unique across `workloads` and `cronRequests`.
- `headers` plaintext `CronRequestHeaders {serverId, workloadId, headers: {Name: value}}`, crypto_box_seal like `WorkloadEnv`, bound to server and cron. ≤ 16 headers; names by the new grammar `httpHeaderName` (`^[A-Za-z0-9][A-Za-z0-9-]{0,63}$`), never host, content-length, transfer-encoding, connection, upgrade, te, trailer, keep-alive, proxy-authorization, proxy-connection, expect, forwarded or x-forwarded-for/-host/-proto; values ≤ 4096 bytes without CR, LF or NUL. A cron whose headers don't open is never sent; its status is `failed`.
- `WorkloadEvent.request` (`CronRequestOutcome {status?, durationMs, body? (≤ 300, the answer's start as text), error? (≤ 256)}`): a scheduled run is `started`, then `exited` with exit code 0 (2xx) or 1, or `stopped` with reason `timed_out`, each with `request`.
- `Report.workloads[]` has one status per cron request (no container): `healthy` with "scheduled: waiting for the first run", "scheduled: the last request answered 200", "scheduled: the last request failed: HTTP 500"; `failed` while its headers can't be opened; `removed` for 10 minutes after it left the NodeState.
- Task `cron_request` (Run now): spec `{workload}`; fails for a cron the server doesn't run ("this cron isn't on this server") or one whose run is still going ("the previous run is still going"); otherwise succeeds with `TaskCompletion.cronRequest {startedAt, timedOut?, status?, durationMs, body?, error?}`, also for a failing answer. Timeout: the cron's, at most 1 h and the task deadline. Not reported as events.
- Vocabulary: grammar `httpHeaderName`, limits `cronRequestHeaders` (16) and `cronRequestHeaderBytes` (4096).
- Fixtures: `node-state.cron-request.json`, `report.cron-request.json`, `task-lease.cron-request.json`, `task-completion.cron-request.json`; invalid `cron-request-self-target`, `cron-request-path`, `cron-request-duplicate-id`.

### Health check ports and private ports on the mesh (2026-12-06, D137)

Additive, two new daemon features, both announced unconditionally:

- `probePort`: `HealthSpec.port`, the container port the probe connects to instead of the workload's port. The dashboard sends it only to servers that announce the feature; others get a TCP check of the workload port.
- `meshExtraPorts`: `WorkloadSpec.publishOnMesh.extra [{target, port}]` (≤ 8), more container ports bound on the mesh IP like `publishOnMesh.port`. Targets are distinct and never the workload port; mesh ports are unique across the document (main and extra). FeatureGate drops `extra` for servers without the feature.

### Managed MariaDB (2026-12-05, D135)

No schema change: `DatabaseEngine` already had `mariadb` (backups, restores, verification, sessions, `db_import`/`db_export`); the dashboard now sends it for managed MariaDB services.

- Dump family is the server's: `-- Server version` decides MySQL or MariaDB, the tool's header only without one; a URL source's family comes from its `VERSION()`.
- `db_import` into `mariadb` refuses MySQL dumps and MySQL servers; into `mysql`, MariaDB dumps still import with a warning unless their sniffed start uses MariaDB's `*_uca1400_*` collations (refused). Restoring a `mysql.sql` snapshot into `mariadb` (or `mariadb.sql` into `mysql`) fails with a sentence naming both.
- MySQL and MariaDB restores and verifications load as root when the workload has `MYSQL_ROOT_PASSWORD` / `MARIADB_ROOT_PASSWORD` (dumps keep root as `DEFINER`; MySQL failed with `ERROR 1227` before).
- Fixtures: `sniff/databases.json` gained MariaDB samples (a uca1400 dump, a `mariadb-dump` of a MySQL server) and MariaDB compatibility rows.

### Project imports: remote dump files and target databases (2026-12-05, D134)

Additive. New daemon feature `projectImports`, announced together with `dataTransfer`; the dashboard sends the new fields only to servers that announce it (`DbImportSpec::requiredFeatures()`).

- `DbImportSource.kind` gained `remote_file`: `url` is a sealed TaskEnv holding exactly `SOURCE_URL`, an `https://` URL of a dump file (presigned object storage link), and `maxBytes` (1 B to 1 TiB, `remote_file` only) caps its size. launchroomd downloads it itself (public addresses only unless `LR_FIREWALL_ALLOW_PRIVATE`, plain http only to those, redirects only on the same origin, no proxy) and imports it like an uploaded file. Inspections accept it and read only its first MiB.
- `DbImportSpec.targetDatabase?: DatabaseIdent`: another logical database of the workload to import into, created when missing and owned by (MySQL: granted to) the workload's user; `replace` drops only that database. System databases are refused.
- `DataImportResult.sourceBytes?`: a remote file's size as announced by its server.
- Import task logs carry `::progress::` lines (op `import`, phases `downloading`, `restoring`, `done`) on the system stream.
- vocabulary.json: feature `projectImports`, field features `Task(db_import).spec.source.maxBytes` and `.spec.targetDatabase`, value feature `ImportSourceKind.remote_file`.
- Fixtures: `task-lease.project-import.json`, `task-completion.data-import-remote.json`. Design: docs/14 §12.3.

### Route rules: redirects, paths, allow-lists, auth exceptions (2026-11-22, D126-D128)

Additive. New daemon feature `routeRules`, announced unconditionally (plain Caddy matchers, no module).

- `RouteSpec.redirect?: {url: RedirectURL, status: 301|308, keepPath?: bool}`: a "Redirect to URL" route. No upstreams (like a stopped route), no paths, protection, clientAuth or waf, not stopped; with `keepPath` the URL has no query and no trailing `/`.
- `RouteSpec.paths?: [{prefix: RoutePathPrefix, upstreams: [RouteUpstream] (0–64), strip?: bool, service?: ServiceInstanceID (feature requestTrace)}]` (≤ 16, unique prefixes): longest prefix first; not on stopped or clientAuth routes.
- `RouteSpec.allowFrom?: [AccessPrefix]` (≤ 64, unique): clients outside get the edge's 403 page.
- `RouteProtection.except?: [RoutePathPrefix]` (≤ 16, unique): canonical request targets under a prefix skip forward auth.
- `RouteSpec.headers` refuses the deny-list `deniedResponseHeaders` (case-insensitive; no feature, the dashboard never sent these).
- vocabulary.json: grammars `routePathPrefix`, `redirectUrl`, `accessPrefix`; limits `routePaths`, `routeAllowFrom`, `routeHeaders`, `protectionExceptions`, `headerValueBytes`; new top-level list `deniedResponseHeaders` (lowercase names plus `x-launchroom-*`).
- Edge pages (not protocol): the launchroom-caddy label `io.vantezzen.launchroom.trace=2` means the trace module fills `{lr_trace.ray…}` placeholders, so error pages show the ray as their reference.
- Fixtures: `node-state.route-rules.json`; invalid `node-state.redirect-with-upstreams`, `.redirect-url-placeholder`, `.redirect-keep-path-query`, `.route-path-dot-segment`, `.route-path-duplicate`, `.route-header-denied`, `.route-header-launchroom`, `.route-allow-from-too-wide`, `.protection-except-dot-segment`. Design: docs/05 §4.

### Env references with defaults (2026-11-21, D122)

Additive, launchroomd → dashboard only, so no daemon feature: an older launchroomd never sends it, and the dashboard then treats every reference as having no default.

- `BuildSummary.envDefaults?: [EnvName]` (≤ 256, each also in `envReferences`): the referenced variables that have a fallback value at every place the code reads them (PHP `env('X', …)`, `getenv('X') ?: …`; JS `process.env.X ?? …`/`|| …`, `import.meta.env.X ?? …`; Python `os.environ.get('X', …)`, `os.getenv('X', …)`, `… or …`; Ruby `ENV.fetch('X', …)`, `ENV.fetch('X') { … }`, `ENV['X'] || …`). The reference scan now also reads `.rb` files (`ENV['X']`, `ENV.fetch('X')`). The dashboard only warns about references without a default (docs/04 §4).

### Request trace (2026-11-19, D102)

Additive. New daemon feature `requestTrace`, announced while the edge's Caddy image carries the trace module (label `io.vantezzen.launchroom.trace=1`); the dashboard renders all three fields only for servers that announce it.

- `NodeState.ingress.trace?: Sealed`: an IngressSecret of the new purpose `trace` with `key` (32 random bytes, standard base64) and `keyId` (decimal 1–4294967295, no leading zeros). launchroomd writes the key to a file in the Caddy container's secrets dir; it never appears in the Caddy config.
- `RouteSpec.service?: ServiceInstanceID` (`sin_…`): the service instance the route serves; absent on the dashboard's own routes.
- `RouteUpstream.server?: ServerID`: the server behind an `address` upstream (refused on `workload` upstreams, which run on the edge itself).
- The header format and its shared vectors live in `protocol/fixtures/v1/trace/` (docs/23 §2). The firewall's transaction id is now the request id (`X-Request-Id`, a UUID), so `WafEvent.reference` and the block page's reference are that id on edges with the feature.
- Fixtures: `node-state.trace.json`; invalid `node-state.trace-server-on-workload`, `.trace-route-service-id`. Design: docs/23.

### Operations: runtime visibility, self-recovery, control-plane care, framework runtime contract (2026-11-17)

Additive. Report and build-summary fields are launchroomd → dashboard only, so they need no daemon feature (the dashboard updates first and reads unknown codes leniently, D76). Every NodeState field and task has a feature, defined now and announced by launchroomd once it implements it (none is in `SupportedFeatures` yet).

- **Exits and start failures.** `WorkloadEvent.signal?` (1–64), `byLaunchroom?`, `code?: WorkloadFailureCode` (`create_failed`); `output` now holds up to 100 lines and 16 KiB together (stop and remove tails too). `WorkloadEvent.reason` gained `health` (a restart launchroomd caused). `WorkloadStatus.failure?: WorkloadFailure {code, message?, at}` with `WorkloadFailureCode` = `command_not_found|not_executable|wrong_platform|mount_failed|invalid_user|image_not_found|unauthorized|rate_limited|network|no_space|other`. `WorkloadStatus.image?: ImageFacts {user?, exposedPorts? (≤ 32)}`, also `BuildSummary.image`.
- **Probe.** `ProbeStatus.body?` (≤ 300 bytes, masked) and `hint?: ProbeHint` (`host_not_allowed`). `HealthSpec.host?` (feature `probeHost`: Host header plus `X-Forwarded-Proto: https`, http probes only) and `HealthSpec.restartAfter?` (feature `livenessRestart`, 1m–1h); issue kind `unresponsive`. `expectStatus: "2xx-4xx"` was already valid.
- **Host.** `HostStatus.docker? {reachable, checkedAt, error?}`, `reconcile? {lastPassAt, lastCompleteAt?, errors? [{code (docker_unreachable|guard_refused|disk_full|not_isolated|network|volume|other), target? (public id), message?}] (≤ 16)}`, `daemon? {startedAt, hostBootedAt?, previousExit? {unclean, at?, panic? (≤ 8 KiB)}}`, `lastRefusal? {at, status (400–599), clockSkewMs?, message?}`. `FilesystemUsage.inodesTotal?`/`inodesFree?`; `HostHealth.disk? {measuredAt, volumes? [{id, sizeMb, retired?}] (≤ 1024), walBacklogMb?, registryMb?}`; cleanup trigger `manual`.
- **Edge.** `IngressStatus.reason? (port_in_use|config_refused|image|not_running|other)`, `port?`, `process?` (≤ 64), `output? [LogLine]` (≤ 30). `CertificateStatus.failureKind? (rate_limited|dns_mismatch|caa|timeout|dns_provider|other)`, `retryAfter?`.
- **Tasks.** `cleanup` (`CleanupSpec {}`, result `TaskCompletion.cleanup: CleanupResult`, feature `cleanupTask`) and `cert_retry` (`CertRetrySpec {hosts (1–100, unique)}`, feature `certificateRetry`). `RunOnceSpec.mounts? [RunOnceMount {volume, target, readOnly?}]` (feature `releaseMounts`). Session kind `recovery` with `SessionSpec.allowChanges?` (feature `recoverySessions`).
- **Volumes.** `Mount.initOwner? {uid, gid}` (feature `volumeInitOwner`; never on a read-only mount).
- **Nudges.** New content-free event `task.cancelled` on `private-daemon.<server>`: the dashboard cancelled a task this server holds, so every running task heartbeats now. Older daemons ignore unknown nudges and learn of the cancel on their next heartbeat. Docs: docs/03 §4.4.
- **Watchdog.** `system.watchdog? {role (control_plane|peer), fallback? {kind (webhook|slack|discord|email), secret (a sealed IngressSecret of the new purpose fallback_channel: "url", or "password" and an optional "username"), smtp? {host, port, from, to (1–5)} (email only, and required there), allowPrivateHosts?, serverLabel}}` (feature `watchdog`). `Report.controlPlane? {checkedAt, ready?, services? [{name, state, startedAt?, restarts, oomKilled?}], restarts? [{service (never postgres or valkey), at, reason}], notices? [{kind (down|still_down|back), at, sent, error?}]}`.
- **Build summary.** `envAliases? [{name, from (DOMAIN|DOMAINS|PUBLIC_URL|PUBLIC_URLS|PORT|ALLOWED_HOSTS_LIST|TRUSTED_PROXY_CIDRS)}]` (≤ 16), `requiredSecrets? [{name, reason?}]` (≤ 8), `volumeSuggestions? [{path, reason}]` (≤ 8), `workspace? {root?, packageName, manager, tool?, dependsOn?}`, `phpDependencyExtensions? [{name, for (composer package)}]` (≤ 32). `GeneratedSecret.scope? (runtime|build)` and `shared? (environment|service; service needs build)`. `AppliedPreset.scope? (full|runtime)`. `ProcessSuggestion.stopTimeout?` (1s–5m). Hint codes `disk-full`, `build-dns`, `build-database`, `build-idle`.
- **Private upstream images.** Team mirror repositories `mirror/team_<team id lowercased>/<registry host>/<path>` (vocabulary grammar `teamMirrorRepository`, Go `TeamMirrorRepository`). The dashboard grants pull on them only to servers whose NodeState runs an image of that repository, or that hold a task naming one. Credentials stay in the dashboard and Zot's config, never in NodeState.
- Vocabulary: grammars `teamMirrorRepository`, `composerPackage`, `phpExtensionIdent`, `email`; limits `restartAfterMinSeconds`, `restartAfterMaxSeconds`, `stopTimeoutSeconds`, `certRetryHosts`.
- Fixtures: `node-state.ops.json`, `report.ops.json`, `task-lease.ops.json`, `task-completion.cleanup.json`, `task-completion.build-runtime.json`; invalid `node-state.restart-after-too-short`, `.init-owner-read-only`, `.watchdog-email-without-smtp`, `.tcp-probe-with-host`.

### Generated secrets (2026-11-16, D86)

Additive, launchroomd → dashboard only, so no daemon feature: an older launchroomd never sends it, and the dashboard updates before its servers.

- `BuildSummary.generatedSecrets?: [GeneratedSecret]` (≤ 8, unique by name): `{name (EnvName), length (16–128: characters for alnum, else random bytes), encoding (SecretEncoding: alnum|base64|base64url|hex)}`. Runtime secrets a preset says the app can't start without; the dashboard creates each one as `${{ secret(length[, encoding]) }}` when the service has none in the deployment's environment. The Laravel preset (version 2) declares `APP_KEY` (32, alnum) through its decision `app-key`, which replaces the warning of the same code; the Django preset (version 2) declares the variable its settings read `SECRET_KEY` from (50, alnum, decision `secret-key`).
- Fixture `task-completion.plan.json` (`summary.generatedSecrets`). Design: docs/04 §3, docs/06 §3.1.

### Vocabulary and unknown codes (2026-11-15, D76)

No schema change for existing fields.

- `vocabulary.json` also lists the grammars `snapshotId`, `walSegment`, `backupTag`, `label`, `factText`, `wafLabel`, `joinToken`, `ed25519Key`, `x25519Key`, `socketId`, `sshFingerprint`, the limit `healthDurationSeconds`, and `hintCodes` (the codes of `TaskFailure.hints[].code`, Go `state.HintCode`).
- Explanation codes are read leniently by the dashboard: an unknown `WorkloadStatus.portHint`, `session.failure`/`access.failure`, `WorkloadEvent.reason` or `HostCapability.reason` reads as none, an unknown `TaskFailure.class` as `internal_error` (docs/03 §10).
- `SelfUpdateResult.rolledBackTo` (never released) is gone: after a rollback `fromVersion` runs again.

### Shared volumes (2026-11-13, D73)

Additive. New daemon feature `sharedVolumes`; the dashboard renders the field, and the workloads that need it, only for servers that announce it.

- `VolumeSpec.service?: ServiceID`: the service a volume belongs to when workloads of other services of the same environment mount it too. Workloads of one environment may then mount it whatever their service; it is created with (and an existing one must carry) the declared service's label. Without the field nothing changes: all workloads mounting a volume must belong to one service. Deletions are unchanged (never while declared, never while a container uses it).
- Fixture `node-state.shared-volume.json`. Design: docs/03 §8.

### PHP database drivers for connected databases (2026-10-29, D71)

Additive. New daemon feature `phpExtensions`; the dashboard leases build and plan tasks carrying the field only to servers that announce it.

- `BuilderSpec.phpExtensions?: [PhpExtension]` (≤ 8, unique by name, valid for every builder kind): `{name (PhpExtensionName: pdo_pgsql|pgsql|pdo_mysql|mysqli|redis|mongodb), for (DatabaseEngine)}`. Railpack builds append the names to `RAILPACK_PHP_EXTENSIONS`; Dockerfile builds of an app with `composer.json` get the warning `dockerfile-php-extensions`.
- `BuildSummary.phpExtensions?: [PhpExtension]`: the extensions added to the Railpack plan (provider `php` only).
- Fixtures: `task-lease.plan-php.json`, `task-completion.plan.json` (`summary.phpExtensions`). Design: docs/04 §3.1.
- No schema change, behaviour: Railpack plans no longer list `RAILPACK_*` settings as plan secrets (the solve had no value for them, so any `railpackEnv` or command override failed the build); the dashboard renders `capabilities: ["NET_BIND_SERVICE"]` for workloads of Railpack PHP images.

### Service lifecycle and rollout diagnosis (2026-10-25, D68)

Additive. One new daemon feature, `serviceStop`, for the one NodeState field; every report field is optional and needs none.

- `RouteSpec.stopped?: bool` (feature `serviceStop`): the edge answers the route's hosts with its "This app is stopped" page (503) and proxies nothing. A stopped route has no upstreams; `upstreams` lost its schema `minItems` (Go still requires 1–64 on every other route, and the dashboard's validator checks the pairing). Fixture `node-state.stopped.json`.
- `Report.events?: [WorkloadEvent]` (≤ 256): `{seq (≥ 1, unique per launchroomd), workload, deployment?, at, kind (created|create_failed|started|exited|restarted|health_passing|health_failing|stopped|removed), reason? (drained|not_desired|spec_changed|duplicate|port_not_bound), exitCode?, oomKilled?, restarts?, failures?, message? (≤ 1024), output? [LogLine] (≤ 30, text ≤ 2 KiB)}`. Repeated until a report carrying them was accepted.
- `WorkloadStatus.issue?: WorkloadIssue {kind (crash_loop|loopback_only|wrong_port), since, port?, listening? [Port] (≤ 32), exitCode?, oomKilled?, restarts?}`.
- `ProbeStatus.attempts?: int` (checks since the container started).
- `PullProgress.updatedAt?: time` (when the pull last moved).
- `HostStatus.registry?: RegistryReach {reachable, checkedAt, latencyMs?, error? (≤ 512)}`.
- Fixture `report.lifecycle.json`. Design: docs/04 §8.1, docs/15 §6, docs/03 §5.2, §5.6, §9.

### SFTP into a volume (2026-10-25, D67)

Additive. New daemon feature `remoteAccessVolume`, announced when the local policy allows the kind (`LR_REMOTE_ACCESS` now also takes a list such as `ssh,volume`).

- `AccessSpec.kind` gained `volume`. A volume access takes the SSH user (`lr-…`), `authorizedKeys` or a sealed password like `ssh`, `allowWrites` (mount the volume writable), and two new fields that only it may carry: `volume` (the `vol_` id; the workload must mount it in the verified NodeState) and `image` (the SFTP helper, digest-pinned, a digest launchroomd pins for the new system component `files`: busybox 1.37.0-glibc).
- `AccessStatus.owner?: FileOwner {uid, gid}`: who the helper reads and writes as (the volume's top folder).
- Fixtures: `task-lease.access.json` (a third task, kind `volume`), `task-heartbeat.access.json` (`owner`). Design: docs/03 §12.4.

### Web firewall body limit, process parents (2026-10-25)

Additive, within the unreleased daemon features `waf` and `containerInspection`.

- `RouteWaf.inspectBodyKiB?`: 32 (default when omitted), 128 or 1024. How much of a request body the firewall inspects; the rest passes uninspected, never refused (docs/22 §6.3, §6.7). Fixture `node-state.waf.json` (the Log only route: 128).
- `ContainerProcesses.parentsUnknown?`: true when the host's `ps` printed no parent PIDs (busybox). Every `ppid` is then 0 and only the lowest PID is flagged `entry`.

### Config files (2026-10-25)

Additive. Daemon feature `configFiles`.

- `WorkloadSpec.files?: [ConfigFile]` (≤ 32): `{path, content}`. `path` is an absolute, clean container path (mount-path grammar, ≤ 255 bytes), not under `/proc`, `/sys`, `/dev`, not `/etc/hosts`, `/etc/hostname`, `/etc/resolv.conf`, unique, never a parent directory of another file and never inside a mount target; `content` is UTF-8 text without NUL, ≤ 64 KiB each and ≤ 256 KiB together. launchroomd writes them into the created container before it starts (regular files, mode 0444, owner 0:0); the spec hash covers them. Fixture `node-state.config-files.json`.

### Security center (2026-10-25, D63)

Additive. Three daemon features, each gating its part: `inventory`, `containerInspection`, `waf`. Defined with the contract; launchroomd announces them once it implements them (`waf` only when its pinned Caddy has the firewall module). Design: docs/22, protocol: docs/03 §13.

- New task type `inventory` with `InventorySpec {image (digest-pinned, apps/ or mirror/), platform, service? (required for and only with apps/ images, must be that repository's service), source? {repo, cloneToken? | sshKey? (sealed TaskToken as for builds), rootDir?}}`; result `TaskCompletion.inventory: InventoryResult {image, platform, generator, distro? {id, versionId?}, sourceAnalyzed, lockfiles? [{path, kind (npm|pnpm|yarn|bun|composer|poetry|uv|pipfile|requirements|pyproject|gemfile|gomod), packages}] (≤ 32), components [InventoryComponent {ecosystem (npm|pypi|go|maven|nuget|cargo|rubygems|packagist|hex|pub|deb|apk|rpm|binary), name, version, purl?, kind (os|library|runtime), scope (runtime|dev|client|unknown), presence (installed|bundled), direct?}] (≤ 20,000, unique by ecosystem, name, version), dropped?, truncated?, notes? (≤ 16), durationMs}`. Registry tokens: pull `apps/<service>` for a held inventory task of that service.
- New task type `inspect_container` with `InspectContainerSpec {workload, maskEnv?}`; result `TaskCompletion.containerInspection: ContainerInspectionResult {workload, containerId, imageId, imageMatches, startedAt, restartCount, user?, workingDir?, changes {total, entries [{path (InspectedPath), kind (added|modified|deleted), type? (file|dir|symlink|other), size?, executable?, modifiedAt?, flags? (executable|system_path|sensitive_file|app_code|temp_dir|hidden)}] (≤ 2000, ≤ 256 with stat fields), collapsed? [{prefix, count}] (≤ 64), truncated?}, processes {total, entries [{pid, ppid, user, command (≤ 512, masked), flags? (entry|shell|network_tool|miner|temp_executable|inline_code|added_binary)}] (≤ 256), truncated?}, inspectedAt}`.
- `RouteSpec.waf?: RouteWaf {mode (block|log), paranoia? (1|2), exclusions? [{rule (911000–944999), path? (prefix), target?}] (≤ 50, unique)}` (only to edges with `waf`).
- `IngressStatus.waf?: WafStatus {state (on|off|error|unsupported), engine?, ruleSet?, routes, droppedRecords?, message?}`.
- `ReportMetrics.waf?: [WafSample]` (≤ 1024): `{route, at (multiple of 10 min), blocked?, detected? (≥ 1 together), categories [{category, blocked?, detected?}] (1–13), rules? [{rule, blocked?, detected?}] (≤ 20), paths? [{path, blocked?, detected?}] (≤ 10), otherPaths?, events? [WafEvent {at, action (blocked|detected), method, path, rules (1–8), categories, targets? (≤ 8), clientNetwork (canonical CIDR: IPv4 /24 or IPv6 /48; the full client address is never sent), score?, reference}] (≤ 20)}`.
- `BuildInputs` validation moved into the shared `validateRepoAccess` (same rules and messages), now also used for `InventorySpec.source`.

### Temporary remote access (2026-10-25, D61)

Additive. New task type `access` with `AccessSpec {access (acc_ULID), kind ssh|database, workload, engine? (postgres|redis|valkey), user (lr-[a-z0-9]{10} or lr_tmp_[a-z0-9]{12}), authorizedKeys? (≤ 4 OpenSSH keys, RSA ≥ 3072 bit), password? (sealed TaskToken, new purpose `access`), allowFrom (1–16 canonical prefixes; IPv4 ≥ /8, IPv6 ≥ /32; no unspecified, link-local or multicast), hosts? (≤ 4 IPs or hostnames), allowWrites?, idleTimeout (5m–1h)}`; ssh takes keys or a password, never both. `TaskHeartbeat.access: AccessStatus {port, hostKey?, certificate?, privateAddresses?, behindNat?, activeConnections, lastActivityAt?, events? (≤ 50: connected / auth_failed / locked), dropped?}` and `TaskCompletion.access: AccessResult {endReason ended|idle|deadline|locked|refused|error, startedAt?, connections, authFailures, bytesIn, bytesOut, events?}`. New daemon features `remoteAccessSsh` and `remoteAccessDatabase`, announced only when the local policy allows the kind on a rootful Linux host. Fixtures: `task-lease.access.json`, `task-heartbeat.access.json`, `task-completion.access.json`. Design: docs/03 §12.

### Request analytics (2026-10-25)

Additive. New daemon feature `requestAnalytics`: the edge sends `ReportMetrics.analytics: [RequestAnalyticsSample] (≤ 1024)`, one per (route, 10-minute window): `{route, at (multiple of 10 min, UTC), requests ≥ 1, paths?: [PathCount {path, requests ≥ 1, status4xx?, status5xx?}] (≤ 50, unique), otherPaths?: PathTotals {requests, status4xx?, status5xx?}, referrers?: [ReferrerCount {host, requests ≥ 1}] (≤ 20, unique), otherReferrers?, browsers?, bots?, otherAgents?}`. Paths plus `otherPaths` add up to `requests`; referrer and agent counts don't exceed it. New scalar `RequestPath` (`/` + printable ASCII without `?` and `#`, ≤ 128 bytes): a normalised path with ids as `:id`. Older dashboards ignore the field; the dashboard reads it from any server and uses the feature only to explain missing paths. The edge Caddy now keeps the request URI in its access line, without the query string, plus `lr_referer` (host only) and `lr_agent` (one token) added by `log_append` and reduced by filter regexps inside Caddy. Fixture: `report.analytics.json`. Design: docs/15 §5.

### Builds capability on small hosts (2026-10-22, D59)

Additive, no daemon feature. The `builds` capability is `degraded` on a host under 4 GB of memory without swap, with a message that names the fix (the installers' swap step or the commands). Otherwise a `full` row may carry the applied build limits as its message. Design: docs/04 §5.2.

### Build CPU usage (2026-10-22)

Additive, no daemon feature. `ReportMetrics.host[].buildCpuCores` is the managed BuildKit container's average CPU in cores (optional, 0–4096), sampled and aggregated with the existing host metrics. It includes build processes in that container and is not attributed to a workload. Older servers omit it and the dashboard leaves the Builds row out. Design: docs/15 §2.4.

### Builds capability (2026-10-21, D58)

Additive, no daemon feature. `HostCapability.name` gained `builds` (sent only by build servers): `full`, or `unavailable` when the host restricts unprivileged user namespaces (`kernel.apparmor_restrict_unprivileged_userns=1`), launchroom's AppArmor profile `launchroom-buildkit` is not loaded and BuildKit doesn't answer; the message names the fix. Older dashboards drop unknown capability names. Design: docs/04 §5.

### Public addresses and the reachability check (2026-10-21)

Additive, no daemon feature. `Report.host` gained optional `publicAddresses: PublicAddresses {ipv4?, ipv6?, detectedAt}`: the server's public addresses from IP echo services or `LR_PUBLIC_IPS`; at least one address, each canonical and public (no private, CGNAT, Docker, loopback, link-local, ULA, documentation or other special range). Not a schema change of any document the dashboard sends: the edge Caddy serves `GET /.well-known/launchroom/check/<nonce>` on every host, answered by launchroomd with `{"serverId", "signature"}` (Ed25519 over `launchroom-reachability/v1\n<host>\n<nonce>`). Fixture: `report.public-addresses.json`. Design: docs/03 §9.

### Prepared volumes for server moves (2026-10-21, D56)

Additive, no schema change. New daemon feature `preparedVolumes`: launchroomd creates NodeState `volumes` that no workload mounts, without the `launchroom.service`/`launchroom.environment` labels; the first workload that mounts it claims it under the existing mount checks. The dashboard declares such volumes only for servers announcing the feature (a service moving there is held while its data is imported). Design: docs/14 §13.2.

### Data import and export (2026-10-21, D55)

Additive; the new task types go only to daemons that announce the new feature `dataTransfer` (only while their local `LR_DATA_TRANSFERS` is not `off`). Design: docs/14 §12.

- New task types `db_import` (`DbImportSpec {mode (inspect|import), engine (postgres|mysql|mariadb|mongodb), workload, source?: DbImportSource {kind (file|url), file?: TransferRef, url?: Sealed}, replace?, resources}`), `volume_import` (`VolumeImportSpec {mode, volume, file?: TransferRef, replace?, stripComponents? (0–8), owner?: FileOwner {uid, gid}}`), `db_export` (`DbExportSpec {engine, workload | snapshot + destination, transfer: TransferTarget}`), `volume_export` (`VolumeExportSpec {volume (+ consistency) | snapshot + destination, transfer}`).
- `TransferRef {id (dtr_…), sizeBytes (1 B–1 TiB), chunkBytes (1–32 MiB), chunks (= ⌈size/chunk⌉), sha256}`; the digest is SHA-256 over the concatenated raw SHA-256 digests of the chunks. `TransferTarget {id, chunkBytes}`. A url source's `Sealed` is a `TaskEnv` with exactly `SOURCE_URL`.
- `TaskCompletion` gained optional `dataImport: DataImportResult {mode, empty, tables?, files?, sizeBytes?, serverVersion?, rootOwner?, format?, compressed?, sourceVersion?, readBytes?, warnings? (≤ 8 single lines ≤ 256 bytes), durationMs}` and `dataExport: DataExportResult {format, compressed?, sizeBytes, chunks, sha256, durationMs}`. New enums `DataImportMode`, `ImportSourceKind`, `DataFormat` (`postgres_custom`, `postgres_sql`, `mysql_sql`, `mongodb_archive`, `clickhouse_backup`, `redis_rdb`, `tar`, `zip`), scalar `TransferID`.
- New endpoints `GET /daemon/v1/transfers/{dtr}/chunks/{n}` (signed raw chunk) and `PUT /daemon/v1/transfers/{dtr}/chunks/{n}` (raw chunk, signed request), see README.
- Fixtures: `task-lease.data-transfer.json`, `task-completion.data-import.json`, `task-completion.data-export.json`.

### macOS servers (2026-10-20, D53)

Additive. Design: docs/11 §3.3, docs/05 §2.

- `HostRuntime` (`Report.host.runtime`) gained optional `hostOs` (`linux` | `darwin`), `engine` (`docker-engine` | `docker-desktop` | `orbstack` | `colima`) and `buildPlatforms` (the `Platform`s the server's BuildKit can build, emulated ones included; omitted while buildkitd is not running).
- `CapabilityName` gained `workloads`: apps on the server can be reached from other servers (unavailable on Docker Desktop, which publishes ports on the machine instead of on the mesh address in its VM).
- `HardwareFacts` gained optional `hostModel` (the model the installer read on the host, e.g. `Mac mini`; display only).
- `EnrollRequest.host.os` is `darwin` when the installer says the machine is a Mac (`LR_HOST_OS`); it was always launchroomd's own `linux` before.

### Scheduled cron services (2026-10-20, D51)

Additive; `workloads[].schedule` goes only to daemons that announce the new feature `cronSchedule`. Design: docs/04 §1, docs/03 §8.

- `WorkloadSpec` gained optional `schedule: ScheduleSpec {cron: CronExpr, timeZone: Timezone}`; requires `restart: "no"` and no `port`, `health`, `publishOnMesh`. launchroomd creates the container unstarted and starts it at every due minute in the zone.
- New scalar `CronExpr` (5 fields separated by single spaces; numbers, `*`, ranges, lists, steps; ranges checked per field; ≤ 100 bytes).
- New generated schema `capability-allow-list.json`: the policy floor's default capability allow-list.
- Fixture: `node-state.cron.json`.

### Generated Dockerfiles (2026-10-19, D48)

Additive; specs using any of this go only to daemons that announce the new feature `generatedDockerfile`. Design: docs/20 §6.

- `BuilderSpec` gained optional `dockerfile` (1–65,536 bytes, valid UTF-8, no NUL): a Dockerfile stored in launchroom. Only with `kind: dockerfile`, never with `dockerfilePath`. launchroomd writes it to a private directory next to the checkout (never into it), reads it with the same rules as a repository Dockerfile and builds the app directory with it; the summary reports `builder: dockerfile`, `builderReason: explicit`, no `dockerfilePath`.
- `PlanSpec` gained optional `inspect` (bool). `TaskCompletion` gained optional `inspection: RepoInspection {tree: [RelPath] (≤ 2000), treeTruncated, files: [InspectedFile {path, content (≤ 32,768 bytes, UTF-8 text), truncated}] (≤ 48, ≤ 262,144 bytes together)}`, reported for succeeded and failed plan tasks with `inspect` once the checkout exists. The listing skips dependency/build folders, `.env*`, keys, certificates, credential and compose files; contents are manifests, configs, the README start and entry excerpts.
- `RunOnceSpec` gained optional `probe: RunOnceProbe {port, path?, within (1s–10m)}`; with a probe, `command` and `args` may both be omitted (the image's own CMD). launchroomd checks from the host that the container accepts TCP on the port (and answers `GET <path>` below 500) within `within`, then stops it. `RunOnceResult` gained optional `probe: ProbeOutcome {listening, afterMs, httpStatus?, exited, listeningPorts? (≤ 16)}`; `exitCode` is 0 when launchroomd stopped the container after a passing check.
- New daemon feature `generatedDockerfile` in `Report.host.features`.

### Client certificates for the daemon transport (2026-10-20, D50)

Additive, on top of the request/response signatures; `routes[].clientAuth` goes only to daemons that announce the new feature `clientCertificates`. Design: docs/03 §4.3, protocol/SIGNING.md §6.

- New documents `ClientCertificateRequest {publicKey}` (`POST /daemon/v1/client-certificate` body; `DERBase64` of an ECDSA P-256 SubjectPublicKeyInfo) and `ClientCertificate {serverId, certificate, caCertificates (1–4), notBefore, notAfter, renewAfter}` (signed response; `renewAfter` between `notBefore` and `notAfter`). New scalar `DERBase64` (standard padded base64, ≤ 8192 characters).
- `RouteSpec` gained optional `clientAuth: RouteClientAuth {mode (verify|require), caCertificates (1–4 `DERBase64`, unique, each a CA certificate), edgeSecret (Sealed)}`.
- `IngressSecret` purpose `client_auth` with exactly the value `secret` (the edge secret sent as `X-Lr-Edge`).
- Fixtures: `client-certificate-request.json`, `client-certificate.json`, `node-state.client-auth.json`.

### More DNS-01 providers (2026-10-20, D47)

Additive; the new providers go only to daemons that announce the new feature `dnsProviders` (older ones keep per-host certificates). Design: docs/05 §5.

- `DNSProvider` gained `route53`, `digitalocean`, `porkbun`, `desec`, `gandi`, `ovh`, `netcup` (launchroom-caddy compiles in the matching `caddy-dns` modules).
- `IngressSecret` purpose `dns` holds the provider's own value names instead of always `token`: `token` (cloudflare, hetzner, digitalocean, desec, gandi), `accessKeyId` + `secretAccessKey` (route53), `apiKey` + `secretKey` (porkbun), `endpoint` (`ovh-eu`|`ovh-ca`|`ovh-us`) + `applicationKey` + `applicationSecret` + `consumerKey` (ovh), `customerNumber` (digits) + `apiKey` + `apiPassword` (netcup). launchroomd requires exactly the provider's names; anything else makes the DNS spec unusable (per-host certificates, a note), never a refused NodeState.

### Dashboard canonical origin (2026-10-19, D43)

Additive; `system.controlPlane` goes only to daemons that announce the new feature `controlPlaneUrl`. Design: docs/03 §4.2, docs/05 §4.1.

- `SystemSpec` gained optional `controlPlane: ControlPlaneSpec {url: ControlPlaneOrigin}`: the dashboard's canonical public origin (`https://<DNS name, ≥ 2 labels>[:port]`, no IP literal, no path). launchroomd verifies it (signed `GET /daemon/v1/config` there) before using it and keeps `LR_CONTROL_PLANE_URL` as the fallback.
- `HostStatus` gained optional `controlPlane: ControlPlaneStatus {configured?, adopted?, active? (ControlPlaneBaseURL / ControlPlaneOrigin), state (configured|adopted|fallback|pending|refused), message? (≤ 512)}`, sent in every report by daemons with the feature.
- New scalars `ControlPlaneOrigin`, `ControlPlaneBaseURL` (`http(s)://<DNS name|IPv4|[IPv6]>[:port][/path]`, ≤ 512), enum `ControlPlaneURLState`.

### More git providers and ssh clones (2026-10-19, D46)

Additive; build/plan specs using any of this go only to daemons that announce the new feature `gitProviders`. Design: docs/19 §6.

- `GitProvider` gained `gitlab` and `gitea` (Gitea/Forgejo). The Basic-auth user for `cloneToken` is `x-access-token` (github), `oauth2` (gitlab, gitea) or `launchroom` (git).
- `GitURL` also accepts `ssh://[user@]host[:port]/path` (user `^[a-z_][a-z0-9_.-]{0,31}$`, no password, path `[A-Za-z0-9._~/-]+`; a path starting with `/~` is home-relative).
- `RepoSpec` gained optional `ref` (`GitRef`: `refs/heads/…` or `refs/tags/…`; fetched with depth 50 when the server won't send the SHA directly) and `knownHosts: [HostKey {type (ssh-ed25519|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|ssh-rsa), key (base64 wire-format public key)}]` (1–8, unique; required for ssh URLs, refused otherwise; RSA ≥ 2048 bits; must parse and match `type`).
- `BuildInputs` gained optional `sshKey` (`Sealed`, plaintext `TaskToken` with the new purpose `ssh_key`, token = base64 of the 32-byte ed25519 seed). `sshKey` only with ssh URLs, `cloneToken` only with http(s) URLs.
- Fixture: `task-lease.build-ssh.json`.

### Clean database stops (2026-10-19, D42)

Additive; rendered only for daemons that announce the new feature `stopSpec`. Design: docs/03 §8.

- `WorkloadSpec` gained optional `stop: StopSpec {signal (SIGTERM|SIGINT), timeout (1s–5m, single-unit Duration), noInit?}`. launchroomd sets them as the container's `StopSignal`/`StopTimeout` (part of the spec hash), runs the container without an init process when `noInit` is set, and waits at least `timeout` whenever it stops or removes the container. The dashboard sets it for managed databases (Postgres `SIGINT`, MySQL and Redis/Valkey `SIGTERM`; 60 s; `noInit`; Valkey also gets `command: ["docker-entrypoint.sh"]`, as its image's ENTRYPOINT starts tini).
- Fixture: `node-state.web-postgres.json` (the Postgres workload).

### Point-in-time recovery and restore verification (2026-10-19, Phase 4, D34)

Additive; every new NodeState field is rendered only for daemons that announce the feature. Design: docs/14 §10.

- New daemon features in `Report.host.features`: `pointInTime`, `verifyRestore`.
- `BackupKind` gained `base_backup`. `backup` of kind `base_backup`: target `{engine: postgres, workload}`; launchroomd streams `pg_basebackup --format=tar --wal-method=fetch` into `restic backup --stdin --stdin-filename postgres-base.tar`.
- `RestoreSpec` gained optional `pointInTime`, `walTags` and `runtime` (all only for kind `base_backup`, `runtime` required there): target `{engine: postgres, volume}`; `RestoreRuntime {image, mountPath, dataDirectory (inside mountPath), archiveDirectory? (inside mountPath), env (sealed TaskEnv bound to server + task with exactly POSTGRES_USER, POSTGRES_PASSWORD, POSTGRES_DB), resources}`. `RestoreResult` gained optional `restoredTo`.
- `Retention` gained `keepWithinHours` (0–87600, restic `--keep-within <n>h`).
- `WorkloadSpec` gained optional `walArchive: WalArchiveSpec {directory (inside one of the workload's writable mounts), destination (BackupDestination whose credentials are a sealed **WorkloadEnv** bound to the server and workload with exactly AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, RESTIC_PASSWORD), tags (1–32), interval (10s–1h)}`. It never changes the container (not part of the spec hash).
- `Report` gained optional `walArchives: [WalArchiveStatus {workload, state (active|waiting|failing), checkedAt, lastArchivedAt?, lastSegment? (24 upper-case hex), pendingSegments, message?}]` (≤ 256, unique per workload).
- New task type `verify_restore` with `VerifyRestoreSpec {kind (database|base_backup|volume), snapshot, destination, engine?, image?, dataPath?, dataDirectory? (base_backup), walTags? (base_backup), databaseUser?/databaseName? (base_backup, `DatabaseIdent` ^[A-Za-z0-9_]{1,63}$), resources}`; `TaskCompletion` gained optional `verify: VerifyResult {passed, checks: [{name (restore|replay|start|query|amcheck|mysqlcheck|rdb|archive), passed, detail?}] (≤ 16), tables?, rows?, files?, bytes?, restoredTo?, durationMs}`. A check that fails is `passed: false` in a succeeded task; the task fails only when the verification could not run.
- `docker exec` from launchroomd may run as an image user (`postgres`) for the WAL archive housekeeping (internal, not a protocol field).

### Interactive sessions (2026-10-19, Phase 4, D35)

Additive. Design: docs/03 §11. Daemons that don't know the task type never lease it (they lease only types they handle).

- New task type `session` with `SessionSpec {session (ses_<ULID>), kind (console|data), workload, channel (= "private-session." + session), key (Sealed TaskToken, purpose `session`, token = 32 random bytes base64url without padding), idleTimeout (1m–1h), shell? (console: /bin/sh|/bin/bash|/bin/ash|/bin/zsh; empty = automatic bash → ash → sh), cols?/rows? (console, 2–500 × 2–200), record? (console), engine? (data only, required there)}`. New token purpose `session`.
- `TaskCompletion` gained optional `session: SessionResult {startedAt?, endReason (closed|exited|idle|deadline|disconnected|ended|never_connected|refused|error), exitCode?, bytesIn, bytesOut, commands? (≤ 1000: {op, status ok|error|refused, truncated?, rows, durationMs})}`, sent for succeeded and failed session tasks. A kind the local policy (`LR_INTERACTIVE_SESSIONS`) doesn't allow completes **failed** with `endReason: refused`.
- `BroadcastAuthRequest.channel` (`DaemonChannel`) also accepts `private-session.ses_<ULID>`: the dashboard authorizes it only for a session task the requesting server holds.
- New document `SessionCommand` (`session-command.json`): the payload of the Pusher server events `session.command` / `session.end` on the session channel, whose `data` is the JSON string of `{"payload": "<SessionCommand JSON>", "signature": "kid=…, sig=…"}` (Ed25519 over the payload bytes, like response signatures). Fields: `session`, `op` (op_<ULID>, single use), `issuedAt` (±60 s), `command` (end|schema|rows|keys|key|query) and per command `table {schema?, name}` + `page?`/`pageSize?` (rows), `pattern?`/`cursor?` (keys), `key` (key), `statement` (≤ 16 KiB) + `allowWrites?` (query), `reason?` (end). `session.end` must carry `command: end`.
- New daemon features in `Report.host.features`: `consoleSessions`, `dataSessions` (only for kinds the local policy allows).
- Browser ↔ daemon frames (not a dashboard document): docs/03 §11.2.
- Fixtures: `task-lease.session-console.json`, `task-lease.session-data.json`, `task-completion.session-console.json`, `task-completion.session-data.json`, `session-command.{query,rows,end}.json`, `broadcast-auth-request.session.json`.

### Request metrics (2026-10-19)

Additive, daemon → dashboard only (dashboards that don't know the field ignore it). No NodeState change. Design: docs/15 §1.

- `ReportMetrics` gained optional `requests: [RequestMetricSample] (≤ 8192)`: per-minute traffic of each route this edge serves that no accepted report carried yet (launchroomd buffers ≤ 4096 route-minutes, dropping the oldest; a completed minute kicks a report). `RequestMetricSample {route (RouteID), at (whole minute, UTC), requests (≥ 1), status2xx?, status3xx?, status4xx?, status5xx?, bytesIn?, bytesOut? (omitted when 0), latencyMs? (exactly 15 counts)}`. `(route, at)` is unique per list; the status counts and the histogram each sum to ≤ `requests` (1xx responses, e.g. WebSocket upgrades, count only in `requests`). A minute may arrive twice: store idempotently per (server, route, minute).
- `latencyMs` counts non-1xx requests per duration bucket with the inclusive upper bounds (ms) `1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 30000` plus an overflow bucket (Go: `state.LatencyBoundsMs`, `state.LatencyBucket`). Histograms add up exactly across servers and minutes.
- Source: the edge Caddy's access log. The rendered Caddy config now has `logging.logs`: `default` (stderr, JSON, excluding `http.log.access.lr-access`, so access lines never reach the container log; certificate events are still read from it) and `lr-access` (Caddy's `net` writer to `tcp/127.0.0.1:2022` with `soft_start` and a 1 s dial timeout; `filter` encoder deleting `request>headers`, `request>remote_ip`, `request>remote_port`, `request>client_ip`, `request>uri`, `request>tls`, `resp_headers`, `user_id`), and `servers.lr-https.logs.default_logger_name: "lr-access"`. Plain-HTTP redirects are not logged. Lines are attributed by host (lowercased, port stripped) through the route table; hosts without a route are dropped.
- New launchroomd config `LR_INGRESS_ACCESS_LOG_ADDR` (loopback `ip:port`, default `127.0.0.1:2022`): the access log listener (loopback peers only, ≤ 8 connections, lines ≤ 64 KiB). If it can't bind, launchroomd logs a warning and runs without request metrics (Caddy drops the lines).
- Fixture: `report.requests.json`.

### Private-network link quality (2026-10-19, Phase 4)

Additive. Because decoding is strict, only send `system.linkProbe` to daemons that understand it: the new `host.features` below says which.

- `SystemSpec` gained optional `linkProbe` (`LinkProbeSpec {enabled?: bool, peers?: [LinkProbePeer] (≤ 256, unique serverId and ipv4, never this server, only when enabled)}`, `LinkProbePeer {serverId, ipv4 (mesh address), signingKey (the peer launchroomd's Ed25519 key)}`): launchroomd answers link probes from exactly these peers on `<mesh IPv4>:7400` (nftables `mesh-host`: tcp 7400 only from the listed peers; local policy: peers outside `100.64.0.0/10` are ignored; `LR_LINK_PROBE=off` switches it off locally) and measures each of them.
- `HostStatus` (`Report.host`) gained optional `links: [LinkMeasurement] (≤ 256, unique peer)`: `{peer, measuredAt, rttMs? (0–60000, median of 5 round trips over one TCP connection, every minute), error? (≤ 256, when the latest probe failed), throughputMbps? (0–400000) + throughputAt (together): the latest download from the peer, 16 MiB at most, about every 6 h}`. Reports repeat the latest measurement per peer; store one sample per `(server, peer, measuredAt)`.
- `HostStatus` gained optional `features: [DaemonFeature] (≤ 64, unique, grammar `^[a-z][A-Za-z0-9]{0,31}$`)`: the optional protocol features this launchroomd understands, sent in every report (this version: `linkProbe`, `shipLogs`). Decoding is strict, so a daemon refuses a whole NodeState with a field it doesn't know: the dashboard sends `system.linkProbe` and `WorkloadSpec.shipLogs` only to servers whose latest report listed the feature (unknown names are ignored, so newer daemons can announce more).
- The probe itself is daemon ↔ daemon over the mesh, not part of the dashboard contract: a signed JSON hello (Ed25519 over a domain-separated message with both server ids, time ±60 s, a 128-bit nonce, the operation and size) and a signed ack from the peer, then echo rounds or the transfer (`daemon/internal/linkprobe`).
- Fixtures: `node-state.link-probe.json`, `report.links.json`.

### Runtime log shipping (2026-10-19, Phase 4)

Additive. Because decoding is strict, only send `shipLogs` to daemons that understand it.

- `WorkloadSpec` gained optional `shipLogs` (boolean, omitted when false): launchroomd follows the workload's container logs and ships them continuously with `LogChunk.source {kind: "workload", id: <workload id>}` (runtime log retention, opt-in per environment). It never changes the container (not part of the spec hash). Rendered only for servers announcing the `shipLogs` feature.
- Semantics now implemented (the kind existed): workload chunks use time-based `seq` (Unix µs, strictly increasing across restarts; a per-workload cursor in `data/logship` avoids repeats), at most 500 lines per chunk, flushed every 2 s. launchroomd rate-limits to 200 lines/s per workload (burst 2,000) and buffers at most 5,000 unshipped lines; dropped lines are announced by a `system` line ("launchroom: N log lines were dropped …"). The dashboard keeps dropping workload chunks of placements that aren't on the sending server.

### Battery fact (2026-10-19)

Additive, daemon → dashboard only. `HardwareFacts` gained optional `battery` (boolean, omitted when false): a `/sys/class/power_supply/*` entry of `type` Battery whose `scope` is not Device (a wireless mouse's battery doesn't count). The dashboard's device detection treats a system battery on bare metal as a laptop.

### Hardware facts and usage metrics (2026-10-19)

Additive, daemon → dashboard only (dashboards that don't know the fields ignore them: Data objects whitelist fields). No NodeState change.

- `HostFacts` (`EnrollRequest.host`) now fills `memoryMb` and gained optional `hardware`; `HostStatus` (`Report.host`) gained optional `hardware`. `HardwareFacts {cpuModel?, cpuVendor?, dmi?: DMIFacts {sysVendor?, productName?, productFamily?, boardVendor?, boardName?, biosVendor?, chassisType? (0–255)}, deviceTreeModel?, virtualization? (kvm|qemu|vmware|virtualbox|xen|hyperv|parallels|apple|bhyve|container|other), osName?, kernel?, timezone? (IANA, never UTC/Etc/*)}`. Strings are `FactText` (printable, ≤ 128 bytes, display only). Read from local files only (`/proc/cpuinfo`, the world-readable `/sys/class/dmi/id` fields, the device tree, `/sys/hypervisor`, Docker's `OperatingSystem`/`KernelVersion`, uname, `LR_HOST_TIMEZONE`); never serials or UUIDs, no cloud metadata services. Reports carry `host.hardware` only when it changed since the last accepted report, was never accepted, or the last acceptance is ≥ 1 h old.
- `virtualization: container` means launchroomd's own PID 1 is neither a host init nor launchroomd while it runs in a container (`/.dockerenv`), i.e. the "server" is itself a container (the dind dev servers). Docker Desktop / OrbStack report `apple` (WSL2 kernels `hyperv`).
- `Report` gained optional `metrics: ReportMetrics {host: [HostMetricSample] (≤ 120), workloads: [WorkloadMetricSample] (≤ 8192)}`: per-minute aggregates of 15 s samples that no accepted report carried yet (launchroomd buffers ≤ 60 host minutes and ≤ 4096 workload rows, dropping the oldest). `HostMetricSample {at (whole minute, UTC), samples (1–60), cpuPct? (0–100), memUsedMb?, memTotalMb?, diskUsedMb?, diskTotalMb?, netRxBps?, netTxBps?, load1?}`; `WorkloadMetricSample {workload, at, cpuCores?, memMb?}`. `at` is unique per list (per workload for workloads). A minute may arrive twice (a report that was accepted but whose response was lost): store idempotently per (server, minute) / (workload, minute).
- Sources: CPU % from `/proc/stat` deltas (busy = total − idle − iowait), memory = MemTotal − MemAvailable, disk of Docker's root dir (else the data dir), rx/tx bytes/s from `/proc/net/dev` without `lo`, Docker bridges, veths, the mesh interface and tunnels; workloads from Docker's one-shot stats of running managed workload containers (CPU-time deltas in cores; memory = usage − inactive file cache, like `docker stats`).
- New launchroomd config `LR_HOST_TIMEZONE` (written by the installers from the host's `/etc/timezone` or `/etc/localtime` link; launchroomd's container can't see them).
- Fixtures: `report.metrics.json`, `enroll-request.hardware.json`.

### Cross-server networking: mesh-published ports, per-peer allow-lists, ambassadors, certificate storage on the mesh (2026-10-18)

Additive. Because decoding is strict, only send `system.certStorage` to daemons that understand it.

- `SystemSpec` gained optional `certStorage` (`CertStorageMeshSpec {serveOnMesh?: bool, allowFrom?: [IPAddr] (≤ 256, unique, only with serveOnMesh)}`; control-plane host): launchroomd serves `<mesh IPv4>:6379` → its local Valkey (`LR_CERT_STORAGE_UPSTREAM`, default `127.0.0.1:6380`) and allows tcp 6379 from the mesh only from `allowFrom` (non-mesh addresses are ignored by the local policy).
- Semantics now implemented (fields existed): `WorkloadSpec.publishOnMesh` publishes the workload port on the server's mesh IPv4 only (never 0.0.0.0; the policy floor refuses any other host IP or a port outside 31000–32999); the workload waits (status `pending`, existing container untouched) until the mesh address is known. `firewall.meshAllow` becomes per-peer accept rules (`ct original` destination = mesh IP:port) in nftables `mesh-forward`; non-mesh peers are ignored. `ambassadors` run in `lr-system-ambassador`; the local policy keeps only listeners on declared `lr-e_…` networks and upstreams inside `100.64.0.0/10` on ports 31000–32999.
- Fixture: `node-state.cross-server.json`.

### Mesh: Tailscale client, sealed mesh keys, registry over the mesh, mesh status (2026-10-18)

Additive (one relaxation). Because decoding is strict, only send the new fields to daemons that understand them.

- `TailscaleSpec.loginServer` is now `MeshLoginURL` (`^https?://host[:port]$`, no path) instead of `HTTPSURL`: http passes the grammar but launchroomd's local policy refuses it unless the host is in `LR_MESH_INSECURE_LOGIN_HOSTS` (dev only).
- `TailscaleSpec` gained optional `authKey: Sealed` (plaintext: new schema `mesh-auth-key.json`, `MeshAuthKey {serverId, authKey}`, bound to the server); only allowed when `enabled`. `tags` must be unique; they are advertised only when present (own tailnet; Headscale 0.29 refuses `--advertise-tags` with tagged pre-auth keys, so the built-in mesh omits them).
- `RegistrySpec` gained optional `serveOnMesh: bool` (control-plane host; not allowed with `forwardTo`): launchroomd serves `<mesh IPv4>:5000` → the local registry.
- `Report.host` gained optional `mesh: MeshStatus {state: starting|needs_login|connected|error, ipv4?, ipv6?, message?, peers?: [MeshPeer {ipv4, online, connection: direct|relay|idle, relay?, lastHandshake?}] (≤ 256, unique ipv4), checkedAt}`.
- launchroomd's system-image allow-list gained `tailscale` (`tailscale/tailscale` v1.104.1, `sha256:87c55d6b…`).
- Fixtures: `node-state.mesh.json`, `node-state.mesh-control-plane.json`, `report.mesh.json`.

### Multi-edge ingress: shared certificate storage, DNS-01, certificate reports (2026-10-18)

Additive. Because decoding is strict, only send the new NodeState fields to daemons that understand them.

- `NodeState` gained optional `ingress` (`IngressSpec {storage?, dns?}`; edge servers only): `CertStorageSpec {address (mesh range or the daemon's LR_CERT_STORAGE_ALLOW), keyPrefix (StorageKeyPrefix ^[a-z0-9][a-z0-9_-]{0,62}$), credentials}` and `DNSChallengeSpec {provider (DNSProvider: cloudflare|hetzner), domains (1–16 Hostname), credentials}`. Credentials are sealed `IngressSecret` documents (new schema `ingress-secret.json`: `{serverId, purpose: dns|cert_storage, values}`; values `token` for dns; `password`, `encryptionKey` (≥ 32 bytes), optional `username` for cert_storage), bound to server and purpose.
- `TLSMode` gained `wildcard`: the host is served by the DNS-01 certificate `*.<host minus its first label>` when `ingress.dns` covers that parent, else launchroomd falls back to `acme`.
- `RouteSpec` gained optional `loadBalancing` (`round_robin` default | `prefer_local`).
- `IngressStatus` (Report.ingress) gained optional `certificates[]` (`CertificateStatus {host, state: issued|pending|failed, wildcard?, issuer?, notBefore?, notAfter?, lastError?, lastErrorAt?}`, ≤ 4096, unique hosts) and `storage` (`CertStorageStatus {state: local|shared|degraded, mirrored, message?}`). New fixtures: `node-state.multi-edge.json`, `report.certificates.json`.
- Data contract for mesh-published ports (Phase 3B, dashboard side): `placements.mesh_port`; edges route to `<server mesh ip>:<mesh_port>` address upstreams once it is set.

### Integration hardening: rejected states, volume deletion, released tasks (2026-10-18)

Additive; all new fields are optional. Because decoding is strict, a launchroomd without this change refuses a NodeState that carries `deleteVolumes` (the dashboard only sends it when non-empty, and shows the refusal), and the dashboard must accept the new report fields and task outcome (it does).

- `NodeState` gained optional `deleteVolumes: [VolumeDeletion {id, name, service, environment, requestedAt}]`: an explicit request to delete volumes of deleted environments, projects and previews (docs/05 §1.1). `Validate()`: ids and names unique, none may be declared in `volumes`. launchroomd deletes a volume only if it is managed by this server, its `launchroom.volume`/`service`/`environment` labels match exactly, it is not declared and no container uses it (never forced). Volumes are still never deleted because they left `volumes`.
- `Report` gained optional `volumeDeletions: [VolumeDeletionResult {id, name, outcome, message?, at}]` (`outcome` ∈ `deleted` | `absent` | `refused` | `failed`; refused/failed are retried while requested) and optional `stateRejected: Rejection {version, error, rejectedAt}`: the newest NodeState was refused (decode/validation/server id; only for correctly signed documents) and launchroomd keeps converging to `appliedVersion`; cleared once a newer state is accepted. Reports are now also sent while no state was ever accepted if a rejection is pending.
- `TaskOutcome` gained `released`: launchroomd stopped (SIGTERM) before the task finished within its 20 s shutdown grace. The dashboard re-queues the task immediately without using up an attempt; a passed deadline fails it. Before, such tasks completed as `cancelled`.
- Behaviour (no schema change): a `run_once` task holds its environment network so a concurrent reconcile pass cannot remove it before the container exists; network creation that loses a race counts as success when the network exists with the same id label; container create/start retry "network not found" (3×, bounded backoff), re-creating desired networks in between.
- The dashboard validates every rendered NodeState against `node-state.json` and a port of `Validate()` before storing it, and never publishes an invalid one (docs/03 §5).
- Fixtures: `node-state.delete-volumes.json`, `report.state-rejected.json`, `task-completion.released.json`.

### Signed self-update and control-plane update (2026-10-18)

Additive. Because decoding is strict, only send `scope` to daemons that understand it (older daemons fail such a task with a decode error instead of running it).

- `SelfUpdateSpec` gained optional `scope` (`UpdateScope` ∈ `daemon` (default) | `control_plane`). `daemon` updates launchroomd on a server that is not the control-plane host; `control_plane` (control-plane host only) updates the whole control-plane stack from the release bundle (docs/11 §4). `version` is the target release; `image` must equal the `LR_DAEMON_IMAGE` pinned in that release's signed bundle.
- `TaskCompletion` gained optional `selfUpdate` (`SelfUpdateResult {scope, fromVersion, toVersion, rolledBack}`), sent for succeeded and failed self_update tasks. New fixtures: `task-lease.self-update.json`, `task-completion.self-update.json`.
- Daemon behaviour now relevant to the dashboard: launchroomd downloads `launchroom-deploy.tar.gz` + `.sigstore.json` of `version` from the release base pinned in `data/trust.json` and verifies it against the release identity pinned there; the dashboard cannot change either. It refuses versions that are not newer than its own (`daemon`) / than the installed bundle (`control_plane`), `daemon` scope on the control-plane host and `control_plane` scope elsewhere. While it runs it sends `progress` lines in heartbeats. The swap restarts launchroomd: the attempt is completed by the new (or, after a rollback, the old) process, possibly only after the lease expired and the task was leased again; a re-leased attempt of an update that already finished completes immediately with the recorded outcome.

### Rename agent → launchroomd (D27, 2026-10-18)

**BREAKING** (lockstep: dashboard and launchroomd must be upgraded together; v1 is unreleased). Earlier entries below were rewritten to the new names.

- API prefix `/agent/v1/*` → `/daemon/v1/*` (part of the signed `@path`).
- Request signature tag `launchroom-agent-v1` → `launchroomd-v1` (protocol/SIGNING.md; vectors in `fixtures/signing/` regenerated).
- Broadcast channel `private-agent.{serverId}` → `private-daemon.{serverId}`.
- Kind `AgentConfig` → `DaemonConfig` (`schema/v1/daemon-config.json`, `GET /daemon/v1/config`).
- Field `agentVersion` → `daemonVersion` in `EnrollRequest` and `HostStatus` (`host.daemonVersion` in reports).
- Client identifiers: HTTP `User-Agent` `launchroomd/<version>`, Pusher `client=launchroomd`.

### Daemon security fixes: firewall status, volume ownership (2026-10-18)

Additive report field; NodeState decoding is unchanged, but launchroomd's local policy now refuses more (docs/03 §8).

- `HostHealth` gained optional `firewall` (`FirewallStatus {mode, checkedAt, networks, repairs, error?}`; `mode` ∈ `enforced` | `disabled` | `error`). It reports launchroomd's nftables isolation of workloads and builds (docs/05 §1): `enforced` = the `inet launchroom` table matches what launchroomd expects, `disabled` = turned off locally (`LR_FIREWALL=off`), `error` = it could not be applied (launchroomd then creates and starts no workloads and runs no builds). `repairs` counts drift repairs since launchroomd started. Dashboards that don't know the field ignore it.
- Daemon behaviour now relevant to the dashboard (local policy floor, 2026-10 security review M5):
  - `networks[].name` must start with `lr-e_` and `volumes[].name` with `lr-v_` (never `lr-system-…`). Workloads that reference another network or volume are not created (status `failed` with a `policy:` message); run_once tasks with such a network fail.
  - A volume is created only when a workload in the NodeState mounts it, labelled with that workload's `launchroom.service` and `launchroom.environment`. Workloads of different services or environments mounting one volume are refused. Before mounting an existing volume launchroomd requires its `launchroom.volume` label to equal the declared volume id and, when present, its service/environment labels to match the workload (volumes created by older daemons carry only the id label).

### Next.js deployment adapter (2026-10-18)

Additive: one optional summary field; dashboards that don't know it ignore it.

- `BuildSummary` gained optional `next` (`NextBuildInfo {adapterVersion, nextVersion, deploymentId?, serverEntry?, middleware, middlewareRuntime?, imageOptimization, sharp, cacheHandler, routes, isrRoutes?}`; `NextRouteCounts {appPages, appRoutes, pages, pagesApi, staticFiles, prerendered, isr, edge}`, each 0–1 000 000; `isrRoutes` ≤ 32 `HTTPPath`s; `deploymentId` ≤ 128 bytes). It is what `@vantezzen/launchroom-next-adapter` reported for a build task (docs/04 §3); plan tasks never carry it. New fixture: `task-completion.build-next.json`.
- Daemon behaviour now relevant to the dashboard: the `nextjs` preset is version 2. For Next ≥ 16.2 (without a user `adapterPath` and without `output: 'export'`) it applies decision `deployment-adapter`: the vendored adapter is written to `/opt/launchroom/next-adapter` in the build step, `NEXT_ADAPTER_PATH` points at it, `deploymentId` = the build's deployment id, the start command is `node .next/standalone/server.js` and the image contains only `.next/standalone` (plus the Node toolchain). Removing the decision (`disabledDecisions: ["deployment-adapter"]`) falls back to Railpack's `next start`. New warning code `own-next-adapter`.

### Phase 2 preview protection (2026-10-18)

Additive: a new optional route field. Because decoding is strict, only send it to daemons that understand it.

- `RouteSpec` gained optional `protection` (`RouteProtection {forwardAuth}`; `ForwardAuth {url, stripHeaders?}`). `url` is a `ForwardAuthURL`: `^https?://<host>(:<port>)?/auth/preview$`, host a lowercase DNS name (single labels such as `dashboard` allowed) or an IPv4 literal, port 1–65535 without leading zeros, no credentials, query or fragment, at most 512 bytes. `stripHeaders`: at most 8 unique `HeaderName`s. New fixture: `node-state.preview.json`.
- Daemon behaviour now relevant to the dashboard:
  - A protected route asks `url` about **every** HTTPS request before anything else (after the www redirect), like Caddy's `forward_auth`: a `GET` to `/auth/preview` (no request body; the client's query string is kept) with `Host: <url host:port>`, `X-Forwarded-Method`, `X-Forwarded-Uri` (original path + query), `X-Forwarded-Host`, `X-Forwarded-Proto` and `X-Forwarded-For` (set by Caddy; client-supplied values are overwritten) and all other client request headers (cookies, `X-Launchroom-Bypass`). A **2xx** answer lets the request continue to the app (after deleting `stripHeaders` from it); **any other** answer (e.g. `302` with `Location` and `Set-Cookie`, `401`, `403`) is returned to the client unchanged. If the auth endpoint is unreachable, the client gets a `502`.
  - **Local policy floor**: launchroomd only calls forward-auth URLs whose origin (`scheme://host:port`) is its own control-plane URL (`LR_CONTROL_PLANE_URL`) or `http://<ip:port>` of an `LR_ALLOWED_LOCAL_UPSTREAMS` entry (the control-plane host: `http://127.0.0.1:8000/auth/preview`). A protected route with any other URL **fails closed**: it answers `403` ("launchroom: this preview's protection is misconfigured, so it is not served.") and is never proxied; launchroomd logs it. Dev: the dashboard sends `http://dashboard:8000/auth/preview`.
- Dashboard behaviour now relevant to daemons (no schema change): routes of preview environments carry `protection` (`stripHeaders: ["X-Launchroom-Bypass"]`) unless the project turned protection off; a preview whose forward-auth URL can't be built is not routed at all. Every edge NodeState also has **immutable per-deployment routes** (`id` = `rt_` + the deployment's ULID, one host `{service}-{8 chars}.…`, `tls: on_demand` or `internal` for `*.localhost`, `X-Robots-Tag: noindex`) for web deployments whose workloads run there. Workloads of previews that share a base database list a second network (the base environment's, no aliases); every network is declared once.

### Phase 1 realtime nudges, host health, cleanup and upstream policy (2026-10-18)

All additions are optional fields or new endpoints; older daemons and dashboards keep working (daemons fall back to polling, dashboards ignore unknown report fields).

- New documents: `daemon-config.json` (signed `DaemonConfig {nudge?}`, `GET /daemon/v1/config`), `broadcast-auth-request.json` (`BroadcastAuthRequest {socketId, channel}`, `POST /daemon/v1/broadcasting/auth`) and `broadcast-auth.json` (signed `BroadcastAuth {auth}`). `NudgeConfig {key, url?}`: `key` is the public Pusher/Reverb app key, `url` an optional `ws(s)://host[:port][/path]` base URL (omitted: derived from launchroomd's control-plane URL); grammars: `SocketID` `^[0-9]{1,20}\.[0-9]{1,20}$`, `DaemonChannel` `^private-daemon\.srv_<ULID>$`, `PusherAuth` `<key>:<64 hex>`.
- `EnrollResponse` gained optional `nudge` (`NudgeConfig`).
- Nudge events on `private-daemon.<server id>` (Pusher protocol 7, content-free): `state.changed`, `task.available`, `logs.requested`. The dashboard authorizes a socket only for the requesting server's own channel (403 otherwise and for unapproved servers; 404 when nudges are off).
- `Report.host` gained optional `health` (`HostHealth {collectedAt, dataDisk?, dockerDisk?, memory?, load?, inotify?, networks?, docker?, buildCacheMb?, clockSkewMs?, cleanup?}`; `FilesystemUsage {totalMb, freeMb}`, `MemoryUsage {totalMb, availableMb}`, `LoadAverage {load1, load5, load15}`, `InotifyLimits {maxUserWatches, maxUserInstances, maxQueuedEvents}`, `NetworkUsage {total, managed}`, `DockerUsage {imagesMb, imagesReclaimableMb, containersMb}`, `CleanupResult {at, trigger: schedule|disk_pressure, removedImages, removedContainers, reclaimedMb, error?}`). New fixtures: `report.health.json`, `enroll-response.nudge.json`, `daemon-config.json`, `broadcast-auth-request.json`, `broadcast-auth.json`.
- Daemon behaviour now relevant to the dashboard:
  - **Route address upstreams are restricted by local policy**: only `100.64.0.0/10` (mesh) or exact `ip:port` entries of launchroomd's `LR_ALLOWED_LOCAL_UPSTREAMS`. Others are dropped from the rendered routes (a route left without upstreams answers 503). The dashboard's system route `{"address": "127.0.0.1:8000"}` needs the control-plane host's daemon to allow it (the install compose file does).
  - Reports carry the latest host health snapshot (collected every 5 min); launchroomd fetches `GET /daemon/v1/config` before every nudge connection attempt, and `POST /daemon/v1/broadcasting/auth` once per connection.
  - Disk cleanup removes unused images under `127.0.0.1:5000/` beyond the newest 2 per repository (never volumes, never images with other references), prunes the BuildKit cache by age and leftover `lr-run-*` containers.

### Phase 1 security fixes (2026-10-18)

- `RunOnceSpec` gained optional `maskEnv` (≤ 1024 env names, unique): the variables of the sealed `env` whose values launchroomd masks (`***`) in shipped `run_once` logs, with the same forms as build logs (raw, base64 std/url padded/raw, URL query/path escaped, PEM lines ≥ 16 chars) plus the password of URL-shaped values (DSNs). Names missing from `env` are ignored. The dashboard lists the secrets of the service and every config variable that references one (docs/09 R16, review M2).
- Dashboard behaviour: `POST /daemon/v1/logs` and `POST /daemon/v1/reports` answer 403 for servers that are not approved (as `state` and `tasks/lease` do). Log chunks for `deployment` sources are stored only when this server holds a task or placement of that deployment, and `workload` sources only for a placement on this server; other chunks of a batch are dropped (logged), never stored. Stored lines are additionally masked against the deployment's secret values (review L1, M2).

### Phase 1 build/release integration (2026-10-18)

- **BREAKING** `RunOnceSpec.network` is a `NetworkSpec` (`{id, name, subnet}`) instead of a network id: launchroomd creates the environment network (reconciler name, subnet and labels) when the server has none yet. `RunOnceSpec.env` plaintext is a `TaskEnv` bound to the task. `args` is now optional when `command` is set (at least one is required): images with a shell-wrapper ENTRYPOINT (Railpack's `["/bin/bash", "-c"]`) get the whole argv as `command`.
- `BuildInputs.deployment` is optional for `plan` tasks (plans run outside deployments); `build` tasks still require it.
- Daemon behaviour: `run_once` is implemented (one-off container `lr-run-<task>`, label `launchroom.task`, no workload label, removed afterwards; result `runOnce.exitCode` for any exit code; logs with step `run`). Pulls made for a task send `task` in `RegistryTokenRequest`; the dashboard grants pull on `apps/<service>` to a leased `run_once` task of that service. Before stopping/removing workloads a reconcile pass syncs the ingress without them.
- Dashboard behaviour: task secrets (`env`, `cloneToken`) are sealed at lease time for the leasing server; tasks whose secrets can't be sealed fail at lease time with `result.failure` instead of being leased. Builds/plans are only leased by servers of the spec's platform. New fixtures: `task-lease.plan.json`, `task-lease.run-once.json`, `task-completion.run-once.json`.

### Phase 1 backups (2026-10-18)

- `DatabaseEngine` gained `valkey`.
- New task type `backup_snapshots` with `BackupSnapshotsSpec {destination, tags}`: lists the snapshots carrying **all** `tags` (`restic snapshots --json --tag a,b`), newest first. Result: `TaskCompletion.snapshots` (`BackupSnapshotsResult {snapshots[] {id, time, tags, sizeBytes?}, truncated?}`, at most 1000; tags not matching the `BackupTag` grammar are dropped). A repository that does not exist yet lists `[]`.
- **BREAKING** `BackupDestination.endpoint` is an `S3Endpoint` (`http(s)://host[:port]`, no path, credentials, query or fragment) instead of an `HTTPSURL`. Daemons accept plain `http` only for hosts in their local `LR_BACKUP_INSECURE_HOSTS` (dev S3 servers). `region` is optional (default `us-east-1`; Cloudflare R2: `auto`).
- **BREAKING** `BackupDestination.credentials` plaintext is specified: a `TaskEnv` (`task-env.json`) bound to the server and task, whose `env` holds **exactly** `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` and `RESTIC_PASSWORD` (`s3`) or only `RESTIC_PASSWORD` (`local`). Any other or missing name fails the task. Re-seal per task.
- `TaskCompletion` gained `backup` (`BackupResult {snapshotId (full 64-hex id), sizeBytes (dump bytes streamed), addedBytes? (after dedup), durationMs}`), `restore` (`RestoreResult {sizeBytes, durationMs}`) and `maintenance` (`MaintenanceResult {removedSnapshots?, durationMs}`).
- Daemon behaviour now relevant to the dashboard:
  - `backup`, `restore`, `backup_snapshots` and `backup_maintenance` are implemented (restic 0.19.1, bundled in the launchroomd image at `/usr/local/bin/restic`; `LR_RESTIC_BINARY` overrides; dev: next to the launchroomd binary). Without restic, tasks fail with "restic is not installed on this server".
  - Repository: `s3:<endpoint>/<bucket>[/<prefix>]`; `local`: `<daemon data dir>/backups[/<prefix>]` (does not survive the server). Missing repositories (and buckets) are initialised by `backup`; the other operations never initialise. restic runs with an empty environment except the credentials, `AWS_DEFAULT_REGION` and a cache under the launchroomd data dir.
  - Only `kind: database` is supported (`volume`: Phase 3; `control_plane` runs in the dashboard container). Engines and argv are fixed per engine (never from the spec); credentials only via exec env read from the workload's sealed env in the verified NodeState: postgres `pg_dump --format=custom` / `pg_restore --clean --if-exists --single-transaction --exit-on-error` (user/db/password from `POSTGRES_USER`/`POSTGRES_DB`/`POSTGRES_PASSWORD`), mysql/mariadb `mysqldump`/`mariadb-dump --single-transaction --routines --triggers --no-tablespaces` → `mysql`/`mariadb` (`MYSQL_USER`/`MYSQL_DATABASE`/`MYSQL_PASSWORD`), redis/valkey `redis-cli`/`valkey-cli --rdb -` (`REDIS_PASSWORD`). **Restoring redis/valkey snapshots is not supported yet**; `mongodb` is not supported. The target workload must have a running container on the server that leases the task (pin it).
  - Snapshot file per engine (the `--stdin-filename`; a restore requires a snapshot of exactly `/<file>`): `postgres.dump`, `mysql.sql`, `mariadb.sql`, `redis.rdb`, `valkey.rdb`. Every snapshot gets host `launchroom` plus the spec's `tags`.
  - Both exit codes are checked: a failed dump fails the task even when restic stored the (truncated) stream, and that snapshot is forgotten.
  - `forget` requires at least one tag and applies the retention to all snapshots carrying all tags as **one group** (`--group-by ''`), then prunes if anything was removed. Scope it per service (`service:<id>`) or per control plane (`kind:control_plane`).
  - One backup/restore/maintenance task at a time per server (others wait, logging "Waiting for another backup or restore on this server to finish"); `backup_snapshots` is not queued. Task logs (source `task`, steps `backup`/`restore`/`maintenance`) carry short progress lines, never secrets.
  - Errors are secret-free (credentials masked). restic exit codes map to: 10 "the repository does not exist", 11 "the repository is locked by another operation; try again later", 12 "wrong repository password"; other failures "restic <op> failed (exit N): <last stderr lines>". Dump/restore tool failures: "backup: <tool> exited with code N: <stderr excerpt>".

### Phase 1 builds and registry (2026-10-18)

- **BREAKING** `BuildSpec.pushToken` is removed. Push credentials are requested by launchroomd at push time from the new `POST /daemon/v1/registry-token` with `task` = the build task (tokens live ≤ 5 min; builds can take 30). `BuildSpec.image` must be exactly `<registry>/apps/<service id lowercased>` (Go validation); launchroomd tags `<deployment id lowercased>` and reports the digest.
- **BREAKING** `BuildInputs.cloneToken` is optional (public repositories, dev fixtures) and its sealed plaintext is now specified: new schema `task-token.json` (`TaskToken {serverId, taskId, purpose: "clone", token}`), bound to server, task and purpose like `WorkloadEnv`. `BuildInputs.env` plaintext: new schema `task-env.json` (`TaskEnv {serverId, taskId, env}`). Seal both per task and server.
- `BuildInputs.repo.cloneUrl` is a `GitURL` (`https://…`, or `http://…` which daemons accept only for hosts in their local `LR_BUILD_INSECURE_GIT_HOSTS`). `repo.provider` gained `git` (generic smart-HTTP remote; dev `git-fixtures`). The SHA must be a 40-hex SHA-1.
- `BuilderSpec`: `kind` gained `auto` (daemon resolves Dockerfile → preset + Railpack → Railpack after cloning; `railpackVersion` required for `auto` and `railpack`, and must equal launchroomd's linked Railpack, currently `0.42.0`); `dockerfilePath` is valid for `auto` too; new optional `disabledDecisions` (preset decision/warning ids), `installCommand`, `buildCommand`, `startCommand` (≤ 4096 bytes) and `railpackEnv` (`RAILPACK_*` → value, non-secret). `preset` may be `none`.
- `BuildInputs.buildArgs` (optional): names of non-secret build variables launchroomd may also pass as Dockerfile build args when the Dockerfile declares a matching `ARG`.
- `BuildResult` gained optional `summary` (`BuildSummary`), `secretsHash` (SHA-256 hex over sorted `NAME=value\n` of the build variables) and `attestations` (`sbom`, `provenance`). New `PlanResult {durationMs, summary}` in `TaskCompletion.plan` for plan tasks, and `TaskCompletion.failure` (`TaskFailure {class, step, retryable, hints, summary}`) for failed build/plan tasks. `FailureClass`: `plan_error`, `build_error`, `transient`, `clone_error`, `config_error`, `timeout`, `internal_error`.
- `BuildSummary` ("we detected…"): `builder`, `builderReason` (`explicit`, `dockerfile_detected`, `preset`, `railpack`), `dockerfilePath`, `railpackVersion`, `provider`, `framework`, `packageManager`, `packages[] {name, version, source}`, `installCommand`/`buildCommand`/`startCommand` (display), `port`, `presets[] {name, version, decisions[] {id, title, detail}}`, `runtimeEnv` (non-secret defaults), `processes[] {name, args}`, `releaseCommand` (argv), `healthPath`, `buildEnv` (names), `envReferences` (names from a static source scan), `warnings[] {code, message}`, `plan` (the resolved Railpack plan object; names of secrets only).
- `LogLine` gained optional `step` (≤ 128 bytes) for step-grouped build logs. Build/plan log chunks use `seq` starting at `(attempt − 1) × 10⁹ + 1`, so retried attempts never collide with earlier chunks.
- New documents: `registry-token-request.json` (`RegistryTokenRequest {scopes[] {repository, actions[pull|push]}, task?}`, POST `/daemon/v1/registry-token`) and `registry-token.json` (signed `RegistryToken {token, expiresAt, scopes}`; launchroomd rejects a token that doesn't cover the requested scopes). Repository grammar: lowercase path without host (`apps/svc_…`, `cache/svc_…`, `mirror/docker.io/library/postgres`).
- Daemon behaviour now relevant to the dashboard: `build` and `plan` tasks are implemented; `system.buildkit.image` must have the pinned digest `sha256:65eca3c01cd1180c8f64565c4e3c5983af5145818b0e6fa863385d099eb73855` (`moby/buildkit:v0.34.0-rootless`); images under `127.0.0.1:5000/` are pulled with registry tokens from `/daemon/v1/registry-token`.

### Phase 1 changes (2026-10-18)

v1 is unreleased, so these change v1 in place. Changes marked **BREAKING** need the dashboard to change what it renders or accepts.

- **BREAKING** `NodeState.routes[].upstreams` items are now objects instead of `"ip:port"` strings: `{"workload": "wl_…", "port": N}` (a workload in the same NodeState; launchroomd resolves the container IP) or `{"address": "ip:port"}` (mesh-published replica, Phase 3). Exactly one form per item; upstreams must be unique per route; `workload` must reference a workload of the NodeState.
- **BREAKING** `NodeState.routes[].headers`: values must not contain `{` or `}` (schema: `pattern ^[^{}]*$`), header names now also have a schema `propertyNames` pattern. An empty value deletes the header.
- `Report` gained optional `host` (`cpus`, `memoryMb`, `diskTotalMb`, `diskFreeMb`, `dockerVersion`, `daemonVersion`) and `ingress` (`state`: `pending|applied|failed`, `routes`, `appliedAt`, `message`).
- `Report.workloads[]` gained optional `health` (`state`: `starting|passing|failing`, `consecutiveFailures`, `lastCheckedAt`, `lastError`).
- New schema `workload-env.json` (`WorkloadEnv`): the exact plaintext inside `workloads[].env.sealed`, `{"serverId", "workloadId", "env"}`, decoded strictly. New test vectors in `fixtures/sealing/workload-env.json`.
- Daemon behaviour now relevant to the dashboard: reports are always full (`full: true`); `seq` starts at launchroomd's clock in Unix microseconds; workloads removed from the desired state are reported as `removed` for 10 minutes; `system.caddy.image` must have a digest pinned by launchroomd release (currently `sha256:685ae3d7c34d9b5f8caeddc5d14051db7bbd88ff1f5a2fa0c16bd8ca328fb7af`, `caddy:2` v2.11.7); only `logs` tasks are supported, other leased types complete as `failed`.

### Phase 0

Initial version.

- Documents: `NodeState`, `EnrollRequest`/`EnrollResponse`, `LeaseRequest`/`TaskLease`/`Task`, `TaskHeartbeat`/`TaskHeartbeatResult`, `TaskCompletion`, `Report`, `LogBatch`.
- Task types: `build`, `plan`, `run_once`, `backup`, `restore`, `backup_maintenance`, `logs`, `self_update`. (`verify_restore` from docs/14 is deferred to Phase 4.)
- Request signing: RFC 9421 profile over `@method @path @query content-digest date x-lr-nonce`, Ed25519, `tag="launchroomd-v1"`.
- Response signing: `X-LR-Signature: kid=…, sig=…` over the exact body bytes.
- Compared with the sketch in docs/03 §5, `NodeState` omits `expiresAt` (a NodeState never expires) and `routes[].protection` (preview protection is a later phase). Workloads gained `capabilities` (allow-listed by local policy).
