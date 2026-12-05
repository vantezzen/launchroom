# Imports research 03: self-hosted platforms (Dokploy, Coolify, CapRover, Portainer, plain Docker, Easypanel, Kamal)

How an importer can read a user's existing setup from other self-hosted platforms: apps, Compose stacks, standalone databases with their data, variables, domains, cron jobs, volumes, and the links between separately defined apps and databases. Written 2026-12-05.

Sources:
- Dokploy source in `references/dokploy` (paths below are relative to it). It is a pnpm monorepo: `apps/dokploy` (Next.js + tRPC), `packages/server` (drizzle schema, services, Docker utils).
- Coolify v4 source in `references/coolify`, version 4.4.6 with nightly 4.5-rc.1 (`versions.json`, `config/constants.php:8`).
- Public docs and GitHub source for CapRover, Portainer, Docker Compose, Easypanel and Kamal (URLs inline).
- launchroom's own docs, so each finding can be mapped onto what exists: D44 Compose import / `ProjectBlueprint` (docs/17), D55 data import from a file or a connection URL (docs/14 §12), the firewall (docs/05), dockerd-guard (D49). The inventory is in `01-existing-launchroom.md`.

The brand rule still applies: these platform names are for contributors only. UI and user docs say "your old platform".

---

## 0. Summary for the design

| | Dokploy | Coolify v4 | CapRover | Portainer | Plain Docker |
|---|---|---|---|---|---|
| Config API | yes, `x-api-key`, on by default | yes, Bearer token, **off by default** | undocumented, password login | yes, `X-API-Key` | none (Engine API on the host only) |
| Env values in API | clear text | clear text with `read:sensitive`, except "locked" vars | clear text | clear text (Stack `Env`) | `docker inspect` (resolved, mixed with image defaults) |
| DB passwords in API | clear text (plain columns) | with `read:sensitive` | only as the app's env vars | n/a | env of the container |
| DBs first-class | yes (5 engines + libsql) | yes (9 engines) | no, one-click templates create ordinary apps | no | no |
| DB backup via API | trigger yes, download no (fetch from S3 with the destination keys the API returns) | trigger yes (`backup_now`), download no (session-only web route) | no (config backup only) | no | no |
| Runtime | Docker Swarm services | plain containers via `docker compose` | Docker Swarm services | compose or swarm | anything |
| Proxy | Traefik (`dokploy-traefik`), file provider + labels | Traefik or Caddy (`coolify-proxy`) via labels | nginx (`captain-nginx`) | none (often a user Traefik/NPM container) | whatever the user runs |
| Shared network | `dokploy-network` (overlay, attachable) | `coolify` (bridge) per destination | `captain-overlay-network` | per stack | per compose project |
| DB hostname from apps | `<appName>` (e.g. `postgres-xyz-abc123`) | `<uuid>` | `<app>` or legacy `srv-captain--<app>` | compose service name | compose service name / container name |
| Cron | `schedule` table | `ScheduledTask` | none | none | host crontab (invisible to Docker) |

What this means for the design:
1. **API-first for config, data through dumps.** Dokploy, Coolify and CapRover return enough over their APIs to rebuild projects, services, variables, domains, mounts and cron jobs without touching their Docker objects. Data is the hard part: no platform has a REST download for DB backups.
2. **For data, a "connection URL" import (D55) is the general path.** It needs the old database reachable from launchroom's import throwaway. The other path is dump files the old platform already wrote to S3, which launchroom imports as files. Section 9.3 covers what this means for the firewall.
3. **Same host is the common case and the risky one.** Old Traefik/nginx owns 80/443, launchroom's Caddy runs on the host network and wants the same ports (docs/05). launchroomd and dockerd-guard must keep refusing to change anything not labelled `launchroom.managed=true`. Reading foreign containers needs a new read-only, typed inspection task.
4. **Dependencies are implicit everywhere.** Apps and databases only connect through env var values that contain a hostname. The importer has to rebuild launchroom connections and references from those strings (section 8).

---

## 1. Dokploy

### 1.1 API

- **Handler:** `apps/dokploy/pages/api/[...trpc].ts` mounts the whole tRPC `appRouter` through `createOpenApiNextHandler` from the `@dokploy/trpc-openapi` fork.
  - Every procedure is `/api/<router>.<procedure>`.
  - Queries are `GET` with input in the query string, e.g. `GET /api/application.one?applicationId=...`.
  - Mutations are `POST` with a JSON body.
  - Subscriptions (`backup.restoreBackupWithLogs`, `transfer.start`) have `openapi.enabled: false`, so REST can't reach them.
  - Body limits are 10 MB JSON and 1 GB multipart (`packages/server/src/constants/index.ts:29-37`).
- **Base URL and spec:** `https://<dokploy-host>/api`.
  - The live OpenAPI document is at `GET /api/settings.getOpenApiDocument` (`apps/dokploy/server/api/routers/settings.ts:729`).
  - The committed `openapi.json` is stale (no `dockerVolume`, `transfer`, `vaultProvider`). Build against the live document and tolerate missing routers on older instances.
  - Docs: https://docs.dokploy.com/docs/api
- **Auth:** header `x-api-key: <key>` (`packages/server/src/lib/auth.ts:571-668`, better-auth `apiKey` plugin at `auth.ts:501`).
  - A key is bound to one organization (`metadata.organizationId`). A key without it is rejected.
  - Permissions come from the user's `member` row. Owner and admin see everything. Members are filtered by `accessedProjects` / `accessedEnvironments` / `accessedServices`, so an import with a member's key can silently miss resources. **Ask for an owner or admin key** and say why.
- **Creating a key in the UI:** Settings → Profile → API keys, with name, optional expiry and organization (`apps/dokploy/pages/dashboard/settings/profile.tsx`, `components/dashboard/settings/api/add-api-key.tsx`). The procedure is `user.createApiKey` (`routers/user.ts:783`).
- **Routers** (`apps/dokploy/server/api/root.ts:68-126`): `project`, `environment`, `application`, `compose`, `postgres`, `mysql`, `mariadb`, `mongo`, `redis`, `libsql`, `domain`, `mounts`, `port`, `redirects`, `security`, `schedule`, `backup`, `volumeBackups`, `destination`, `server`, `sshKey`, `registry`, `network`, `certificates`, `previewDeployment`, `dockerVolume`, `transfer`, `vaultProvider`, `organization`, `tag`.
- **Procedures an importer needs:**

| Need | Procedure |
|---|---|
| Projects (tree with service IDs) | `GET project.all`; `project.one{projectId}` |
| Environments | `environment.byProjectId{projectId}`, `environment.one{environmentId}` (includes `env`) |
| Apps | `application.one{applicationId}` |
| Compose | `compose.one{composeId}`, `compose.loadServices{composeId,type:'cache'}`, `compose.getConvertedCompose{composeId}` (final YAML with injected Traefik labels) |
| Databases | `postgres.one{postgresId}`, `mysql.one{mysqlId}`, `mariadb.one{mariadbId}`, `mongo.one{mongoId}`, `redis.one{redisId}`, `libsql.one` |
| Domains | `domain.byApplicationId`, `domain.byComposeId`, `domain.one` |
| Mounts | `mounts.listByServiceId{serviceType, serviceId}`, `mounts.one`; compose volumes via `compose.loadMountsByService` |
| Redirects, basic auth, ports | included in `application.one` relations (`redirects`, `security`, `ports`) |
| Cron | `schedule.list{id, scheduleType}`, `schedule.one` |
| Backups | `backup.one`, `backup.listBackupFiles{destinationId, search, serverId?}` (rclone `lsjson`, max 100 entries, `routers/backup.ts:513-620`), `backup.manualBackupPostgres|MySql|Mariadb|Mongo|Compose|Libsql|WebServer{backupId}` |
| S3 destinations | `destination.all`, `destination.one` |
| Servers, keys, registries | `server.all`, `server.one`, `sshKey.all`, `registry.all` |
| Networks, volumes | `network.all`, `dockerVolume.getVolumes`, `dockerVolume.listVolumeFiles`, `dockerVolume.readVolumeFile` |

- **`project.all` shape** (`routers/project.ts:277-483`): for admins, every project column including `project.env`. Environments only carry `name`, `environmentId` and `isDefault`. Services only carry IDs, plus name and status for apps and compose. So an import is one `project.all` followed by one `.one` call per service.

### 1.2 Secrets in API responses

- **Encrypted at rest, decrypted on read:** the custom column type `encryptedText` (`packages/server/src/db/schema/utils.ts:12-32`) is AES-256-GCM with prefix `enc:v1:`. The key comes from `ENCRYPTION_KEY` or `BETTER_AUTH_SECRET` (`packages/server/src/lib/encryption.ts`).
  - It covers `env` on project, environment, application, compose and every DB table, plus app `previewEnv`, `buildArgs`, `buildSecrets`, `previewBuildArgs` and `previewBuildSecrets`.
  - `fromDriver` decrypts, so **API responses carry plain text**.
