# 17: Templates & Compose import

Decision **D44**. Two ways to start a project without describing every service by hand: **import a Compose file** you already have, or **start from a template** (a curated multi-service blueprint with generated secrets). Both end in ordinary launchroom services on the canvas: there is no "compose stack" object, no `compose` service source and nothing that keeps the file around. After the import the project is indistinguishable from one built by hand, so every other feature (environments, previews, backups, promote) applies to it.

Product rules (maintainer taste): apps, not compose projects; a guided visual flow that previews the canvas before anything is created; calm notes instead of walls of warnings; the first deploy is direct, like importing a repository.

## 1. The common target: `ProjectBlueprint`

New-project flows offer **Create without deploying** alongside immediate deployment. The input's `deploy` defaults to true; false creates intent and redirects to the canvas so variables can be configured before the first Deploy.

Every source produces the same pure Data object, `App\Data\Blueprints\ProjectBlueprint`, and one Action applies it (`App\Actions\Blueprints\ApplyBlueprint`). The Compose translator, the template compiler and project imports ([25](25-imports.md), one blueprint per imported project) all target it; nothing else creates services in bulk. `launchroom.json` ([18](18-config-as-code.md)) is applied to the intent tables through its own path.

```
ProjectBlueprint { version: 1, name, services: BlueprintService[], sharedVariables: BlueprintVariable[] }
BlueprintService {
  key            slug grammar ([a-z0-9-], ≤ 63); unique; references use it
  name, kind     app | image | database | worker | cron
  logo?          a glyph key (monochrome, design-system §3.5)
  image?         image services: a reference (tag or digest; tags are pinned at deploy, D24)
  build?         app services: {context (root directory), dockerfile?, target?, repository? (picker id), branch?,
                 builder? (auto|dockerfile|railpack|static), installCommand?, buildCommand?}
                 (a repository: its own, else the one ApplyBlueprint is given)
  database?      {engine, version}  (managed by the engine driver: credentials, volume, backups)
  parent?        workers and crons: key of their app (same image, different command)
  schedule?      crons: {cron (5 fields, macros expanded), timeZone, timeoutSeconds?, request?: {path, method, headers}} (D51, D131, D139: a request-path cron needs no start command)
  port?, public  public = gets a generated domain; private services keep only their slug
  domain?        a custom domain to add (templates' "domain" input)
  domains        more custom domains {hostname, redirectTo? (another of its domains), www (adds www.<hostname> → it)}, ≤ 20
  entrypoint?, startCommand?, releaseCommand?   argv only (never a shell string)
  healthcheck?   HealthcheckSettings (http path / tcp / none; port? when it isn't the service port, D137)
  scaling?       {replicas, cpus, memoryMb}  (managed databases: cpus and memoryMb only, D137)
  privatePorts   more ports other services reach besides `port`, ≤ 8, never routed (Compose `expose`, D137)
  firewallExceptions  templates only: {rule, path} web firewall exceptions (D137)
  capabilities   from launchroomd's allow-list only (docs/03 §8)
  volumes        mount paths (named volumes owned by this service)
  variables      {key, value, secret, previews} in launchroom's own syntax: ${{ secret(32) }}, ${{db.DATABASE_URL}};
                 previews targets the row at "All previews" (one production and one preview row per key)
  connections    {to: key, style: url | laravel | parts}  (canvas edges; inject variables, docs/06 §3.2)
  notes          what the source said and what became of it (§3.4); shown, never applied
  files          config files {path, content}: written read-only into the container before it starts (D65)
  provides       {key, value} a connection to this service injects, referencing its own variables (D65)
  origin?        imports: {source, project, ref, scope}, stored as services.imported_from (D134)
}
```

- **Validation** (`App\Support\Blueprints\BlueprintValidator`, pure): config files pass `ConfigFileRules` (launchroomd's rules, docs/03 §8, and never inside one of the service's volumes), a `jwt()` value is signed with a secret variable of the same service, provided variables only reference the service's own variables; key grammar and uniqueness, kinds vs. sources (image xor build xor database), parents are apps of the same blueprint, or for a cron an app or image service (D152; crons need a schedule, workers have none; schedules pass the cron grammar, time zones are IANA, run timeouts 60 s to 24 h), domains are valid hostnames, unique across the blueprint, only on app and image services, redirect only to another domain of the same service and get www once, an app's own repository is a picker id and its branch a valid ref, connections point at existing keys (databases and web services only), references `${{key.VAR}}` point at blueprint keys, commands are argv (≤ 256 items of ≤ 4 KiB), mount paths pass the volume rules (`AddServiceVolume`: clean, outside `/proc`, `/sys`, `/dev`, never the Docker socket), capabilities ⊆ the allow-list, databases have one replica. A blueprint that fails validation is never applied (the translator only emits valid blueprints; the test suite proves it with fuzzing, §5).
- **Applying** (`ApplyBlueprint`, one transaction): services in dependency order (databases, then apps/images, then workers, then crons) through `AddService`/`CreateService` (so slugs, generated domains, database credentials and plan previews behave exactly as when added by hand), then settings (`UpdateServiceSettings`), volumes (`AddServiceVolume`), connections (`CreateConnection`), variables (`CreateVariable`, generators evaluated once per environment, generated values typed `secret`, preview rows targeted at "All previews"), custom domains (`AddDomain`, redirect targets first, www in the same call), private image services lose their generated domain, and an imported service keeps its `origin` as `services.imported_from`. When a key is taken in an existing environment (catalog on the canvas) the service gets the next free slug and every `${{key.…}}` reference is rewritten. Positions are laid out as Public → App → Data columns.
- **Where it lands**: a new project defaults to deploying its production environment right away (`DeployEnvironment`, trigger config, "Imported from compose.yml" / "Created from the Umami template"), like a repository import; **Create without deploying** skips that first deployment. Adding from the catalog on a canvas is **staged** like every other addition (docs/06 §4): it shows as "3 new services · Deploy".

## 2. Compose import

### 2.1 Flow (`/projects/new`, "Import a Compose file")

