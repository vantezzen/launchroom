# Import sources (dev only)

Real Dokploy, Coolify, CapRover and Portainer instances for the importer (docs/notes/2026-12-imports/05-proposal.md):
each runs in its own privileged dind container, an "old VPS" with its own Docker, on the dev
stack's network. The seeds create realistic projects through each platform's API, put known test
data into the databases, and record the API fixtures in `dashboard/tests/Fixtures/imports/`.

| | Dokploy | Coolify |
|---|---|---|
| Version | v0.31.8 | 4.7.10 |
| Container | `launchroom-dev-src-dokploy` | `launchroom-dev-src-coolify` |
| Panel | http://127.0.0.1:3010 (`LR_DEV_SRC_DOKPLOY_PORT`) | http://127.0.0.1:8010 (`LR_DEV_SRC_COOLIFY_PORT`) |
| Login | `owner@shop.example` / `Dev-owner-pass-1` | `owner@acme.example` / `Dev-owner-pass-1!` |
| From the dev network | `http://launchroom-dev-src-dokploy:3000` | `http://launchroom-dev-src-coolify:8000` |
| Memory after seeding | about 1 GB | about 0.75 GB |

| | CapRover | Portainer |
|---|---|---|
| Version | 1.16.2 | CE 2.45.4 |
| Container | `launchroom-dev-src-caprover` | `launchroom-dev-src-portainer` |
| Panel | http://127.0.0.1:3011 (`LR_DEV_SRC_CAPROVER_PORT`) | http://127.0.0.1:9010 (`LR_DEV_SRC_PORTAINER_PORT`) |
| Login | password `Dev-captain-pass-1` | `admin` / `Dev-portainer-pass-1` |
| From the dev network | `http://launchroom-dev-src-caprover:3000` | `http://launchroom-dev-src-portainer:9000` |
| Memory after seeding | about 0.4 GB | about 0.15 GB |

CapRover and Portainer aren't in the default `SRC` (start them by name: `make up-import-sources SRC=caprover`,
then `make seed-import-sources SRC=caprover`; the same for `portainer`). Mind the machine's memory and start one at a time.

None of this is part of `make up`: start a source only for the e2e work that needs it and **stop it
afterwards** (`make down-dev-extras` stops every source, the replay server and the Supabase database
but keeps their state; `make dev-clean` also deletes the import runs, sources and projects the e2e
created in the dev dashboard). Each host is capped at `LR_DEV_SRC_CPUS` (2) and `LR_DEV_SRC_MEM` (3g).

## Commands

```sh
make up                                   # the dev stack first (network, git-fixtures, versitygw)
make up-backups                           # optional: versitygw, the S3 target of both seeds' backups
make up-import-sources                    # install both, one after the other (SRC=dokploy|coolify for one)
make seed-import-sources                  # seed through the APIs, then record the fixtures
make down-dev-extras                     # stop every source (state kept), e.g. when the e2e is done
make down-import-sources                  # remove the containers and their volumes (SRC=… for one)
make lint-import-sources                  # shellcheck the scripts
```

`seed-import-sources` seeds once per install: a second run only re-records the fixtures. For a
fresh seed, run `down-import-sources` and `up-import-sources` again. The API tokens the seeds
create and the generated names are in `dev/import-sources/.state/{dokploy,coolify}.env`
(git-ignored): `DOKPLOY_URL`, `DOKPLOY_API_KEY` (owner key), `COOLIFY_URL`, `COOLIFY_API_TOKEN`
(abilities `read`, `read:sensitive`, what the importer asks users for), plus the seeded hostnames.

## How the platforms are installed

Both follow their official installers, step by step, without downloading anything at install time
except the pinned images:

- **Dokploy** (`dokploy/install.sh`): the steps of https://dokploy.com/install.sh: `docker swarm
  init`, the `dokploy-network` overlay, Docker secrets, the `dokploy-postgres` and `dokploy` Swarm
  services and the `dokploy-traefik` container. Swarm works in dind.
- **Coolify** (`coolify/install.sh`): the steps of https://cdn.coollabs.io/coolify/install.sh and
  `upgrade.sh`: the `/data/coolify` layout, the compose files and `.env.production` from its CDN
  (vendored in `coolify/`, unchanged), generated secrets, the `coolify` network and `docker compose
  up`. `AUTOUPDATE=false`. Coolify manages even its own host over SSH (`host.docker.internal`,
  root, key only), so the container runs an sshd bound to the nested Docker bridge only.

Every image is pinned by digest in `deploy/pins.env` (`LR_SRC_*`). The install scripts pull the
pins and tag them with the tags the platforms reference (`traefik:v3.8`, `coollabsio/sentinel:1.1.5`,
`postgres:17-alpine`, ...); the seeds configure those tags, as users do. Dokploy's own services run
the pinned images. Coolify pulls every image by tag before it starts it, so a tag that moved
upstream (`postgres:17-alpine`, `traefik:v3.8`) can replace the preloaded pin in Coolify's VPS.
The nested dockerd pulls Docker Hub images through `mirror.gcr.io` first, and the preload falls
back to it (or to ghcr.io for Coolify's images) for the same digest when Docker Hub refuses. To move to a new version,
change the pins (and, for Coolify, re-vendor the three files from its CDN), then `down` and `up`.

Dev-only details:

- Nested containers cannot resolve dev-network names (the dev network's resolver, 127.0.0.11, lives
  in the dind container's namespace; nested containers fall back to public DNS). Dokploy's service
  gets `versitygw` and `git-fixtures` as host entries; Coolify's S3 endpoint is versitygw's
  address, allowed in Coolify's "allowed internal targets" setting.
- Coolify has no API to turn its API on or to create the first token. The seed does both through
  Coolify's own models (`php artisan tinker`), the equivalent of the two settings clicks; everything
  else goes through the API.
- Dokploy keys created through the API get better-auth's default rate limit (10 requests a day)
  unless `rateLimitEnabled: false` is passed, which is what Dokploy's UI sends.

CapRover and Portainer (dev details):

- **CapRover** (`caprover/install.sh`) runs its documented one-line installer (`docker run … caprover/caprover`)
  against the nested Docker, with `MAIN_NODE_IP_ADDRESS` (no public IP lookup), `BY_PASS_PROXY_CHECK` and
  `skipVerifyingDomains` in `/captain/data/config-override.json` (the custom domains don't resolve to this dev
  VPS): all documented overrides. Its nginx, certbot and placeholder images are pinned like the rest. CapRover
  has no API keys: the seed signs in with the default `captain42`, changes the password and uses the session;
  `.state/caprover.env` holds `CAPROVER_URL` and `CAPROVER_PASSWORD`.
- **Portainer** (`portainer/install.sh`) runs the documented standalone install (`portainer_data` volume,
  the nested Docker socket). Its first-run setup needs the token Portainer prints at startup
  (`X-Setup-Token`) and refuses the setup 5 minutes after the first start: `docker exec
  launchroom-dev-src-portainer docker restart portainer` then. The seed creates the admin, the local
  environment and an access token (`.state/portainer.env`: `PORTAINER_URL`, `PORTAINER_API_KEY`).

## Seeded topology

### Dokploy (organization "My Organization", server: the Dokploy host itself)

Hostnames are Dokploy's `appName`: the prefix below plus a random 6-character suffix (the real names
are in `.state/dokploy.env`).

- **shop** (project variables `SUPPORT_EMAIL`, `STORE_CURRENCY`)
  - `shop-db`: Postgres 17, database `shop`, user `shop` / `Shop-pg-dev-2f7c9a41`, external port
    **5433**. Also holds the database `blog` (role `blog` / `Blog-pg-dev-91d3e5c0`). Daily backup
    to the S3 destination `dev-s3` (versitygw, bucket `dokploy-backups`), one manual backup run.
  - `shop-cache`: Redis 7, password `Shop-redis-dev-5b8e1d07`, keys `cart:1` to `cart:10`. No
    external port.
  - `shop-web`: git source `http://git-fixtures:8080/node-hello.git` (main), nixpacks, not deployed.
    `DATABASE_URL` and `REDIS_URL` by internal hostname, `SUPPORT_EMAIL=${{project.SUPPORT_EMAIL}}`,
    a build arg. Domains `shop.example.com` and `www.shop.example.com` (port 3000, Let's Encrypt),
    the to-non-www redirect preset.
  - `shop-worker`: image `traefik/whoami`, deployed. `DB_HOST`/`DB_PORT`/`DB_USER`/`DB_PASSWORD`/
    `DB_NAME` (the sibling-keys form), a volume mount `shop-uploads` at `/app/uploads`, a file mount
    `/etc/shop/worker.json`, the schedule `nightly-cleanup` (`0 3 * * *`, Europe/Berlin).
- **blog**
  - `blog-web`: image, deployed, `DATABASE_URL=postgresql://blog:…@<shop-db host>:5432/blog?sslmode=disable`
    (the same Postgres server as shop, another database and role). Domain `blog.example.com`.
- **tools**
  - `tools-stack`: raw compose (`dokploy/tools-compose.yml`): `app` and its own Postgres `db`
    (user `tools`, `${TOOLS_DB_PASSWORD}` from the compose env), volume `tools-db-data`. Domain
    `status.example.com` on service `app`. No published port.
- **legacy**: `crm-mysql` (MySQL 8.4), `wiki-mariadb` (MariaDB 11.4), `events-mongo` (Mongo 7.0),
  created but never deployed (every engine's API shape, nothing running).

### Coolify (team "Root Team", server `localhost`)

Hostnames of standalone databases are their uuids (in `.state/coolify.env`).

- **acme**, environment **production** (project shared variable `SUPPORT_EMAIL`)
  - `acme-db`: standalone Postgres 17, database `acme`, user `acme` / `Acme-pg-dev-4d1e8b72`,
    public port **5434**. Daily backup to the S3 storage `dev-s3` (versitygw, bucket
    `coolify-backups`), one run right away.
  - `acme-web`: image `traefik/whoami`, deployed. Domains `https://acme.example.com` and
    `https://www.acme.example.com`. Variables `DATABASE_URL` (by uuid), `SECRET_KEY`,
    `SUPPORT_EMAIL={{project.SUPPORT_EMAIL}}`, `APP_ENV`, and the locked `STRIPE_SECRET_KEY`
    (`is_shown_once`, the API never returns its value). Scheduled task `weekly-digest`
    (`0 8 * * 1`).
  - `analytics`: compose service (`coolify/analytics-compose.yml`): `analytics` and its own
    `postgres` (user `analytics`, `SERVICE_PASSWORD_POSTGRES` fixed to `Analytics-pg-dev-0e5d9a3b`),
    `SERVICE_FQDN_ANALYTICS_80`. No public port.
- **acme**, environment **staging**
  - `acme-db-staging`: standalone Postgres 17, database `acme_staging`, `Acme-stg-pg-dev-7a3f0c55`,
    not public.
  - `acme-web-staging`: image, not deployed, domain `https://staging.acme.example.com`.

### CapRover (root domain `caprover.example.test`)

- **notes** (a CapRover project)
  - `notes-db`: the one-click Postgres, an ordinary app running `postgres:17-alpine` with `POSTGRES_USER=notes`,
    `POSTGRES_PASSWORD=Notes-pg-dev-3a9c7e15`, `POSTGRES_DB=notes`, a volume, port 5432 mapped to the server's
    **5435**.
  - `notes-cache`: the one-click Redis, no port mapping.
  - `notes-web`: image `traefik/whoami`, `DATABASE_URL` by the pre-1.15 name `srv-captain--notes-db`,
    `REDIS_URL`, `SESSION_SECRET`; custom domains `notes.example.com` and `www.notes.example.com`; the volume
    `notes-uploads` and the host path `/srv/notes-media`.
  - `notes-worker`: deployed from git (`http://git-fixtures:8080/node-hello.git`, main; the push webhook's user
    and password are the fake `launchroom-dev`/`launchroom-dev-secret`), not exposed as a web app, 2 instances,
    never built.

### Portainer (environment `local`)

- Stack **inventory** (`portainer/inventory-compose.yml`): `api` (whoami, a Traefik `Host(inventory.example.com)`
  label) and its own Postgres `db` (user `inventory`, `${DB_PASSWORD}` from the stack's environment, with
  `API_KEY`). No published port.
- Standalone containers on the user network **ledger**: `ledger-db` (Postgres 17, user `ledger` /
  `Ledger-pg-dev-1c7e4a36`, published on **5436**) and `ledger-api` (whoami, `DATABASE_URL` by the container
  name, Traefik labels for `ledger.example.com` and `www.ledger.example.com`, a bind mount `/srv/ledger/config`).

### Test data (`data/*.sql`)

| Database | Tables (rows) |
|---|---|
| Dokploy `shop-db` / `shop` | `customers` (25), `products` (40), `orders` (120) |
| Dokploy `shop-db` / `blog` | `posts` (12), `comments` (48) |
| Dokploy `tools-stack` `db` / `tools` | `checks` (6), `events` (30) |
| Coolify `acme-db` / `acme` | `accounts` (15), `invoices` (60), `invoice_lines` (180) |
| Coolify `acme-db-staging` / `acme_staging` | same as `acme` |
| Coolify `analytics` `postgres` / `analytics` | `pageviews` (200) |
| CapRover `notes-db` / `notes` | `notebooks` (6), `notes` (30), `tags` (8) |
| Portainer stack `inventory` `db` / `inventory` | `warehouses` (4), `items` (50) |
| Portainer `ledger-db` / `ledger` | `accounts` (10), `entries` (80) |

All passwords and names are in `topology.sh`. They are fake, dev-only values: never reuse them.

## Reaching the databases from a fake server (URL import)

The published ports are reachable from the fake servers, by address:

```sh
docker inspect -f '{{(index .NetworkSettings.Networks "launchroom-dev_default").IPAddress}}' launchroom-dev-src-dokploy
# postgresql://shop:Shop-pg-dev-2f7c9a41@<that address>:5433/shop   (and …/blog with the blog role)
# postgresql://acme:Acme-pg-dev-4d1e8b72@<launchroom-dev-src-coolify address>:5434/acme
```

- The names `launchroom-dev-src-*` resolve in the fake servers' own namespace (where launchroomd
  runs) but **not** inside their nested containers (an import throwaway), for the DNS reason above.
  Use the address. It changes only when the container is recreated.
- The dev network is a private range (`192.168.x.0/24` here), which launchroom's firewall drops for
  workloads (docs/05 §1). A URL import from a fake server needs that subnet in
  `LR_DEV_FIREWALL_ALLOW_PRIVATE` in `dev/.env`, then the fake server recreated.

## Hosted platforms: the replay server

Heroku, Vercel, Netlify, Render and Fly.io have no dev install. `make up-import-replay` starts
`launchroom-dev-src-replay` (Python stdlib, `replay/server.py`) and `launchroom-dev-src-replay-db`
(Postgres 17 with a self-signed certificate, any password logs in), both labelled
`launchroom.dev=true` on the dev network:

- The replay server answers `GET /<kind>/<path>` from the reader fixtures
  (`dashboard/tests/Fixtures/imports/<kind>/manifest.json`, read-only), matching method, path and
  query like the contract tests. Any bearer token works; `wrong-token` answers 401.
- Database hosts in the answers are rewritten to the replay database's address
  (`replay/rewrites.json`), so copies really run; `replay/seed.sh` creates the databases the
  fixtures name, owned by their roles, with the test data of `data/*.sql`. Heroku's Private Space
  database stays unreachable on purpose; its dump is served at
  `http://<replay address>:8080/files/heroku-private.dump` (printed by the make target) to paste
  as the `pg:backups:url` link.
- The dev dashboard reads the four platforms there through `LAUNCHROOM_IMPORT_DEV_REPLAY_URL`
  (`dev/compose.yml`, honoured only with `APP_ENV=local`). Set `LR_DEV_IMPORT_REPLAY_URL=` (empty) in
  `dev/.env` to read real accounts instead.
- `dev/fixtures/vercel-storefront` is the Vercel storefront's code (Next.js in `apps/web`,
  `/api/cron/<name>` checks `CRON_SECRET`); add it as a git server (private network) and pick it
  for `pick_repository`.