- **Plain `text` columns, never encrypted:**
  - `databasePassword` (verified: `packages/server/src/db/schema/postgres.ts:59`), `rootPassword` on mysql and mariadb, `password` on redis.
  - `destination.accessKey` and `secretAccessKey`.
  - `security.password` (basic auth).
  - `registry.password`, `application.password` (image registry), `ssh_key.privateKey`.
- **What each read returns:**
  - `postgres.one` (`routers/postgres.ts:137`, `services/postgres.ts:70`) and the other DB `.one` calls return the whole row, including password and env.
  - `application.one` returns `env`, `buildArgs` and `buildSecrets`, but strips git-provider tokens and the registry password (`services/application.ts:94-133`). Private registry credentials therefore have to be entered again.
  - `destination.one` / `destination.all` return `secretAccessKey` unredacted (`routers/destination.ts:105-127`). That is how an importer can read the backup files on S3.
  - `server.one` blanks the SSH key (`redactServerSshKey`, `services/server.ts:63`).
- **Env references are returned unresolved:** `${{project.VAR}}`, `${{environment.VAR}}`, `${{VAR}}` and `${{vault.*}}` (external secret providers in the `vaultProvider` table: HashiCorp, Infisical, AWS, Doppler and others) are resolved at deploy time (`utils/docker/utils.ts:461-522`, `withResolvedVaultRefs`).
  - Project and environment refs map onto launchroom shared variables.
  - Vault refs can't be resolved by the importer. Mark them "needs a value".

### 1.3 Resource model and networking

- **Hierarchy:** organization → project (`schema/project.ts`, has `env`) → environment (`schema/environment.ts`, `env`, `isDefault`) → services (`application`, `compose`, `postgres`, `mysql`, `mariadb`, `mongo`, `redis`, `libsql`). Each service has `environmentId` and an optional `serverId` (null means the Dokploy host itself).
- **Names:** every service has `appName` = `<type>-<verb>-<adj>-<noun>-<6 chars>` (`generateAppName`, `utils.ts:58`). It is the Swarm service name **and the DNS hostname**.
- **Apps and databases run as Docker Swarm services** (`docker.createService` with `Name: appName`; `utils/databases/postgres.ts`, `utils/builders/index.ts:137,205`).
  - Networks come from `resolveServiceNetworks` (`services/network.ts:374-399`): `dokploy-network` plus custom overlay networks in `networkIds`, unless `detachDokployNetwork` is set. A `networkSwarm` JSON override wins over both.
  - `dokploy-network` is created with `docker network create --driver overlay --attachable dokploy-network` (`setup/server-setup.ts:476`).
  - So **every app and DB in the whole instance shares one flat network by default**, across projects. That is why a central DB used by many projects is easy to set up in Dokploy.
  - DBs use `EndpointSpec` mode `dnsrr`. `externalPort` is published in host mode.
- **Internal URLs shown in the UI** (`components/dashboard/<db>/general/show-internal-*-credentials.tsx`). These are the strings to look for in other services' env:
  - `postgresql://user:pass@<appName>:5432/<db>`
  - `mysql://…@<appName>:3306/<db>`, `mariadb://…@<appName>:3306/<db>`
  - `mongodb://user:pass@<appName>:27017/?authSource=admin&directConnection=true`
  - `redis://default:pass@<appName>:6379`
- **Compose networking:**
  - Only compose services that have domains are joined to `dokploy-network`. Labels add `traefik.docker.network` / `traefik.swarm.network=dokploy-network`.
  - `isolatedDeployment` creates a network named `<appName>`, attaches all services to it and connects Traefik to it (`utils/builders/compose.ts:60-62`, `utils/docker/collision.ts`).
  - Extra per-service networks are in `compose.serviceNetworks` (jsonb).

### 1.4 Databases and their data

- **Columns** (`packages/server/src/db/schema/{postgres,mysql,mariadb,mongo,redis}.ts`):
  - Common: `name`, `appName`, `description`, `dockerImage` (postgres default `postgres:18`), `command`, `args[]`, `env`, cpu and memory limits and reservations, `externalPort`, `replicas`, the `*Swarm` JSON columns (healthCheck, restartPolicy, placement, labels, network, endpointSpec, ulimits, ...), `environmentId`, `serverId`, `networkIds`, `detachDokployNetwork`, `applicationStatus`.
  - Postgres, MySQL and MariaDB: `databaseName`, `databaseUser`, `databasePassword`. MySQL and MariaDB add `rootPassword`.
  - Mongo: `databaseUser`, `databasePassword`, `replicaSets`, and no database name.
  - Redis: `password` only.
- **Data location:** a named volume `${appName}-data`, created as a `mount` row when the DB is created (`services/postgres.ts:21-32`, `routers/postgres.ts:109-116`).

| Engine | Mount path |
|---|---|
| Postgres | `/var/lib/postgresql/data`, or `/var/lib/postgresql/<ver>/docker` for 18+ images |
| MySQL / MariaDB | `/var/lib/mysql` |
| Mongo | `/data/db` |
| Redis | `/data` |
| libsql | `/var/lib/sqld` |

  On a remote server the volume lives on that server (`serverId`).
- **Built-in backups** (`schema/backups.ts`): `schedule` (cron), `enabled`, `database`, `prefix`, `destinationId`, `keepLatestCount`, `backupType` (`database|compose`), `databaseType` (`postgres|mariadb|mysql|mongo|web-server|libsql`), `metadata` (DB credentials for compose-hosted DBs).
  - Destinations are S3 only: `provider`, `accessKey`, `secretAccessKey`, `bucket`, `region`, `endpoint`, `additionalFlags[]`. Uploads go through rclone (`utils/backups/utils.ts:71`).
- **Dump commands:** run with `docker exec` in the running task (`packages/server/src/utils/backups/utils.ts:99-131`, verified).
  - Postgres: `pg_dump -Fc --no-acl --no-owner | gzip`. This is a **custom-format dump, gzipped, named `.sql.gz`**. launchroom must sniff the content (gunzip, then the `PGDMP` magic), not trust the extension.
  - MySQL: `mysqldump --single-transaction --no-tablespaces --quick -u root <db> | gzip`.
  - MariaDB: `mariadb-dump ... | gzip`.
  - Mongo: `mongodump -d <db> --archive --gzip`, file `.bson.gz`.
  - Redis has **no** backup.
- **File naming:** `<appName>/<prefix>/<ISO timestamp with : and . replaced by ->.sql.gz`. Compose DB backups use `<appName>_<serviceName>/…`. The web-server backup is `webserver-backup-<ts>.zip`: a pg_dump of Dokploy's own DB plus an rsync of `/etc/dokploy`.
- **Getting a dump through the API:**
  1. If no backup is configured, one has to be created first. `backup.create` is a write: ask the user, or tell them to configure one.
  2. Trigger it with `backup.manualBackupPostgres{backupId}`.
  3. List the file with `backup.listBackupFiles`.
  4. **There is no download endpoint.** Read the object from S3 with the destination credentials from `destination.one`, then import it as a D55 file import.
  - This fits D55 directly: D55 accepts `pg_dump -Fc`, `mysqldump`/`mariadb-dump` SQL and `mongodump --archive`, all optionally gzipped.
- **Restore** is subscription-only (`backup.restoreBackupWithLogs`, `routers/backup.ts:622`), so it doesn't matter for the importer.
- **Volume backups** (`volumeBackups.*`): `docker run ubuntu tar cvf` → `<volumeName>-<ts>.tar` on S3 (`utils/volume-backups/backup.ts:77-99`). This also maps onto D55 volume import (`.tar`).

### 1.5 Applications and build config (`schema/application.ts:61-246`)

- **Source:** `sourceType` = `github|gitlab|bitbucket|gitea|git|docker|drop`.
  - GitHub: `repository`, `owner`, `branch`, `buildPath`. GitLab, Gitea and Bitbucket have the same set with a prefix.
  - Custom git: `customGitUrl`, `customGitBranch`, `customGitBuildPath`, `customGitSSHKeyId`.
  - Other source options: `enableSubmodules`, `triggerType` (push|tag), `autoDeploy`, `watchPaths`.
  - Docker: `dockerImage`, `registryUrl`, `username`, `password`.
  - `drop` is a zip upload, so there is no source to re-fetch (`dropBuildPath`). Import it as "needs a new source".