`/projects/new` is the start screen ([08](08-dashboard-ux.md) §13): a field for any public Git URL, the team's repositories, a shelf of templates (with **All templates** to the gallery), then one quiet row "Other ways to start" with **Blank canvas** and **Compose file** (before any Git provider is connected these two are picture cards under the URL field instead). The gallery and the Compose page carry a segmented row back to it: **New project**, **Templates**, **Compose file**.

1. **Source**: paste or upload a file (`compose.yml`, `docker-compose.yml`, ≤ 256 KiB), or pick a repository and branch, from which we read `compose.yaml`, `compose.yml`, `docker-compose.yaml` or `docker-compose.yml` at the root (GitHub contents API, read-only token, like the repository inspector). Repository imports can build services (`build:` → app services rooted at the context); pasted files can't (those services are listed as needing a repository).
2. **Preview** (`POST /projects/-/compose/preview`, pure, nothing stored): a picture of the resulting canvas (Public · App · Data columns with logos and edges), then one card per service: what it becomes ("Managed PostgreSQL 17", "Image · ghcr.io/…", "Worker of web"), and its notes, each with the line number (`line 14`) and one sentence. Choices sit on the cards: databases as option cards **Managed** (recommended: credentials, backups, clean stops) / **Keep as a container**; bind mounts with a **Convert to a volume** switch. Values the file interpolates (`${POSTGRES_PASSWORD}`) without a default appear as a short "Values" list: secret-looking names are generated for you (shown as "Generated"), the rest are optional fields. Files the services reference (`env_file: .env`) can be pasted there too (repository imports read them from the branch when present).
3. **Name and deploy** (`POST /projects/compose`): the name is prefilled with the file's top-level `name:`, else the repository's name (repository imports), else the image name of the first public service without registry, owner and tag (`ghcr.io/umami-software/umami:3.4.0` → "umami"), else the first service's name (`ComposeTranslator::suggestedName`). Then the server parses and translates the file again (the preview is never trusted), applies the blueprint and deploys; lands on the canvas.

### 2.2 The allow-list parser (`App\Support\Compose`)

Pure PHP, no framework, no I/O. Never passes anything to `docker compose` (docs/09 R6).

- **YAML** (`ComposeYaml`): symfony/yaml without object, constant or custom-tag support; input ≤ 256 KiB; ≤ 64 aliases (`*name`) per file and ≤ 20 000 nodes after alias expansion (billion-laughs guard), depth ≤ 32; duplicate keys are an error; the top level must be a mapping with `services`. A line index maps every block-style key path to its line (`services.web.privileged` → 14) so notes can point at lines; flow-style values get their parent's line.
- **Interpolation** (`ComposeInterpolation`): the Compose rules (`$VAR`, `${VAR}`, `${VAR:-default}`, `${VAR-default}`, `${VAR:?message}`, `${VAR?message}`, `${VAR:+alt}`, `${VAR+alt}`, nested defaults, `$$` → `$`). Values come from the pasted `.env` (parsed with `EnvFileParser`), else the default. In `environment` values a variable becomes a **shared variable** of the project (`${{shared.NAME}}`) so every service that uses it sees the same value; unresolved secret-looking names (`*_PASSWORD`, `*_SECRET`, `*_KEY`, `*_TOKEN`, …) are generated (`${{ secret(32) }}`), others are created empty with a note. Elsewhere (image, ports, commands, volumes) interpolation substitutes the known value; an unknown or generated value there is refused for that field.
- **Commands** (`CommandLine`): lists are argv as they are. Strings are split like a POSIX shell's word splitting with quotes and backslashes **only**: no expansion, globbing, substitution or operators. A string containing shell syntax (`&&`, `||`, `|`, `;`, `>`, `<`, `` ` ``, `$(`, `$VAR` after `$$` unescaping) is refused with "Write it as a list" (a list like `["sh", "-c", "…"]` is the user's own process inside their container and is accepted as argv).
- **Durations / sizes**: Compose durations (`1m30s`, `500ms`) → whole seconds; byte sizes (`512m`, `1.5g`, `2GiB`) → MB.

### 2.3 Translation table

Top level: `services` (required), `volumes` (named volumes; `external`, `driver`, `driver_opts` refused), `configs` (inline `content` only, see the table; `file`, `environment` and `external` configs refused), `name` (project name suggestion), `x-*` (anchors; ignored silently), `version` (ignored, obsolete), `networks` (ignored: an environment is one private network where services reach each other by name), `secrets`, `include` (refused). Services with `profiles` are skipped (listed, "only started with a profile").