`make down-import-replay` removes both containers and their volumes.

### Supabase

Supabase answers from `dashboard/tests/Fixtures/imports/supabase/` like the others (the replay server also
answers POSTs by method and path: the read-only SQL and the temporary login role). The project's database is
a separate container, `make up-import-supabase` (after `make up-import-replay`; `make down-import-supabase`
removes it): `launchroom-dev-src-supabase-db`, the Supabase template's own Postgres image
(`LR_SRC_SUPABASE_POSTGRES_IMAGE`) with TLS, seeded by `supabase/seed.sh` with `data/supabase-platform.sql`
(the `auth` and `storage` schemas GoTrue and storage-api create), `data/supabase.sql` (a project: RLS tables,
a trigger on `auth.users`, two users `ada@example.com` and `alan@example.com` with the password
`Dev-supa-pass-1`, a bucket and a Storage policy) and the fixtures' login role
`cli_login_postgres.qwkzrtbnvxlmhpjdfgsa` (a member of `supabase_read_only_user`, like a read-only login).
The replay server sends the session pooler's host there (`{supabase}` in `replay/rewrites.json`, looked up
again until the container runs). Connect a Supabase source in the dev dashboard with any token; the
project `acme-backend` keeps its fixture keys, so the anon key in `api-keys.json` works against the
imported gateway.