- **Build:** `buildType` = `nixpacks` (default) `|dockerfile|railpack|heroku_buildpacks|paketo_buildpacks|static`. Options: `dockerfile`, `dockerContextPath`, `dockerBuildStage`, `railpackVersion`, `herokuVersion`, `publishDirectory`, `isStaticSpa`, `buildArgs`, `buildSecrets`, `cleanCache`, `buildServerId`, `buildRegistryId`.
- **Runtime:** `command`, `args[]`, `replicas`, cpu and memory limits, the `healthCheckSwarm` JSON, `registryId`, `networkIds`, `detachDokployNetwork`, and the preview settings (`isPreviewDeploymentsActive`, `previewEnv`, `previewWildcard`, ...).
- **On disk:** code at `/etc/dokploy/applications/<appName>/code`.
- **Mapping to launchroom:** dockerfile, railpack and nixpacks (launchroom's builder choice, docs/04) and static carry over. Heroku and Paketo buildpacks have no launchroom equivalent: fall back to the detected builder, with a note.

### 1.6 Compose (`schema/compose.ts:44-130`)

- **Columns:**
  - `sourceType` = `git|github|gitlab|bitbucket|gitea|raw`. For raw, `composeFile` holds the YAML.
  - `composeType` = `docker-compose|stack`.
  - `composePath` (default `./docker-compose.yml`), `env`, `command` (override), `createEnvFile`, `suffix`, `randomize`, `isolatedDeployment`, `isolatedDeploymentsVolume`, `serviceNetworks`, `watchPaths`, `serverId`.
- **On disk:** `/etc/dokploy/compose/<appName>/code/<composePath>`; raw compose is `code/docker-compose.yml` (`utils/providers/raw.ts`).
  - The `.env` sits next to the compose file. It contains `APP_NAME`, `COMPOSE_PROJECT_NAME`, the resolved env, `DOCKER_CONFIG` and `COMPOSE_PREFIX` when randomize is on (`utils/builders/compose.ts:154-197`).
  - File mounts are in `/etc/dokploy/compose/<appName>/files/`.
- **Deploy commands:**
  - docker-compose: `docker compose -p <appName> --env-file <dir>/.env -f <path> up -d --build --remove-orphans`.
  - stack: `docker stack deploy -c <path> <appName> --prune --with-registry-auth` (`compose.ts:129-152`).
  - Containers therefore carry `com.docker.compose.project=<appName>`, or `com.docker.stack.namespace=<appName>` for stacks.
- **Domains are injected at deploy time:** Traefik labels are written into the YAML (`addDomainToCompose`, `createDomainLabels`, `utils/docker/domain.ts:267-412,494-587`).
  - Router name: `<appName>-<uniqueConfigKey>-<web|websecure>`.
  - `labels` for compose, `deploy.labels` for stack.
  - `dokploy-network` is added to the services that have domains.
  - `randomize` suffixes service and volume names.
- **Import strategy:** take the **raw** `composeFile` (or fetch it from git at `composePath`), **not** `getConvertedCompose`. Domains come from the `domain` rows, not from the injected labels. Feed the YAML through the existing D44 translator, with the `.env` values as the interpolation source.
- **Compose volumes** are not in the `mount` table. They are in the YAML. With `randomize` or isolated volumes, the real Docker volume names carry a suffix; `compose.loadMountsByService` inspects the live container.

### 1.7 Domains, redirects, basic auth, ports

- **`domain` table** (`schema/domain.ts`): `host`, `https`, `port` (default 3000), `path` (default `/`), `internalPath`, `stripPath`, `serviceName` (compose), `domainType` (`application|compose|preview`), `certificateType` (`letsencrypt|none|custom`), `customCertResolver`, `customEntrypoint`, `middlewares[]`, `forwardAuthEnabled`, `enabled`, `uniqueConfigKey`.
- **Apps use the Traefik file provider:** `/etc/dokploy/traefik/dynamic/<appName>.yml` (`utils/traefik/application.ts`, `utils/traefik/domain.ts:20-232`).
  - Routers `<appName>-router-<key>` / `<appName>-router-websecure-<key>`, service `http://<appName>:<port>`.
  - When https is on, the HTTP router only redirects.
  - Path handling uses `stripprefix-…` / `addprefix-…` middlewares.
- **`/etc/dokploy/traefik/dynamic/middlewares.yml`** holds basic auth (`auth-<appName>`, bcrypt users) and redirects (`redirect-<appName>-<key>`) (`utils/traefik/security.ts`, `middleware.ts:78-111`).
- **Other tables:**
  - `redirect`: `regex`, `replacement`, `permanent`. Apps only.
  - `security`: `username`, plain-text `password`.
  - `port`: `publishedPort`, `targetPort`, `protocol`, `publishMode` (default host).
- **www handling:** there is no field for it. The UI has presets that create regex redirects: "to-www" `^https?://(?:www.)?(.+)` → `https://www.${1}`, and "to-non-www" (`components/dashboard/application/advanced/redirects/handle-redirect.tsx:59-71`). An importer should recognise these two regexes and map them to launchroom's www redirect. Other regexes become a "kept as a note" item.
- **Custom certificates:** the `certificates` router. Import only as "re-issue with Let's Encrypt" unless launchroom supports custom certs.

### 1.8 Cron (`schema/schedule.ts`)

- **Columns:** `name`, `cronExpression`, `timezone`, `shellType` (bash|sh), `command`, `script`, `scheduleType` (`application|compose|server|dokploy-server`), `serviceName` (compose), `applicationId`, `composeId`, `serverId`, `enabled`.
- **Execution** (`utils/schedules/utils.ts`), inside the Dokploy process (node-schedule):
  - application and compose: `docker exec <container> <shell> -c <command>`.
  - server: runs `/etc/dokploy/schedules/<appName>/script.sh` on the host.
- **Import:** application and compose schedules map onto launchroom cron jobs that run in the app's image. Host scripts (`server`, `dokploy-server`) must be refused: launchroom never runs commands on the host (AGENTS.md rule 2). Show them as a note with the script text.

### 1.9 Mounts (`schema/mount.ts`)

- **Columns:** `type` (`bind|volume|file`), `hostPath`, `volumeName`, `filePath`, `content`, `mountPath`, `serviceType` and a foreign key per service.
- **How each type is mounted** (`utils/docker/utils.ts:593-775`):
  - volume uses `Source: volumeName`.
  - bind uses `Source: hostPath`.
  - file content is written to `/etc/dokploy/applications/<appName>/files/<filePath>` and bind-mounted.
- **Import:**
  - Volumes become launchroom volumes, with data through the volume import (tar).
  - File mounts become launchroom config files, if supported; their content is in the API.
  - Bind mounts of host paths are refused, as in D44. Offer an empty volume, or a volume filled from a tar of that path, made by the user.

### 1.10 Servers

- **`server` table** (`schema/server.ts:31-70`): `ipAddress`, `port`, `username`, `sshKeyId`, `serverType` (`deploy|build`), `appName`. Remote Docker is reached over SSH (`utils/servers/remote-docker.ts`, ssh2 `execAsyncRemote` in `utils/process/execAsync.ts:160`).
- **Layout:** every server uses the same paths (`paths(true)`, `constants/index.ts:118-143`): `/etc/dokploy/{applications,compose,traefik/dynamic,schedules,volume-backups,ssh,logs}`.
- **Traefik:** `dokploy-traefik` (image `traefik:v<ver>`) on 80/443, with the docker and swarm providers (`exposedByDefault:false`) plus the file provider (`setup/traefik-setup.ts:17-42,264-333`). Dokploy's own DB is the `dokploy-postgres` container.

### 1.11 Existing export features

- **No project export exists.** The closest features:
  - `project.duplicate` / `environment.duplicate` (within one instance).
  - `transfer.start` (subscription only; volumes as `docker run alpine tar -czf -` streams, `services/transfer.ts:191-201`).
  - The web-server backup zip.
- **Templates:** `compose.import` takes base64 JSON `{compose: <yaml>, config: <TOML>}`. The TOML has `variables`, `config.domains`, `config.env` and `config.mounts`, with `${domain}` and `${password}` helpers (`routers/compose.ts:969-1085`, `templates/processors.ts:32-58`). Not needed for import, but it shows how Dokploy users think about templates.

---

## 2. Coolify v4

### 2.1 API

- **Base path:** `/api/v1` (`routes/api.php`). `GET /api/health` and `GET /api/v1/health` need no auth.
  - Docs: https://coolify.io/docs/api-reference/authorization, with the OpenAPI document in the repo (`openapi.yaml`).
- **Auth:** `Authorization: Bearer <id>|<token>` (Sanctum; sha256 stored; `app/Models/User.php:263`).
  - Each token is bound to the team that was current when it was created.
  - Middleware (api.php:67-69): `auth:sanctum`, `api.token.team`, `ApiAllowed`, `api.sensitive`, plus `api.ability:<x>` on each route (`app/Http/Kernel.php:112-114`).
- **Creating a token in the UI:** Keys & Tokens → API tokens (`/security/api-tokens`, `app/Livewire/Security/ApiTokens.php`).
  - Abilities: `read` (default), `read:sensitive`, `write`, `write:sensitive`, `deploy`, `root`.
  - Members can only get read tokens (`app/Http/Middleware/ApiAbility.php`, `EnsureTokenBelongsToCurrentTeamMember.php`).
- **The API is off by default on self-hosted instances.** `ApiAllowed.php` returns 403 "API is disabled." when `instanceSettings()->is_api_enabled` is false. The default was set to false by `database/migrations/2024_09_26_083441_disable_api_by_default.php` (verified).
  - There is also an IP allow-list (`ApiIpAllowed`).
  - The user has to enable the API in Settings (Advanced) first. The import wizard must say this step by step, including the allow-list.
- **Sensitive fields:** `app/Http/Middleware/ApiSensitiveData.php` sets `can_read_sensitive` = token has `root` or `read:sensitive` **and** the token's user is admin or owner. Without it, these are hidden:
  - DBs (`DatabasesController::removeSensitiveData`): `internal_db_url`, `external_db_url`, `init_scripts`, all `*_password`.
  - Apps (`ApplicationsController.php:106`): `custom_labels`, `dockerfile`, `docker_compose(_raw)`, webhook secrets, `http_basic_auth_password`.
  - Services (`ServicesController.php:54`): `docker_compose_raw` and `docker_compose`.
  - Env `value` / `real_value` (`EnvironmentVariable::$hidden`), file storage `content`.
- **Locked variables** (`is_shown_once`) **never** return their value, even with `read:sensitive`. The importer must list them as "needs a value".
- **The token to ask for is `read` + `read:sensitive` from an owner or admin.** Never `root`, and never write unless we trigger backups (below).
- **Read routes** (all `GET /api/v1/...`):

| Need | Route |
|---|---|
| Teams, team shared vars | `/teams`, `/team`, `/team/envs` |
| Projects | `/projects`, `/projects/{uuid}` (with environments), `/projects/{uuid}/environments`, `/projects/{uuid}/envs` (project shared vars) |
| Environment content | `/projects/{uuid}/{environment_name_or_uuid}`. It **skips keydb, dragonfly and clickhouse** (`ProjectController.php:171`), so use `/databases`. Shared vars at `/projects/{uuid}/environments/{env}/envs` |
| Everything at once | `/resources` (apps, services, DBs, each with `type`) |
| Servers | `/servers`, `/servers/{uuid}`, `/servers/{uuid}/resources`, `/servers/{uuid}/domains`, `/servers/{uuid}/envs`, `/servers/{uuid}/proxy`, `/servers/{server_uuid}/destinations` |
| Apps | `/applications`, `/applications/{uuid}`, `/applications/{uuid}/envs` (production and preview merged, filter `is_preview`), `/applications/{uuid}/storages`, `/applications/{uuid}/scheduled-tasks`, `/applications/{uuid}/tags` |
| Databases | `/databases`, `/databases/{uuid}`, `/databases/{uuid}/envs`, `/databases/{uuid}/storages`, `/databases/{uuid}/backups`, `/databases/{uuid}/backups/{scheduled_backup_uuid}/executions` |
| Services (compose) | `/services`, `/services/{uuid}`, `/services/{uuid}/envs`, `/services/{uuid}/storages`, `/services/{uuid}/applications`, `/services/{uuid}/databases`, `/services/{uuid}/scheduled-tasks` |
| Other | `/security/keys`, `/s3-storages`, `/github-apps`, `/deployments` |

### 2.2 Resource model and networking

- **Hierarchy:** Team → Project → Environment → resources: `Application`, `Service` (compose, including one-click templates) and `Standalone{Postgresql,Mysql,Mariadb,Mongodb,Redis,Keydb,Dragonfly,Clickhouse,Sqlite}`.
  - Each resource has a polymorphic destination (`StandaloneDocker` or `SwarmDocker`): `server_id`, `name`, `network`.
  - The default network is **`coolify`** (`app/Actions/Server/InstallDocker.php:42-43`, `database/seeders/StandaloneDockerSeeder.php:20`).
- **Standalone DBs:** container name = compose service = hostname = the DB's **`uuid`** (`app/Actions/Database/StartPostgresql.php:36,100-125`).
  - The container sits on the destination network, declared external.
  - The compose file is in `/data/coolify/databases/<uuid>/`.
  - A public port goes through an nginx sidecar `<uuid>-proxy` (`StartDatabaseProxy.php:35`).
- **`internal_db_url`** (model accessors, host is always the uuid):
  - `postgres://user:pass@<uuid>:5432/<db>`
  - `mysql://user:pass@<uuid>:3306/<db>` (MariaDB also uses the `mysql://` scheme)
  - `mongodb://user:pass@<uuid>:27017/?directConnection=true`
  - `redis://[user]:pass@<uuid>:6379/0` (KeyDB and Dragonfly use the same form)
  - `clickhouse://user:pass@<uuid>:9000/<db>`
  - `external_db_url` uses the server IP and `public_port` when `is_public`.
- **Applications:** container name is `<uuid>-<YmdTHis>`, or a fixed `<uuid>` / `custom_internal_name` when `is_consistent_container_name_enabled` (`generateApplicationContainerName`, `bootstrap/helpers/docker.php:573`). Network aliases add `custom_network_aliases`.
- **Compose (Service, or an Application with `build_pack=dockercompose`):**
  - Each resource gets its own network named `<uuid>`.
  - Containers are named `<serviceName>-<uuid>`.
  - Named volumes are renamed `<uuid>_<name>` (`bootstrap/helpers/parsers.php` ~1118, 2454, 2966-3007).
  - `coolify-proxy` is connected to the resource network (`app/Actions/Service/StartService.php:71`).
  - With `connect_to_docker_network` (a Service column, or `application_settings.connect_to_docker_network`), containers also join `coolify`. This is how a compose app reaches a standalone DB (StartService.php:58-68). The flag is the strongest sign of an app-to-standalone-DB dependency.

### 2.3 Databases and their data

- **Columns:**
  - Postgres: `postgres_user`, `postgres_password`, `postgres_db`, `postgres_initdb_args`, `postgres_host_auth_method`, `postgres_conf`, `init_scripts`.
  - MySQL: `mysql_root_password`, `mysql_user`, `mysql_password`, `mysql_database`, `mysql_conf`. MariaDB has the matching `mariadb_*` columns.
  - Mongo: `mongo_initdb_root_username`, `mongo_initdb_root_password`, `mongo_initdb_database`, `mongo_conf`.
  - Redis: the password moved into env `REDIS_PASSWORD` / `REDIS_USERNAME` (`2024_10_16_120026_move_redis_password_to_envs.php`). It comes from `/databases/{uuid}/envs`, not the DB row.
  - KeyDB: `keydb_password`. Dragonfly: `dragonfly_password`. ClickHouse: `clickhouse_admin_user`, `clickhouse_admin_password`, `clickhouse_db`.
  - Shared: `image`, `is_public`, `public_port`, `ports_mappings`, `limits_*`, `enable_ssl`, `ssl_mode`, `custom_docker_run_options`, `health_check_*`.
- **Encrypted at rest:** passwords use Laravel `encrypted` casts (APP_KEY). Env values, file-volume content, S3 keys and private keys are encrypted too. Reading Coolify's Postgres directly would need APP_KEY from `/data/coolify/source/.env`. **The API is the clean route.**
- **Data volumes** (`LocalPersistentVolume` rows created in each model's `booted()`; verified for `postgres-data-<uuid>` in `app/Models/StandalonePostgresql.php:109`):

| Engine | Volume | Mount |
|---|---|---|
| Postgres | `postgres-data-<uuid>` | `/var/lib/postgresql/data` (PG 18+: `/var/lib/postgresql`) |
| MySQL / MariaDB | `mysql-data-<uuid>` / `mariadb-data-<uuid>` | `/var/lib/mysql` |
| MongoDB | `mongodb-db-<uuid>`, `mongodb-configdb-<uuid>` | `/data/db`, `/data/configdb` |
| Redis / KeyDB / Dragonfly | `redis-data-<uuid>` etc. | `/data` |
| ClickHouse | `clickhouse-data-<uuid>` | `/var/lib/clickhouse` |
| SQLite | `sqlite-data-<uuid>` | `/var/lib/sqlite` |

- **Backups:** `ScheduledDatabaseBackup` has `frequency` (cron), `save_s3`, `s3_storage_id`, `databases_to_backup`, `dump_all`, retention fields and `disable_local_backup`. Executions record `filename` (absolute path on the server), `size`, `status` and `s3_uploaded`.
  - Path: `/data/coolify/backups/databases/<team-slug>-<team_id>/<db-name-slug>-<uuid>/` (`app/Jobs/DatabaseBackupJob.php` ~318).
  - S3 upload goes through `mc cp` to `<bucket>/data/coolify/backups/...`.

| Engine | File | Format |
|---|---|---|
| Postgres | `pg-dump-<db>-<ts>-<id>.dmp` | `pg_dump --format=custom --no-acl --no-owner` (not gzipped) |
| Postgres all | `pg-dump-all-<ts>-<id>.gz` | `pg_dumpall`, gzip |
| MySQL / MariaDB | `mysql-dump-<db>-…dmp` / `mariadb-dump-…` | plain SQL despite `.dmp` |
| Mongo | `mongo-dump-<db>-<ts>-<id>.tar.gz` | `mongodump --gzip --archive` (an archive, not a tar) |
| ClickHouse | `clickhouse-backup-<ts>-<id>.zip` | native BACKUP |
| Redis, KeyDB, Dragonfly | none | `isBackupSolutionAvailable() = false` |

  The extensions lie in both directions, so content sniffing is required (as for Dokploy).
- **Triggering a backup:** there is no dedicated route. `POST /databases/{uuid}/backups` or `PATCH /databases/{uuid}/backups/{scheduled_backup_uuid}` with `backup_now: true` dispatches `DatabaseBackupJob` (`DatabasesController.php` ~1104, ~1334). This needs a `write` token.
- **Downloading:** only web routes with session auth, admin only: `GET /download/backup/{executionId}` and `/download/volume-backup/{executionId}` (`routes/web.php:448-524`, streamed over SSH by `streamBackupFromServer` in `bootstrap/helpers/databases.php:227`). **A Bearer token can't download.** The options:
  - (a) S3: the backup must have `save_s3`, and `/s3-storages/{uuid}` with `read:sensitive` gives the keys.
  - (b) The user downloads the file in Coolify's UI and uploads it to launchroom (D55 file import).
  - (c) A connection URL import.
- **Volume backups** (newer versions): `PUT /{applications|databases|services}/{uuid}/storages/{storage_uuid}/backups`, run with `POST .../backups/run`. Files go to `/data/coolify/backups/volumes/<team>/<target-uuid>/<type>-<name>-<ts>.tar.gz` (`app/Jobs/VolumeBackupJob.php:79-80`).
- **Coolify has a DB import API too** (`POST /databases/{uuid}/imports/uploads`, `POST /databases/{uuid}/imports`). It is not needed, but it shows users expect this.

### 2.4 Applications and build config (`app/Models/Application.php`, `ApplicationSetting.php`)

- **Git:**
  - `git_repository`, `git_branch`, `git_commit_sha`, `base_directory`, `publish_directory`, `watch_paths`.
  - Source is a morph to `GithubApp` / `GitlabApp`, or a deploy key `private_key_id`. Public repos have neither.
- **Build packs** (`app/Enums/BuildPackTypes.php`): `nixpacks`, `static`, `dockerfile`, `dockercompose`, `railpack`. `dockerimage` exists in code (`POST /applications/dockerimage`) with `docker_registry_image_name` / `_tag`.
  - Also: `install_command`, `build_command`, `start_command`, an inline `dockerfile`, `dockerfile_location`, `dockerfile_target_build`.
- **Runtime:**
  - `ports_exposes`, `ports_mappings`, `health_check_*`, `limits_*`.
  - `pre_deployment_command` / `post_deployment_command`. These map onto launchroom release commands, if present.
  - `custom_docker_run_options` (free-form `docker run` flags) must be parsed by allow-list like D44 and mostly refused.
  - `custom_labels` (base64, newline-separated).
  - `is_http_basic_auth_enabled`, `http_basic_auth_username` / `_password`.
- **Settings:** `is_static`, `is_spa`, `is_force_https_enabled`, `is_auto_deploy_enabled`, `is_preview_deployments_enabled`, `is_git_submodules_enabled`, `is_git_lfs_enabled`, `is_raw_compose_deployment_enabled`, `is_gpu_enabled`, `use_build_secrets`, `inject_build_args_to_dockerfile`, `stop_grace_period`.
- **Env** (`EnvironmentVariable`): `key`, `value`, `real_value` (resolved), `is_buildtime`, `is_runtime`, `is_preview`, `is_multiline`, `is_literal`, `is_shown_once`, `comment`.
  - Shared references: `{{team.KEY}}`, `{{project.KEY}}`, `{{environment.KEY}}`, `{{server.KEY}}` (`bootstrap/helpers/constants.php:110`, resolution in `EnvironmentVariable.php:442-500`).
  - Map them onto launchroom shared variables. `team` and `server` scopes become copied values with a note.
- **On disk:** `/data/coolify/applications/<uuid>/docker-compose.yaml` and `.env` (generated at deploy).

### 2.5 Services (compose)

- **`Service`:** `docker_compose_raw` (user input) and `docker_compose` (parsed, with labels), `service_type` (one-click template id), `connect_to_docker_network`.
- **Children:**
  - `ServiceApplication`: `name` (compose key), `fqdn`, `image`, `ports`, `exposes`, `is_force_https_enabled`, `is_stripprefix_enabled`.
  - `ServiceDatabase`: `public_port`, `is_public`.
- **On disk:** `/data/coolify/services/<uuid>/docker-compose.yml` and `.env` (`Service.php:1576-1627`). Start command: `docker compose --project-directory <dir> -f <dir>/docker-compose.yml --project-name <uuid> up -d`.
- **Magic env:**
  - `SERVICE_FQDN_<NAME>[_<PORT>]` and `SERVICE_URL_<NAME>[_<PORT>]` (domains).
  - `SERVICE_PASSWORD_*`, `SERVICE_PASSWORD_64_*`, `SERVICE_USER_*`, `SERVICE_BASE64_*`, `SERVICE_REALBASE64_*`, `SERVICE_HEX_*` (generated secrets, `generateEnvValue` in `bootstrap/helpers/shared.php:2057+`). They are stored as env rows on the Service, so `/services/{uuid}/envs` returns their concrete values.
  - **Import:** use `docker_compose_raw` and replace the magic variables with their stored values (keep the data's passwords), or map `SERVICE_FQDN_*` to launchroom domain references.
- **One-click templates:** `service_type` names the template. When launchroom has a matching template (`dashboard/resources/templates`), offer it, but carry the generated passwords over: the existing data was created with them.

### 2.6 Domains

- **Applications:** `fqdn` is comma-separated URLs with scheme. An optional `:port` is the container port (`docker.php:804,989`).
  - `redirect` = `both|www|non-www` (`app/Enums/RedirectTypes.php`). This maps directly onto a www setting.
  - `is_force_https_enabled`.
- **Compose apps:** `docker_compose_domains` is JSON keyed by service, e.g. `{"web":{"domain":"https://a.com,https://b.com"}}`. For Services, each `ServiceApplication.fqdn`.
- **Labels:** `generateLabelsApplication` (docker.php:1201), `fqdnLabelsForTraefik` (:931), `fqdnLabelsForCaddy` (:777).
  - Proxy type per server: `TRAEFIK` (default), `CADDY`, `NGINX`, `NONE` (`app/Enums/ProxyTypes.php`, `servers.proxy` JSON).
  - Dynamic config lives in `/data/coolify/proxy/dynamic` (Traefik) or `/data/coolify/proxy/caddy/dynamic/Caddyfile`.
- **Hand-written routes:** users sometimes add routes as Traefik dynamic files under `/data/coolify/proxy/dynamic/`. The API exposes the proxy config (`/servers/{uuid}/proxy`, secrets stripped). Domains that only exist there must be reported as "found in your proxy config, not attached to an app".
- **Basic auth:** `http_basic_auth_*`, or middlewares in `custom_labels`.

### 2.7 Scheduled tasks

- **`ScheduledTask`:** `name`, `command`, `frequency` (cron or alias such as `daily`), `container` (compose service name), `timeout`, `enabled`, and `application_id` or `service_id`. DBs have no tasks.
- **Execution** (`app/Jobs/ScheduledTaskJob.php:158-188`): `docker exec <container> sh -c '<command>'` over SSH in the **running** container. On launchroom, a cron job usually runs in a fresh container from the same image. Commands that depend on the running container's state (local files, a process) behave differently; note this in the preview.

### 2.8 Volumes and files

- **`LocalPersistentVolume`:** `name` (Docker volume name), `mount_path`, `host_path` (set means a bind mount).
- **`LocalFileVolume`:** `fs_path` (host path under `/data/coolify/{applications,services}/<uuid>/...`), `mount_path`, `content` (encrypted, needs `read:sensitive`), `is_directory`, `is_based_on_git`, `chown` / `chmod`. File volumes carry over as content. Directory file volumes have no content in the API; they need a tar.

### 2.9 Servers

- **`Server`:** `ip`, `port`, `user`, `private_key_id`, `proxy` JSON. All Docker work goes over SSH, **even for the Coolify host itself** (server id 0, `ip = host.docker.internal`; `database/seeders/ProductionSeeder.php:116-127`).
- **`/data/coolify` layout:** `applications/`, `services/`, `databases/`, `backups/`, `proxy/`, `ssh/`, `source/` (`bootstrap/helpers/shared.php:80-106`).

### 2.10 Existing export features

- **Server transfer:** `GET /servers/{uuid}/export` and `POST /servers/import` exist but are gated by `abort_unless(isDev(), 404)` (`app/Http/Controllers/Api/ServerTransferController.php`, `docs/dev-only-features.md:25`), so they don't work in production.
  - `app/Services/ServerTransfer/ServerTransferExporter.php` (lines 498-994) is still the best list of every field Coolify considers part of a resource. Use it as the checklist for our field mapping (read it; don't copy it).
- **Clone:** `POST /{applications|databases|services}/{uuid}/clone` (within an instance only).

---

## 3. CapRover

- **API:** undocumented; it is what the web UI and CLI use. Base `/api/v2`.
  - `POST /api/v2/login {password, otpToken?}` returns `data.token`. Send it as `x-captain-auth`, with header `x-namespace: captain`. Five failed logins in 30 s cause a backoff. Source: https://github.com/caprover/caprover/blob/master/src/routes/login/LoginRouter.ts, `src/utils/CaptainConstants.ts`.
  - There are no API keys. The importer needs the dashboard password (and an OTP when 2FA is on). Use it once, never store it, and say so in the UI.
- **`GET /api/v2/user/apps/appDefinitions`** returns `{appDefinitions[], rootDomain, captainSubDomain, defaultNginxConfig}` with **nothing redacted**: env values, `httpAuth`, `appPushWebhook.repoInfo` (git user, password, SSH key) and `appDeployTokenConfig` (`src/handlers/users/apps/appdefinition/AppDefinitionHandler.ts`).
- **App model** (`src/models/AppDefinition.ts`):
  - `envVars [{key,value}]`, `volumes [{containerPath, volumeName? | hostPath?}]`, `ports [{containerPort, hostPort, protocol, publishMode}]`.
  - `customDomain [{publicDomain, hasSsl}]`, `hasDefaultSubDomainSsl`, `forceSsl`, `redirectDomain`, `websocketSupport`, `containerHttpPort`, `notExposeAsWebApp`.
  - `instanceCount`, `nodeId`, `networks[]`, `customNginxConfig`, `preDeployFunction`, `serviceUpdateOverride`, `projectId`, `tags`.
  - `versions[{deployedImageName, gitHash}]`, `httpAuth {user, password}`.
- **Naming:**
  - Since 1.15 the Swarm service and hostname are the app name. Older apps (`isLegacyAppName`) use `srv-captain--<app>`, and the alias still works (`getServiceName` in `src/datastore/AppsDataStore.ts`).
  - Volumes: plain name now, `captain--<name>` before 1.15 (https://caprover.com/docs/data-persistence).
  - Env values may contain either form, so match both.
- **Runtime:** Docker Swarm, even on one node. Every app joins `captain-overlay-network`.
  - Routing is nginx (`captain-nginx`, config in `/captain/generated/nginx/conf.d`).
  - State lives in `/captain/data` (https://caprover.com/docs/fundamentals/how-caprover-works).
  - Persistent apps are pinned to the node that holds their volume.
- **Databases:** one-click apps (https://caprover.com/docs/one-click-apps) create ordinary apps. A database is detected by image (`postgres:*`, `mysql:*`, ...), and its credentials are only its env vars (`POSTGRES_PASSWORD`, ...). There are no DB backups.
- **Backup:** `POST /api/v2/user/system/createbackup` returns a download token for a `.tar` of `/captain/data` (definitions, certs, registry). It has no volume or DB data (https://caprover.com/docs/server/backup). The tar is an offline alternative to the API: the user uploads it and we parse the definitions.
- **Build:** a `captain-definition` file (schemaVersion 2: `imageName` | `dockerfilePath` | `dockerfileLines` | `templateId`, https://caprover.com/docs/deployments/captain-definition) at `captainDefinitionRelativeFilePath`. Git source comes from `appPushWebhook.repoInfo.repo` / `branch`.
  - `dockerfileLines` is an inline Dockerfile. It maps onto a launchroom Dockerfile build only if launchroom supports inline Dockerfiles; otherwise the user commits it.
- **Cron:** none built in (https://github.com/caprover/caprover/discussions/1530). Users run cron containers, which are detected as workers with a cron-looking image (e.g. `mcuadros/ofelia`, `jobber`) and noted.
- **`customNginxConfig`** can contain anything (rewrites, auth, headers). Report it as a note and never translate it.

## 4. Portainer

- **Auth:** `X-API-Key: <token>`. Tokens are created under My account → Access tokens, shown once, with the creator's rights (https://docs.portainer.io/api/access). The alternative is `POST /api/auth` → JWT.
- **Routes:**
  - `GET /api/endpoints` (environments).
  - `GET /api/stacks`, `GET /api/stacks/{id}`.
  - `GET /api/stacks/{id}/file` → `{StackFileContent}`. It returns 409 if a git stack changed without a redeploy (https://github.com/portainer/portainer/blob/develop/api/http/handler/stacks/stack_file.go).
  - The Docker Engine proxy: `/api/endpoints/{id}/docker/containers/json`, `/containers/{id}/json`, `/volumes`, `/networks`. This gives `docker inspect` data remotely, including resolved env. It is the only platform where a remote importer can see Docker state through an API.
- **Stack** (https://github.com/portainer/portainer/blob/develop/api/portainer.go):
  - `Type` 1 swarm / 2 compose, `EndpointId`, `EntryPoint`, `ProjectPath` (`/data/compose/<id>`), `AdditionalFiles`, `GitConfig`, `AutoUpdate`.
  - `Env [{name, value}]` holds plain values (no redaction in the struct; not verified against a live response).
  - Files live in Portainer's data volume: `/data/compose/<id>/docker-compose.yml` plus `stack.env`.
- **Databases** are plain containers. Portainer has no DB concept, no domains (users run their own Traefik, Nginx Proxy Manager or Caddy) and no cron.
- **Limited stacks:** stacks deployed outside Portainer appear as "limited" without a file. Treat them like plain Docker (section 5).
- **Backup:** Settings → Back up Portainer gives config only (`portainer.db`, compose files), never volumes (https://docs.portainer.io/admin/settings/general).
- **Import:** stack file + `Env` → the D44 Compose translator. Domains come from Traefik labels in the file, if any. Data goes through volumes.

## 5. Plain Docker / docker compose on a VPS

There is no API but the Engine API on the host. launchroomd is the only launchroom component there (and dockerd-guard owns the socket, D49). The importer needs a new read-only inspection capability (section 7).

- **Compose labels on containers** (https://github.com/docker/compose/blob/main/pkg/api/labels.go):
  - `com.docker.compose.project`, `.service`, `.container-number`, `.oneoff` (`True` for `compose run` leftovers; skip them), `.config-hash`, `.image`.
  - `.project.working_dir` (absolute path), `.project.config_files` (comma-separated absolute paths), `.project.environment_file`.
  - `.depends_on` (newer Compose; value like `db:service_started:false`, comma-separated; format not verified against source).
  - `.version`. Volumes and networks carry `com.docker.compose.volume` / `.network` and `.project`.
  - Swarm stacks use `com.docker.stack.namespace` and `com.docker.swarm.service.name`.
  - There is no docs.docker.com page listing these. The spec reserves the prefix: https://github.com/compose-spec/compose-spec/blob/main/spec.md.
- **What `docker inspect` gives** (Engine API https://docs.docker.com/reference/api/engine/):
  - `Config.Image`, `Config.Env` (**fully resolved**; secrets in clear; mixed with image defaults, so diff against `docker image inspect <image>`'s `Config.Env` to keep only the user's vars).
  - `Config.Cmd`, `Entrypoint`, `WorkingDir`, `User`, `ExposedPorts`, `Healthcheck`, `Labels` (Traefik: `traefik.http.routers.<r>.rule=Host(...)`, `.entrypoints`, `.tls.certresolver`, `.middlewares`, `traefik.http.services.<s>.loadbalancer.server.port`; also `caddy=` labels from caddy-docker-proxy, `VIRTUAL_HOST` / `LETSENCRYPT_HOST` env from nginx-proxy).
  - `Mounts[]` (`Type` volume|bind|tmpfs, `Name`, `Source`, `Destination`, `RW`).
  - `HostConfig`: `Binds`, `PortBindings`, `NetworkMode` (`host`!), `RestartPolicy`, `Privileged`, `CapAdd`, `Devices`, `ExtraHosts`, `Memory`, `NanoCpus`, `LogConfig`, `PidMode`, `IpcMode`.
  - `NetworkSettings.Networks` (with `Aliases`, which include the compose service name).
- **Compose file:** `.project.config_files` points to the original YAML on the host. Reading it needs host file access, which launchroomd doesn't have, and must not get broadly.
  - Options: the user pastes or uploads the file (the D44 flow that exists today), or we rebuild a compose model from inspect data, as docker-autocompose does (https://github.com/Red5d/docker-autocompose). Re-implement that idea in launchroomd; never run that tool, since it mounts the socket.
  - The original file is better: it has `${VAR}` interpolation, `build:` contexts and `depends_on`.
- **Images built locally** (`build:` in compose; image names like `<project>-<service>` with no registry) can't be pulled anywhere. The importer needs the source (git URL plus Dockerfile), or must refuse with "this image was built on the server".
- **Host cron** (crontab, systemd timers) is invisible to Docker. Only `docker exec` lines that the user pastes from their crontab could be translated. Offer a "paste your crontab" step that recognises `docker exec <container> <cmd>` and `docker compose exec <svc> <cmd>` lines.

## 6. Easypanel and Kamal (brief)

**Easypanel** (https://easypanel.io/docs):
- Docker Swarm with Traefik, config in `/etc/easypanel`. Projects contain services of type `app`, `postgres`, `mysql`, `mariadb`, `mongo`, `redis`, `compose` and `box`.
- Internal hostname: `<project>_<service>` (https://easypanel.io/docs/services/postgres says it is derived from both names; the exact form comes from third-party guides).
- Postgres data is a bind mount at `/etc/easypanel/projects/<project>/<service>/data`. Note it is a host path, not a named volume.
- DB backups go to storage providers such as S3, on a cron schedule. Builders: Buildpacks, Nixpacks, Railpack. Env tokens: `$(PROJECT_NAME)`, `$(SERVICE_NAME)`, `$(PRIMARY_DOMAIN)`.
- **API:** three generations.
  - Up to 2.30: tRPC `/api/trpc/<router>.<proc>`, e.g. `projects.listProjectsAndServices`, `services.postgres.inspectService {projectName, serviceName}`.
  - 2.31-2.32: `/api/rpc/*`.
  - From 2.33: documented `/api/<operation>` (https://easypanel.io/docs/api/endpoints).
  - Auth is `Authorization: Bearer <token>` from Settings → Users.
  - The exact current names are not verified. Treat Easypanel as phase 2 and re-check then.

**Kamal 2** (https://kamal-deploy.org/docs/configuration/overview/):
- **Config:** `config/deploy.yml` (plus a `deploy.<destination>.yml` overlay) in the app repo: `service`, `image`, `servers`/roles, `registry`, `builder`, `env.clear`, `env.secret` (names only), `volumes`, `proxy {host, ssl}`, `accessories` (DBs and Redis, with `image`, `env`, `directories`, `volumes`, `port`).
- **Secrets:** they live in `.kamal/secrets*`, often as password-manager commands that can't be resolved from the repo. On the host they end up in env files under `.kamal/apps/<service>/env/...` and in `docker inspect` Env.
- **On the host:**
  - App containers are named `<service>-<role>[-<dest>]-<version>`, with labels `service`, `role`, `destination`.
  - Accessories are `<service>-<accessory>`. The network is `kamal`. kamal-proxy holds routes in its own state, not labels (not verified).
- **Import:** parse `deploy.yml` from the connected git repo for intent (domains, roles, accessories as DBs), then match running containers by label `service` for data volumes. Cron is usually a separate role running a scheduler.

---

## 7. Same server vs new server

### 7.1 Cases

1. **launchroom on a new VPS, old platform keeps running** (the safe case, and what we should recommend).
   - Config comes from the old platform's API over the internet (dashboard URL + key).
   - Data comes from a connection URL that needs a public DB port (Dokploy `externalPort`, Coolify `is_public` + `public_port`, CapRover port mapping), or from S3 backup files, or from a dump the user uploads.
   - Cut-over is DNS, per domain, after a test on launchroom's own subdomain.
   - Risks: the old DB keeps receiving writes after the dump. Offer "final sync": stop the old app (user action), re-import with Replace, switch DNS.
   - A public DB port is an exposure: tell the user to close it again afterwards, with a reminder in the import's done state.
2. **launchroom installed on the same VPS as the old platform.**
   - **Ports:** `dokploy-traefik`, `coolify-proxy`, `captain-nginx`, Easypanel's Traefik and `kamal-proxy` all bind 80/443. launchroom's Caddy runs on the host network and needs 80/443 (docs/05). Both can't serve at once.
     - The installer has to detect this (bind test plus `docker ps` names) and offer a **side-by-side mode**: launchroom's Caddy stays off, or on other ports, until cut-over. The dashboard must then be reachable some other way (high port, or SSH tunnel docs).
     - Cut-over means the old proxy stops and Caddy starts. Stopping the old proxy is something **the user does in the old platform** (or with a documented command); launchroom never stops a container it didn't create.
     - Let's Encrypt: Caddy issues new certs at cut-over. HTTP-01 works once Caddy owns port 80. Downtime is the issuance time, typically seconds per domain. Many domains at once can hit rate limits (50 certs per registered domain per week).
   - **Firewall:** launchroom's nftables tables (docs/05) drop traffic from launchroom workloads to other Docker bridges (`br-*`, `docker0`) and RFC 1918 ranges.
     - So the D55 import throwaway can't reach `dokploy-network` / `coolify` hostnames, the old DB's container IP, or the host's private IP.
     - Reaching the old DB through the server's public IP plus a published port hairpins through Docker's DNAT into another bridge, which is also likely dropped. **This needs a test in dev.**
     - Options: (a) a narrowly scoped, time-boxed firewall exception per import (the source container's IP:port, removed afterwards; extends `LR_FIREWALL_ALLOW_PRIVATE` with a typed task); (b) a dump task that reads the source through Docker on the same host (7.2).
   - **Docker objects:** launchroomd/dockerd-guard only change objects labelled `launchroom.managed=true` (AGENTS.md). Reading foreign containers, volumes and networks is new: dockerd-guard needs a read-only allow-list for `GET /containers/json`, `/containers/{id}/json`, `/volumes`, `/networks`, `/images/{id}/json`, with **no** mutating call on foreign objects.
   - **Resources:** two platforms plus duplicated DBs on one small VPS. Copying a 20 GB volume needs 20 GB free. Check disk (`df` from launchroomd metrics) before a data copy.
   - Benefit: data can move without any network exposure (7.2), and the old platform's backups on local disk (`/data/coolify/backups/...`) are on the same machine.
3. **Old platform's server is a remote worker** (Dokploy `serverId`, Coolify remote servers): the same choice per server. launchroom can only read Docker state where a launchroomd runs, so the user installs launchroom's server agent on that machine (the normal "add server" flow), or uses API + network import.

### 7.2 Moving data on the same host

| Method | How | Pros | Cons |
|---|---|---|---|
| Connection URL (D55) | throwaway client container dumps from the source | exists; engine-correct; version checks | needs a network path through launchroom's firewall (above) |
| Old platform's backup file | trigger backup via API, then S3 (Dokploy, Coolify `save_s3`) or a local file | old platform does the dump with its own credentials | needs S3; Coolify download is session-only; Redis has none |
| Read the foreign volume | helper container mounts the foreign volume **read-only** and streams a tar (like D55 volume export) | works for Redis and any volume; no network | copying a live DB's files is unsafe (torn pages): only with the source stopped. Mounting a foreign volume breaks "never touch objects we didn't create" unless explicitly user-confirmed, read-only and audited |
| `docker exec` dump in the foreign container | `pg_dump` inside the old DB container | consistent dump, no network | exec into foreign containers is a big step for the "no run command" posture; rejected by D55 for restores. Recommend **not** doing it |

Recommendation:
- DBs: connection URL import, with a scoped firewall exception on the same host.
- Volumes and Redis: read-only foreign-volume copy, only while the old service is stopped, after a typed user confirmation naming the volume.
- Both are new typed tasks with new guard rules, so docs/09 needs an R-entry.

### 7.3 What we must never do

- Change, stop, remove, relabel, or connect to networks any container, volume, network or image we didn't create. This includes `dokploy-network`, `coolify`, `captain-overlay-network` and their proxies.
- Write into `/etc/dokploy`, `/data/coolify`, `/captain`, `/etc/easypanel`.
- Run the old platform's scripts or host-level schedules.
- Use the old platform's SSH keys. Dokploy returns them redacted; Coolify via `/security/keys` with sensitive read. Never request them.
- Leave Swarm. Dokploy, CapRover and Easypanel put the host in Swarm mode. launchroom must work on a Swarm-mode Docker host without joining or leaving the swarm itself.

---

## 8. Cross-platform: inferring dependencies

### 8.1 Signals, strongest first

1. **First-class links** (rare): Coolify `connect_to_docker_network`, a compose service's `depends_on` (label `com.docker.compose.depends_on` or YAML), and Kamal accessories (scoped to their service).
2. **Env values containing a DB's hostname.** Build a hostname index of every DB the import sees:
   - Dokploy `appName`; Coolify `uuid`; CapRover app name and `srv-captain--<app>`; Easypanel `<project>_<service>`; Kamal `<service>-<accessory>`.
   - Plain Docker: container name, compose service name, network aliases, container IP.
   - Scan every env value of every app (and compose `.env`) for:
     - URLs: `postgres(ql)?://`, `mysql://`, `mariadb://`, `mongodb(+srv)?://`, `redis(s)?://`, `rediss://`, `amqp://`, `clickhouse://`, JDBC `jdbc:postgresql://host:port/db`. Parse with a URL parser; extract user, password, host, port, db and query (`sslmode`, `authSource`).
     - Split keys: `DB_HOST`, `DATABASE_HOST`, `POSTGRES_HOST`, `PGHOST`, `MYSQL_HOST`, `REDIS_HOST`, `MONGO_HOST`, `*_HOST`, with siblings `*_PORT`, `*_USER`, `*_PASSWORD`, `*_NAME`/`*_DATABASE` grouped by prefix.
     - Shared-variable references (`${{project.DATABASE_URL}}`, `{{environment.X}}`): resolve them first, using the platform's own scopes.
3. **Credential match:** the env password equals a DB's password, and the env user and db equal the DB's user and database. This confirms a host match and catches apps that use an IP or the public hostname.
4. **Network co-membership** (plain Docker, Portainer): an app and a DB container share a non-default network. Weak on Dokploy and Coolify, where everything shares one network.
5. **Port/engine heuristics:** `*:5432` and so on in a value that points at a host we know.

Each inferred link should carry its evidence ("`DATABASE_URL` in `api` points at `postgres-main` with the same user and password"). The preview should show it, and the user confirms or unlinks.

### 8.2 Turning links into launchroom objects

- **A link** becomes a launchroom connection (`CreateConnection`), and the env value becomes a reference expression, so a later password rotation or move keeps working.
- **Only matching parts become references.** If the URL has extra query params, rebuild them around the reference. If the value can't be expressed (an unusual format), keep the literal and add a warning.
- **Database names:** keep the old DB name, user and password. The data's grants and the app's config use them. A launchroom managed database must accept imported credentials, or the importer rewrites the consumers to the new ones; the first is simpler and safer.

### 8.3 Central database used by many apps

- **Detection:** one DB hostname referenced by apps in more than one project or environment. This is common on Dokploy, where everything shares `dokploy-network`.
  - Within one DB server, apps often use **different logical databases** (`/app1`, `/app2`) or different users. Group the consumers by database name.
- **Options to offer:**
  - **(a) Keep it shared:** import the DB once, into a "shared" project (or the project with most consumers), and connect the others across projects. Only if launchroom supports cross-project connections; check docs/06 and docs/07. If not, this is a design gap to raise.
  - **(b) Split:** one launchroom database per consumer project, each importing only its logical database. The URL import takes a database in the path. This is cleaner isolation, but costs more memory on 1-2 server setups.
  - Default to (a) when the consumers share one logical database (splitting would break them), and offer (b) when each uses its own.
- **Users and roles:** a per-database dump with `--no-owner --no-privileges` (as D55 restores) loses extra roles. When consumers use different users on one server, the import must create those users, or rewrite the consumers to the managed user. Flag this.

### 8.4 Edge cases

| Case | Detection | Handling |
|---|---|---|
| DB on another server of the old platform | `serverId` / destination differs | import onto the matching launchroom server, or the user picks one; links become cross-server connections over the mesh (if supported) |
| External managed DB (RDS, Neon, Supabase, PlanetScale) | host is a public FQDN not in the hostname index | keep as an external secret variable; offer "import its data into a managed database" separately |
| Bind mounts to host paths | Dokploy `mount.type=bind`, Coolify `host_path`, CapRover `hostPath`, Easypanel DB data, `HostConfig.Binds` | refused as in D44; offer a volume filled from a user-supplied tar, or with a confirmed read-only copy on the same host; never mount host paths |
| Docker socket mounts (Portainer agents, watchtower, Traefik, backup tools) | bind of `/var/run/docker.sock` | skip, explain; they are infrastructure, not apps |
| Host networking | `NetworkMode=host`, Dokploy `networkSwarm` | refused; offer normal networking with the detected port |
| Privileged, capabilities, devices, sysctls, GPU | inspect fields; Coolify `custom_docker_run_options`, `is_gpu_enabled` | refused (D44 rules), with a note |
| Traefik middlewares | Dokploy `domain.middlewares[]`, labels `traefik.http.middlewares.*` | translate known ones (redirect-to-https, stripprefix, basic auth, redirectregex www) and note the rest (rate limit, headers, IP allow-lists, forward auth) |
| Basic auth | Dokploy `security` (plain password), Coolify `http_basic_auth_*`, CapRover `httpAuth`, labels with bcrypt `basicauth.users` | carry over if launchroom has password protection; bcrypt hashes from labels can't be reversed, so the user sets a new password |
| Several domains per service | Coolify `fqdn` list, Dokploy domain rows, CapRover `customDomain[]` | all become domains; the primary is the first or the one with https |
| Path-based routing | Dokploy `path`/`stripPath`, Traefik `PathPrefix` | supported only if launchroom routes by path; else note |
| Wildcard domains, preview domains | `*.` hosts, Dokploy `previewWildcard` | previews map onto launchroom previews if enabled; wildcard needs DNS-01, so note it |
| Custom certificates | Dokploy `certificateType=custom`, `certificates` router | re-issue with ACME; note |
| Private registry images | Dokploy `registryId` / `username`, Coolify image names, CapRover `registeries/`, `docker inspect` image host | the user re-enters the registry token (D91); APIs strip passwords except where noted |
| Locally built images | image without a registry, compose `build:` | needs the git source; refuse otherwise |
| Swarm replicas and placement | `replicas`, `instanceCount`, placement constraints | map replicas if supported; drop placement with a note |
| Env referencing secrets managers | Dokploy `${{vault.*}}`, Kamal secrets | "needs a value" |
| Locked or redacted values | Coolify `is_shown_once`, anything we couldn't read | "needs a value"; the import can't finish that service until filled |
| Redis / KeyDB / Dragonfly data | no dumps on any platform; D55 doesn't import Redis | usually a cache, so default to "start empty"; offer a stopped-source volume copy for persistent Redis (queues with AOF) |
| ClickHouse | Coolify only | D55 doesn't import it; note, or volume copy with the source stopped and identical versions |
| DB major version newer than launchroom's | image tag | D55 already fails with a clear message; pick a matching version |
| Postgres extensions (pgvector, postgis, timescale) | image name (`pgvector/pgvector`, `postgis/postgis`, `timescale/...`) or `CREATE EXTENSION` errors | map to a launchroom flavour (D44 knows pgvector and postgis) |
| Compose with many DBs inside | compose services with DB images | the D44 translator already turns them into managed databases; data comes from their compose volumes (`<project>_<vol>`, Coolify `<uuid>_<vol>`) |
| Apps reaching each other by internal hostname | env values with another app's hostname | becomes a connection or an internal URL reference |
| Old platform's own subdomains | Dokploy `traefik.me`, Coolify sslip.io, CapRover `*.captain.<root>` | drop; launchroom gives its own |

---

## 9. Open questions for the design

1. **Firewall path for same-host URL imports:** a per-import scoped allow rule, or a read-only foreign-volume copy with the source stopped? Both need a docs/09 R-entry and dockerd-guard rules. Test the hairpin-to-public-port behaviour in dev first.
2. **Cross-project connections** for a central DB: are they supported (docs/06, docs/07)? If not, does the import create one "shared" project, or split by logical database?
3. **Side-by-side install mode** on a host where 80/443 are taken: how is the dashboard reached before cut-over, and does the installer support "Caddy off until I say so"?
4. **Credentials:** the importer reads every secret of the old platform in one go. They must be sealed immediately (envelope encryption), never logged, and the API key itself held only for the duration of the import. The UI should recommend revoking the key afterwards, and for Coolify recommend turning the API off again.
5. **Phasing:** Dokploy and Coolify first (complete APIs, the owner's own path). CapRover and Portainer second (the API covers config, but data is always volume or URL). Plain Docker needs the inspection task. Easypanel and Kamal last.