| Compose | launchroom | Notes |
|---|---|---|
| `image` | image service (digest-pinned through the registry mirror at deploy, D24) | any public registry (D129); a local or private host (IP address, port, `.local`, `.internal`, …) is skipped with a note; `pgvector/pgvector` and `postgis/postgis` become a managed Postgres flavour (D132) |
| `build` (string or `{context, dockerfile, target}`) | app service from the repository, root = context, builder = Dockerfile; `target` → `build.target`, the stage to build (D132, lowercased; a name that isn't a stage keeps the last stage with a note) | `..`, URLs, `dockerfile_inline`, `args` refused/ignored with a note; pasted files: needs a repository |
| same build + different `command` | worker of the first such service (one build feeds both, docs/04 §1) | the service with ports is the parent |
| well-known DB images `postgres`, `mysql`, `mariadb` (also `linuxserver/mariadb`, `yobasystems/alpine-mariadb`), `redis`, `valkey`, `mongo` (also `mongodb/mongodb-community-server`), `clickhouse/clickhouse-server` (also `yandex/…`) (also `bitnami/*`, `*-alpine` tags) | **managed database** (version from the tag, else the nearest supported; D47 added MongoDB and ClickHouse: `MONGO_INITDB_*` / `CLICKHOUSE_USER/PASSWORD` become references, `CLICKHOUSE_DB` maps to `CLICKHOUSE_DATABASE` (the managed engine uses `default`), `mongodb://` URLs gain `authSource=admin`, `clickhouse://`/`tcp://` URLs use `CLICKHOUSE_NATIVE_PORT`) | option: keep as a plain container (image service, private, volume, TCP health). MariaDB images become a **managed MariaDB** like the others (D135, before: a container by default, with managed MySQL offered); the tag picks the line (`mariadb:11.8` → 11.8, `10.11` → 11.4, `lts`/`latest` → the newest) |
| `ports` (short and long syntax) | the container port → service port, **public** with a generated domain | host ports are never published (traffic enters through the edge); only one port per service is routed, the others become private ports (D137); UDP and port ranges refused; published non-HTTP ports refused for a domain (still kept as private ports) |
| `expose` | service port, private; next to `ports`, or as a second entry: **private ports** (`deploy.privatePorts`, ≤ 8, D137) | non-HTTP ports (5432, 5672, …) too: the port gives a TCP health check and cross-server reachability (its own mesh port, [05](05-networking-ingress.md) §3), never a domain unless a domain picks it as its second port (D127) |
| `configs` (short `- name` or long `{source, target}`) | **config files** (D65): the top-level config's inline `content` (interpolated like Compose does), written read-only (0444, root) at `target` (default `/<name>`) before the service starts | `uid`, `gid`, `mode` ignored; a target inside one of the service's volumes, under `/proc`, `/sys`, `/dev` or Docker's `/etc/hosts`-like files refused; at most 32 files, 64 KiB each, 256 KiB per service; secret-shaped content refused (keep secrets in variables, the program reads them from its environment) |
| `environment` (list or map), `env_file` | variables of the service | secret-looking keys or values → `secret` (`EnvFileParser::suggestType`); values pointing at another service's host are rewritten to its slug (`db_1:5432` → `db-1:5432`) |
| `depends_on` (list or map) | connections (canvas edges) to databases and web services | conditions ignored; on a first start a service waits until the image and app services it depends on are live ([04](04-build-and-deploy.md) §8, start order) |
| credentials of a converted database | references | `POSTGRES_PASSWORD`/`MYSQL_*`/`MARIADB_*`/`--requirepass` values the consumers repeat become `${{db.PGPASSWORD}}` etc.; URLs to the database (`postgres://u:p@db:5432/x?…`) become a URL built from the managed database's parts (scheme and query kept) |
| named volume `name:/path`, anonymous `/path`, long `type: volume` | launchroom volume on that service | one owner per volume (a volume shared between services is refused for the second); `:ro` noted |
| bind mount `./data:/path`, `/host:/path`, long `type: bind` | **refused** | folders of the project (`./data`): switch "Convert to volumes" (empty volume, default on); folders of the server (`/srv/media`, `/`) and files (`./nginx.conf`, `/etc/localtime`) are refused (add a volume afterwards, or build the file into the image); the Docker socket is refused without an offer |
| `healthcheck.test` | HTTP probe when the test is `curl`/`wget` against `localhost` (path and port taken; a port other than the service's is probed there, `healthcheck.port`, D137), a TCP probe of the named port for `nc -z localhost <port>` (also `-zv`, `-w N`), else a TCP probe on the port; `disable`/`NONE` → none | launchroom probes from outside, never runs the test (argv only, no `CMD-SHELL` shell); `interval`, `timeout`, `retries`, `start_period` mapped. A private image service (no published port) on a port that isn't a usual HTTP port (80, 3000, 4000, 5000, 8000, 8008, 8080, 8081, 8088, 8888) and without a health check gets a TCP check, with a note |
| `stop_grace_period`, `stop_signal` | `deploy.stopTimeoutSeconds` (capped at 300 s, with a note), `deploy.stopSignal` (`SIGTERM`/`SIGINT`; any other signal is ignored with a note) | the stop timeout of [04](04-build-and-deploy.md) §8 |
| `command` | start command (argv; image CMD) | §2.2 tokenizer |
| `entrypoint` | entrypoint override (argv) | |
| `deploy.replicas`, `scale` | replicas (≤ 64; databases 1) | |
| `deploy.resources.limits.{cpus,memory}`, `cpus`, `mem_limit` | CPU and memory; on a managed database its size (D137, within the limits people can set) | reservations, placement, restart/update policies ignored; a managed database's `deploy.replicas` is ignored (one replica) |
| `shm_size`, `tmpfs` (`/run`, `/tmp:size=64m`) and `type: tmpfs` volumes, `user` | `deploy.shmSizeMb`, `deploy.tmpfs` (64 MB when no size is given: launchroom sizes every in-memory folder), `deploy.user` (a name or `uid[:gid]`) (D130) | an unreadable size, a folder in /proc, /sys or /dev, more than 8 folders, or a user outside the grammar is ignored with a note; the settings save checks that shared memory and folders together fit the memory limit |
| `cap_add` | capabilities within launchroomd's allow-list (`CHOWN`, `SETUID`, `SETGID`, `DAC_OVERRIDE`, `FOWNER`, `NET_BIND_SERVICE`) | anything else refused; `cap_drop` ignored (launchroom drops all) |
| `container_name`, `hostname`, `networks.*.aliases`, `links` | (none) | ignored; still recognised as host names for the rewrite above |
| `labels` | (none) | ignored; Traefik-style labels that route a service make it public, and their Host rules are listed as domains to add. Reverse proxies in the file (traefik, caddy, nginx-proxy, haproxy) get a note that the edge already does their job |
| `restart`, `logging`, `tty`, `stdin_open`, `init`, `pull_policy`, `platform`, `working_dir`, `read_only`, `ulimits`, `domainname`, `dns*`, `cpu_*`, `mem_reservation`, `memswap_limit`, `blkio_config`, `oom_score_adj`, `develop`, `annotations` | (none) | ignored with a note (launchroom always restarts, routes with its own domains, rotates logs, runs the image's working directory) |
| `privileged`, `network_mode: host`, `network_mode: service:/container:`, `pid`, `ipc`, `uts`, `userns_mode`, `cgroup`, `cgroup_parent`, `devices`, `device_cgroup_rules`, `gpus`, `sysctls`, `security_opt`, `extra_hosts`, `external_links`, `volumes_from`, `isolation`, `runtime`, `storage_opt`, `group_add`, `mac_address`, `oom_kill_disable`, `secrets`, `extends`, `post_start`, `pre_stop` | (none) | **refused** with a reason (host access, or not something launchroom runs); the service is still imported without it |

Anything not in the table is ignored with "launchroom doesn't use `<key>`". A refusal never makes launchroom run something less safe: refused fields are simply not applied, and launchroomd's policy floor (docs/03 §8) would refuse them anyway.

### 2.4 Notes

`BlueprintNote {kind, field, line, message}` with kind `translated` (✓, quiet), `ignored` (–, muted), `refused` (✕, the only red), `warning` (⚠, amber: imported but check it, e.g. an empty variable). Messages are one sentence in the product voice: "Bind mount ./data → becomes a volume at /var/lib/app." / "privileged is refused: services never get host access." The preview groups them per service, refusals first.

## 3. Templates

### 3.1 Format

One YAML file per template in `dashboard/resources/templates/<id>.yaml`, schema `launchroom.template/v1`:

```yaml
schema: launchroom.template/v1
id: umami                       # [a-z0-9-], the file name
name: Umami
tagline: Simple, privacy-friendly website analytics.
description: …                  # two sentences for the detail sheet
category: analytics             # stacks | analytics | automation | content | developer | storage | search | monitoring | data
logo: umami                     # glyph key
website: https://umami.is
license: MIT                    # the app's licence (shown)
repositories:                   # optional, ≤ 4: upstream repositories that recommend this template when pasted (D70)
  - https://github.com/umami-software/umami   # canonical: https, lowercase, no .git, no trailing slash
starter: https://github.com/laravel/laravel  # stacks only, optional: a public starter to deploy without your own repository
signIn:                         # optional: the first sign-in, shown as a callout with copy buttons (U27)
  user: admin
  password: umami               # a published default; or passwordVariable: LISTMONK_ADMIN_PASSWORD (a generated variable)
firstStep:                      # optional (D185): what to do once it runs, shown in "Site is live" after the first deploy
  title: Create your admin account   # ≤ 60 characters
  text: The first visit asks for your email and a password.   # optional, ≤ 240
  open: /setup                  # optional: a path on the app's own address (no query, no other host), or `logs`
notes:                          # optional, ≤ 6 lines on the detail sheet: requirements and limits
  - Plan for 1 GB of memory.
inputs:                         # only what matters; everything else is generated
  - {id: domain, label: Domain, type: domain, optional: true}
services:                       # the Compose subset of §2.3, translated by the same parser
  umami:
    image: ghcr.io/umami-software/umami:3.4.0@sha256:…   # digest-pinned: required
    ports: ["3000"]
    environment:
      DATABASE_URL: ${service.db.url}
      APP_SECRET: ${generate:base64:32}
    depends_on: [db]
    healthcheck: {test: ["CMD", "curl", "-f", "http://localhost:3000/api/heartbeat"]}
    x-launchroom: {name: Umami, logo: umami, domain: "${input.domain}"}
  db:
    x-launchroom: {database: {engine: postgres, version: "17"}}
configs:                        # optional: Compose configs with inline content become config files (literal, no expressions)
  init:
    content: |
      CREATE EXTENSION IF NOT EXISTS pg_trgm;
```

- `repositories` (D70): the app's own source repositories, written canonically (`PublicRepositoryUrl::canonical()`: lowercase, no `www.`, no `.git`, no trailing slash). When someone pastes one of them on New project, however it is written (`github.com/Umami-Software/umami.git/`, a browser URL with `/tree/master`), the page says "This is Umami. The Umami template sets up its database and secrets for you." with **Use the template** and **Build from source** ([19](19-git-providers.md) §4.3). Stacks list none (they build the user's code). A repository belongs to one template: the catalog lint refuses duplicates.
- `starter` (stacks only, optional): a canonical public repository URL, usually the framework's official skeleton. The sheet's Repository field then offers **Start from the <framework> starter** first; it deploys that public repository like a pasted URL (a plain git connection, [19](19-git-providers.md) §4.3), to work on the code, the user forks it and picks the fork instead (Source settings can't switch a service's repository yet). Creating a repository from the starter in the user's Git account is not done (it needs repository-creation scope on the app).
- `services` is a Compose `services` map; the template compiler (`App\Support\Templates\TemplateCompiler`) turns it into a blueprint **through the Compose translator** in strict mode, so a template is valid only if the allow-list parser accepts every line (no refusals, no ignored keys).
- `x-launchroom` per service: `firewall {exceptions: [{rules, path}]}` (§3.7, D137), `releases` (D106: an https link to the image's release notes, shown with app updates; only on services with an image), `name`, `logo`, `database {engine, version}` (a managed database; no image), `source: repository` (an app built from the repository input; `build.context` is its root directory), `parent` (worker of another service; with `schedule`, a cron of it, D152: a cron expression or macro read in UTC, or `{cron, timeZone, timeoutSeconds}`; the parent may be an image service, a bad schedule skips the service with the reason), `public` (override), `domain`, `connect {to: style}` (connection style per target; default `laravel` when the service's variables look like Laravel's `DB_*`, else `url`), `backup: pause` (volume backups freeze the service while reading its volumes, for data written in place such as a database kept as an image; kept on environment copies), `provides {KEY: value}` (what a connection to this service injects instead of `<SLUG>_URL`, values from `${self.public_url}` and `${self.env.VAR}`, ≤ 16; D65, docs/06 §3.2). Connection-injected variables that equal a template variable are stored once.
- Expressions (resolved before Compose interpolation, so they never collide with `${VAR}`):
  - `${generate:password:N}` → `${{ secret(N) }}` (alphanumeric), `${generate:hex:N}`, `${generate:base64:N}`, `${generate:base64url:N}` (N random bytes), `${generate:uuid}` → `${{ uuid() }}`, `${generate:jwt:<role>:<KEY>}` → `${{ jwt("<role>", KEY) }}` (an HS256 JWT signed with the variable KEY of the same service, D65). Generated per environment when the variable is created (docs/06 §3.1), `secret`, never shown in the preview, never logged or audited. Exception: a JWT for the role `anon` is config, because it is public by design (Supabase's anon key goes into browser bundles) and has to feed `NEXT_PUBLIC_*` variables, which can't carry secrets (docs/06 §3.3).
  - `${service.<key>.url}` (databases: `DATABASE_URL`/`REDIS_URL`/`MONGO_URL`/`CLICKHOUSE_URL`; web: `PRIVATE_URL`), `.public_url`, `.host`, `.port`, `.user`, `.password`, `.database`, `.env.<VAR>` → the matching `${{<key>.…}}` reference; `${self.public_url}`, `${self.domain}`, `${self.env.VAR}` → `${{PUBLIC_URL}}`, `${{DOMAIN}}`, `${{VAR}}`.
  - `${input.<id>}` → the guided input's value (validated by its type: `text`, `email`, `domain`; `repository` is the picker for stacks). Text inputs start with their placeholder (Celery's `config`).
- **Resources** shown on the card are summed from the services' scaling (database defaults 1 CPU / 512 MB unless the template sizes them, §3.7) plus volume count.

### 3.2 Catalog

Backends: **Supabase** (§3.5). Stacks (repository + databases, built from your code): **Next.js + Postgres**, **Laravel + MySQL + Redis** (web, queue worker, scheduler), **Django + Postgres + Celery** (web, Celery worker, Redis broker), **Rails + Postgres + Sidekiq** (web, Sidekiq, Redis). One-click apps: **Plausible** (+ managed ClickHouse + Postgres; D47, `CLICKHOUSE_DATABASE_URL: ${service.events.url}`), **Umami**, **Uptime Kuma**, **n8n**, **Ghost** (+ MySQL), **WordPress** (+ MariaDB, D135; the Apache image, `NET_BIND_SERVICE` for port 80), **Gitea** (rootless), **Listmonk** (+ Postgres; the start command creates or upgrades its schema, the admin password is generated), **versitygw** (S3-compatible storage), **Meilisearch**, **PocketBase**, **Metabase**. Forgejo is left out while its images live only on Codeberg's registry, which the mirror doesn't serve.

Curated round of 2026-12 (all deployed and checked in the dev stack):
- **Appwrite** 2.7.5 (backend, category data): an `nginxinc/nginx-unprivileged` router as the only public service (its config is an envsubst template whose hosts come from variables, so slug rewrites keep working) in front of API, console and realtime, as upstream's Traefik rules route them; one combined worker, scheduler, maintenance and interval; managed Postgres (pgvector flavour) and Redis; files in S3 on a versitygw service (`_APP_STORAGE_DEVICE=s3`, the bucket is a folder made before the gateway starts). Functions and Sites are left out: the executor and orchestrator need the Docker socket. Usage stats (ClickHouse) are off.
- **Langfuse** v4: web and worker on managed Postgres, ClickHouse and Redis, with S3 on a private versitygw; headless init creates the organization, project, keys and first account (the email is an input); connections get `LANGFUSE_HOST`/`LANGFUSE_PUBLIC_KEY`/`LANGFUSE_SECRET_KEY`. Media uploads need the storage service to have a public address.
- **Grafana** (Postgres backend), **Prometheus** (config file with a self-scrape, remote-write receiver, provides `PROMETHEUS_URL`; no sign-in, so the notes point at environment protection). Grafana doesn't provision a Prometheus data source: a file with an empty URL when Prometheus isn't there would be worse than adding it in two clicks.
- **RabbitMQ** (management UI public, AMQP private, `RABBITMQ_NODENAME=rabbit@localhost` so data survives new host names, memory told through a config file, provides `RABBITMQ_URL`), **Keycloak** (`start`, Postgres, edge proxy headers; health is `/realms/master` on the main port), **Nextcloud** (Apache image with its cron daemon in the same container, Postgres and Valkey), **Odoo** 20 (one database, initialised once by the start command, generated admin password, database manager off), **Elasticsearch** 9 with **Kibana** (Elasticsearch private, `node.store.allow_mmap=false` because `vm.max_map_count` can't be raised; Kibana's start command sets the `kibana_system` password like the official Compose setup step), **Appsmith** CE (one container with its own MongoDB and Redis on a volume, `backup: pause`) and **Anubis** (a proxy in front of a service named by an input).
- Left out: **Cal.com** (the only image is amd64-only and stopped at v6.2.0 in 2026-03; upstream became Cal.diy, "for personal, non-production use") and **EmDash** (no published image; building upstream's Dockerfile needs about 4 GB of build memory).

**GlitchTip** 7 (D183, monitoring): one service on managed Postgres 18, the small setup of upstream's Compose sample. Since 7.0 a single process serves HTTP and runs the tasks, so there is no worker (`SERVER_ROLE` is refused for anything but web). `VALKEY_URL` is set and empty, because unset means `redis://redis:6379`; Postgres then holds queue, cache and sessions. `ENABLE_USER_REGISTRATION=False` still lets the first account register and closes sign-up after it. No `EMAIL_*` variable is set: any of them, also an empty one, turns GlitchTip's email on, and launchroom's own mail settings (D175) are never copied. A connected email service brings `EMAIL_URL` and `DEFAULT_FROM_EMAIL`: GlitchTip is a Django app, so its connections default to the SMTP style ([06](06-variables-environments.md) §3.9). `LOG_LEVEL=WARNING`, because the scheduler writes three lines a second at INFO, which would fill the kept runtime logs. The Sentry SDKs' reports quote code and SQL, so the template leaves the content of `/api/*/envelope/` uninspected by the web firewall (§3.7, D190). Not covered: upstream recommends `max_locks_per_transaction=512` for busy instances, and managed databases have no such setting yet.

Logos are simple-icons glyphs (CC0 data; the marks are their owners' trademarks, used nominatively to identify the app), monochrome on the `Logo` tile. Apps without a simple-icon, or whose simple-icon is a wordmark unreadable at tile size, get a lucide glyph (versitygw: `HardDrive`, Langfuse: `Waypoints`, Anubis: `ShieldCheck`, Appsmith: `Blocks`, GlitchTip: `Bug`). Parts of a stack without a mark of their own use the generic glyphs `auth`, `api`, `realtime`, `storage` (Supabase).

### 3.3 Validation in CI

`make lint-templates` (`php artisan launchroom:templates:lint`) and a Pest test over the same code: schema and field grammar, id = file name, `repositories` canonical and unique across the catalog, known category and logo, every `image:` digest-pinned (`@sha256:` + 64 hex) and from a mirrored registry, inputs used and declared, expressions well-formed and pointing at existing services, the Compose translation without a refusal or ignored key, and the resulting blueprint valid. Digests are bumped deliberately (like the database engine pins). A bumped pin reaches running installs too: it is an update candidate for every service that runs the same image repository in the same tag channel ("Tested in launchroom’s Listmonk template", [04](04-build-and-deploy.md) §14.1, D106), also when the registry can't be asked. `releases` must be an https URL.

### 3.4 Database sizes, health ports and private ports (D137)

- A managed database takes `deploy.resources.limits` (`cpus`, `memory`), `cpus` or `mem_limit`; `ApplyBlueprint` sets them through `UpdateServiceSettings` (scaling only, one replica), so the limits are the ones people can set (16 MB to 1 TB, 0.05 to 1024 CPUs). Langfuse's ClickHouse: 2 CPUs / 4 GB (Langfuse asks for 2 CPUs / 8 GB in production; the note says how to raise it). Plausible's ClickHouse: 1 GB. The other templates' Postgres, MySQL, MariaDB, Redis and Valkey stay at the 512 MB default, which fits their small apps.
- A health check on a management port (Keycloak's 9000 `/health/ready`, Anubis' metrics port 9090 `/healthz`) is written as the Compose test against that port. It renders as `HealthSpec.port` for servers with `probePort`; others check that the service port accepts connections.
- `expose` next to `ports` declares private ports (RabbitMQ's AMQP 5672 next to the management UI on 15672). Other services of the environment reach them as `<slug>:<port>`, also from other servers.

### 3.5 Supabase (D65)

`resources/templates/supabase.yaml` follows Supabase's official `docker/docker-compose.yml` with its Kong gateway (`docker-compose.kong.yml`) at self-hosted release 0.8.3 (supabase/supabase@bc27d26, 2026-10-16), every image digest-pinned and multi-arch (amd64, arm64).

| Service (slug) | Image | Role |
|---|---|---|
| Supabase (`supabase`) | `kong/kong:3.9.3` | the only public service: API gateway, routes from the official `volumes/api/kong.yml` (legacy API keys) passed as `KONG_DECLARATIVE_CONFIG_STRING` with references to the keys; Studio is its basic-auth catch-all route |
| Studio | `supabase/studio` | private, reached only through the gateway's basic auth (`DASHBOARD_USERNAME`/`DASHBOARD_PASSWORD`) |
| Auth | `supabase/gotrue` | private; sign-ups confirmed right away until SMTP is configured |
| REST API | `postgrest/postgrest` | private |
| Realtime | `supabase/realtime` | private; `SELF_HOST_TENANT_NAME` is its own slug, the host name the gateway calls it by |
| Storage | `supabase/storage-api` | private, file backend on its own volume |
| Postgres Meta | `supabase/postgres-meta` | private |
| Postgres | `supabase/postgres` | an **image service** with volumes (`/var/lib/postgresql/data`, `/etc/postgresql-custom`) and the official init SQL (`roles.sql`, `jwt.sql`, `realtime.sql`, `webhooks.sql`) as config files; not a managed database (Supabase's own image, roles and extensions) |

- **Keys:** `JWT_SECRET` (48 characters), `ANON_KEY` and `SERVICE_ROLE_KEY` are variables of the gateway; the keys are `jwt()` generators signed with `JWT_SECRET` (docs/06 §3.1), so every environment has its own secret and keys. The other services reference them (`${{supabase.JWT_SECRET}}`).
- **Connecting an app:** the gateway provides `NEXT_PUBLIC_SUPABASE_URL` (`${{PUBLIC_URL}}`), `NEXT_PUBLIC_SUPABASE_ANON_KEY` and `SUPABASE_SERVICE_ROLE_KEY` (docs/06 §3.2).
- **Left out:** analytics (Logflare) and Vector, because Vector reads the Docker socket, which launchroom never gives a service; Studio's logs views are off (`ENABLED_FEATURES_LOGS_ALL=false`). imgproxy, because it reads originals from storage's volume and a volume belongs to one service; image transformations are off. Edge Functions (code is deployed into a volume, no launchroom path for that yet) and Supavisor (apps on the environment's network reach Postgres directly).
- **Backups:** the database is backed up as volumes (docs/14 §9.12); point-in-time recovery needs a managed Postgres and isn't available. Template notes say both.
- **Resources:** limits add up to about 3.3 GB of memory; the template's notes say 3 to 4 GB.
- **Imports:** a Supabase Cloud project becomes this template with its database restored into `db` after the first deploy, its JWT secret and legacy keys kept when readable, and Auth's and the Data API's settings (docs/25 §2.4). Service keys (`kong`, `auth`, `rest`, `db`) are the import's contract with this file: renaming them needs the reader changed too.

### 3.6 Your own templates (D136)

A team adds templates in the format of §3.1 by upload, paste or an https URL; they join the gallery and the canvas catalog after launchroom's under **Your templates** with "Added by your team" on the card.

- **Format additions** (D137): firewall exceptions (§3.7), health check ports, private ports and database sizes (§3.4) work in team templates exactly as in built-ins.
- **Checks** (`App\Support\Templates\TeamTemplateCheck`, pure): the parser limits of §2.2 (≤ 128 KiB per file here), `TemplateCompiler::parse`, then `TemplateCompiler::lint($template, $engines, curated: false)`: everything §3.3 checks except the curated image rule, so every service line has to translate without a refusal, an ignored key or a warning. A custom template's images are any public image reference; one without a digest gets a warning note (not blocking), and the sheet lists every image before anything is created. The id is a slug and never a built-in id; a file with an id the team already has replaces that template. `repositories` is accepted and ignored (only built-ins recommend themselves, D70). Problems are `BlueprintNote`s with the line (`refused` blocks, `warning`/`ignored` advise), shown with the note list of §2.4.
- **Storage** (`team_templates`, docs/07): the file as added, its SHA-256, source and URL, `fetched_at`; ≤ 50 per team. `TemplateCatalog::teamSummaries()` compiles each stored file again on every read; a file that no longer passes is a card with its problems ("Doesn't pass launchroom's checks") that can be removed or replaced but not used. Built-in pins (D106 update candidates) come from built-ins only.
- **URLs** (`App\Services\Templates\TemplateFetcher`): `SafeHttpClient` only (docs/09 R5), https, 10 s, 128 KiB, redirects only within the same host (another host is named in the error), HTML refused; `github.com/<o>/<r>/blob/<ref>/<path>` is read from `raw.githubusercontent.com`. **Check for updates** (`CheckTeamTemplateForUpdate`) fetches again; unchanged moves `fetched_at`, changed returns the strict check of the new file and `TemplateDiff` (details, inputs, services added and removed, images, variables, other settings) plus its SHA-256. **Update template** (`UpdateTeamTemplate`) fetches again and applies only that exact SHA-256 with the same id. Nothing is ever applied by itself.
- **Routes** (`routes/templates.php`): `POST projects/-/team-templates/check` (live check, JSON, nothing stored), `POST projects/-/team-templates` (save), `POST …/{teamTemplate}/check-update`, `PUT …/{teamTemplate}` (`sha256`), `DELETE …/{teamTemplate}`; using one: `POST projects/team-templates/{teamTemplate}` and `POST p/{project}/{environment}/catalog/team/{teamTemplate}` (staged). Owners and admins manage (`TeamTemplatePolicy`, `ManageServers`), project creators use; a template of another team is a 404.
- **Format for editors**: `dashboard/resources/schema/launchroom.template.v1.json`, copied to the site by `site/scripts/sync-public.mjs` (`/schema/launchroom.template.v1.json`); a test validates every built-in template against it and keeps its categories and input types equal to the compiler's. User docs: site page *Write your own template*.
- **API**: templates have no public API endpoints yet; when they get them, listing uses `read` and managing is owner/admin only.

### 3.7 Firewall exceptions (D137)

```yaml
    nextcloud:
        x-launchroom:
            firewall:
                exceptions:
                    - rules: [911100, 921150]   # WebDAV methods and text/plain uploads
                      path: /remote.php/
```

- Each rule under the path becomes one firewall exception of the service instance ([22](22-security-center.md) §6.4), created by `AddWafExclusions` when the template is applied (audited `waf.exclusion_added` with `origin: template`, counted against the 50 per service), stored with `origin = template` and listed in Settings → Web firewall as "from the template". A new environment or preview copied from an instance keeps them (`ServiceProvisioner`); exceptions people added stay with their environment.
- `App\Support\Security\FirewallExceptionRules` decides what a template may turn off: detection rules of the pinned CRS known by name (911000–944999), a path prefix below `/` (rule 930130 alone may also have `/`, the whole service: a code host such as Gitea shows files named `package.json` or `.gitignore` under every repository's path, D188) in the firewall's path grammar without `//`, `.` or `..` segments, no request part (`target`), 1 to 8 rules per entry, at most 16 exceptions per service, app and image services only. Anything else is a refused note with its line, so the file fails the strict check.
- **Visible before anything is created**: the template sheet's **Web firewall** section (and the live check of **Add your own template**) says "This template turns off 2 firewall rules under /remote.php/ on Nextcloud." with each rule's message, and for a team's template that launchroom didn't review it. **Check for updates** lists firewall changes on their own line ("Firewall exceptions of nextcloud").
- **Team templates need no extra confirmation**: using a template requires `projects.manage`, which also adds exceptions by hand; owners and admins added the file after the check showed its exceptions; an update applies only the SHA-256 whose diff was shown; the exceptions are narrow, audited and removable.
- **The content of one address** (D190): `- {body: true, path: /api/*/envelope/}` leaves the content of `POST` requests to exactly that address uninspected, for apps that receive code or queries as content. `*` stands for one part between slashes and can't be the first, so an entry never covers a whole service. The sheet says "The firewall doesn’t inspect what is sent to /api/*/envelope/ on GlitchTip." An entry has either `rules` or `body`.
- Verified on Nextcloud in Block mode: PROPFIND, MKCOL, MOVE and PUT with `application/octet-stream` or text pass; PROPFIND outside `/remote.php/` is still refused. Since D138 binary uploads are raw bodies, so the template needs only 911100 (WebDAV methods) and 921150 (a `text/plain` file's line breaks read as form field names); verified 2026-12-06 with a PNG, a PDF and a ZIP uploaded by `PUT` with their type and without one (201, same bytes back). Still refused, and said in the template's notes: a text file whose content looks like code, and types outside CRS's list such as `text/markdown` or `text/csv` (the browser uploader sends the file's own type for files below the chunk size).

## 4. UI

- **On New project** (`/projects/new`): six templates as tiles (a recessed stage with the template's mark joined by hairlines to the services it brings, then name, category and one line), opening the same sheet in place; a pasted upstream repository recommends its template (§3.1 `repositories`).
- **Template gallery** (`/projects/new/templates`, `Page size="wide"`): search, category pills, a 3/2/1 grid of app cards (44 px logo tile, name, one-line tagline, footer "2 services using up to 1 GB", and "Needs more memory than your biggest server" with an amber ⚠ when the template's limits add up to more than the team's biggest app server has). The page has no sub-tabs; the breadcrumbs lead back to New project, which shows every way to start. Opening one shows a `SidePanel` (lg): logo, name, tagline; **Services** (the blueprint picture: Public · App · Data columns of logo tiles joined by quiet curves, one line per service); **First sign-in** (a callout with the template's `signIn`: user and default password with copy buttons and "Change the password after the first sign-in", or the variable that holds the generated password); **Resources** (CPU, memory, volumes as a facts strip, "The most all 5 services together can use", a **Per service** disclosure, then where it goes: "Fits on fra-1 (2.1 GB free)", "Starts on fra-1" with the start need and the limit when only the start need fits, or an amber callout "Not enough free memory on fra-1"; from `App\Queries\TemplateRoom`, the online app server with the most free memory as the scheduler measures it, D72); **Configuration** (project name prefilled, the template's few inputs, repository picker for stacks; a stack with a starter opens with the starter chosen, so it deploys as it opens, and **Use my own** switches to the picker; the starter is added like a pasted URL only when you create); the action row (**Create without deploying** / **Deploy**) sticks to the bottom of the sheet, with the reason beside it while it's disabled ("Pick a repository first.") and the source on the left ("Built from the Laravel starter"). While a stack has no repository yet, its app nodes in **Services** are dashed and say "Needs a repository".
- **Your templates** (D136): under launchroom's cards a `type-heading` "Your templates" with the team's cards ("Added by your team" with a people glyph instead of the category) and a dashed **Add your own template** tile last; before the team has one, a single dashed row with the same action (owners and admins only). **Add your own template** is a `SidePanel` (lg): segmented Upload / Paste / From URL, the live check ("Services": name, services and resources, the blueprint picture, "Images it runs", advice notes), problems as one card "N problems to fix" with the note list, and a sticky **Add to your templates** (or **Replace <name>**) with its reason beside it while disabled. A team template's sheet adds one row under the description: where it came from (file name as a link, "Read 2 hours ago") with **Check for updates** and **Remove** (confirm popover); a found update shows its changes (+ added, − removed, ↻ changed, before → after in mono) with **Update template** / **Keep this version**. Design gallery: `/dev/design#custom-templates`.
- **Add from catalog** on the canvas: a "From the catalog" tile in the add sheet opens the same grid inside the sheet; picking one shows its detail with the inputs and **Add to canvas** (staged).
- **Compose import** (`/projects/new/compose`): §2.1. **Try an example** is an outline button beside Upload while the field is empty; the .env card is titled "Settings your file asks for" and lists the names the file reads once it is pasted; the open values are "Settings to fill in"; a disabled Create says why beside it. The service cards follow "objects are cards": logo, name, what it becomes, then the notes as icon rows with the line number in `mono-small`.

## 5. Tests

- Parser corpus: `tests/Fixtures/compose/*.yml` (our own realistic files: WordPress + MariaDB, a Node API with Postgres and Redis, Django + Celery, a Traefik-labelled stack, a media server with devices and host networking, a monitoring stack with bind mounts and the Docker socket, anchors and extension fields, interpolation with `.env`) with expected blueprints/notes.
- Translation units per row of §2.3, refusal reasons with line numbers, the tokenizer and interpolation edge cases.
- Fuzz/property tests: random mutations of the corpus and random YAML trees never crash (only `ComposeRejected`), every translation passes `BlueprintValidator`, and refused fields never reach a blueprint (no host paths, no extra capabilities, no `privileged`).
- Feature tests: preview and import endpoints (authorization, team scoping, throttles), template creation and catalog additions, generated secrets never in responses, logs or audit entries.
- `make lint-templates` over the shipped catalog.

## 6. Decisions

- **D137** (2026-12-06): templates bring firewall exceptions (§3.7), health checks on another port, private ports (`expose`) and managed database sizes (§3.4); the blueprint gains `privatePorts`, `firewallExceptions`, a health check port and database scaling.
- **D136** (2026-12-05): teams add their own templates in the built-in format by upload, paste or URL, checked by the same strict compiler (§3.6); built-ins stay reviewed files.
- **D135** (2026-12-05): MariaDB is a managed engine; Compose `mariadb` images (official, bitnami, linuxserver, yobasystems) become a managed MariaDB of the tag's line instead of a container with managed MySQL offered (§2.3).
- **D134** (2026-12-05): project imports apply one blueprint per imported project; the blueprint gains cron services with a schedule, several domains per service, a repository per app, preview-targeted variables, a release command and the service's origin ([25](25-imports.md)).

- **D185** (2026-12-28): `firstStep`. Set for built-in templates only where the app's own docs name the step: PocketBase (the installer link in the logs), Ghost, n8n, Metabase, WordPress, Plausible, Appsmith, Uptime Kuma, Umami. It is read from the template when the card shows (`TemplateCatalog::firstStep`, also for a team's template), not stored with the project.
- **D106** (2026-11-20): templates link their release notes (`x-launchroom.releases`) and their pins count as update candidates for services running the same image ([04](04-build-and-deploy.md) §14).
- **D65** (2026-10-25): Supabase as a template. Config files on services (`DeploySettings.files`, Compose `configs` with inline content, `WorkloadSpec.files`), `jwt()` generators signed with another variable, and provided connection variables. See the decision log.
- **D44** (2026-10-19): Compose files and templates both translate into one `ProjectBlueprint` applied by one Action; there is no compose source or stack object. The parser is an allow-list (§2.3): everything else is refused or ignored with a line-numbered note, never passed through. Templates are versioned YAML files in-repo whose services are a strict Compose subset validated by the same parser; generated secrets are launchroom generator expressions evaluated per environment. `DeploySettings` has `entrypoint` and `capabilities` (allow-list only) so translated services keep their entrypoint and the few capabilities common images need. Rejected: passing a validated file to `docker compose` on the server (a second orchestrator and a shell-adjacent surface), storing templates in the database (no review, no CI validation), a compose service source (would split every feature into two paths).
