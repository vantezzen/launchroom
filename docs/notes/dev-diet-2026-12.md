# Dev diet (2026-12-07)

The dev setup and test suite had grown until one dind fake server ran at its 2-CPU cap with ~5 GiB of memory, and six import-source platforms were left running. This hand-off covers the measurements, the cleanup and the changes that keep it lean by default. Nothing in git was touched, and Docker/OrbStack was never restarted. Only `launchroom-dev*` objects were removed. The dev DB got no `migrate:fresh`, only launchroom's own delete paths.

## Before and after

| | Before | After |
|---|---|---|
| Idle CPU, core stack without server-1 (30 s `docker stats`, % of one core) | 22.7 % | 11.9 % (server-1 adds 11–14 %, total 23.3 %) |
| server-1 (the dind fake server) | 204 % CPU (pinned at its 2-CPU cap), 4.94 GiB, 96 running workloads, 101 containers | 11.4 % CPU, 560 MiB, 12 workloads + 4 system containers |
| scheduler | 11.2 % (30 s window) | 5.9 % over 3 min (production pace with the OPcache file cache alone: 8.9 % over 3 min) |
| git-fixtures idle | 2.5 % | 0.2 % over 3 min (its healthcheck no longer rescans every fixture) |
| Memory caps | none, except server-1 CPU and the import-source CPU caps | every long-running dev container (table in docs/11 §6) |
| Horizon workers at idle (local) | 6 `horizon:work` processes (max 6) | 3 (max 5) |
| Postgres databases | 521 (514 `launchroom_test_*`, 246 of them `_test_<n>` workers), 11.2 GB; volume 11.5 GB | 6 (dev DB 818 MB, `launchroom_test` + its 4 workers 135 MB); volume 1.2 GB |
| launchroom-dev volumes | 42, 149.4 GB | 33, 48.1 GB |
| server-1's nested Docker | images 133 / 31.6 GB, volumes 141 / 11.6 GB, BuildKit state 3.5 GB (7 GB of cache) | images 12 / 4.5 GB, volumes 53 / 1.0 GB, BuildKit cache 0 |
| Docker images (whole engine) | 64.2 GB | 43.9 GB (the 20 GB freed were launchroom-dev images) |
| Build cache (shared BuildKit of the engine) | 62.5 GB | 23.0 GB (launchroom's records only; the rest belongs to other projects or shared bases) |
| `docker system df` volumes (whole engine) | 151.9 GB | 50.7 GB |

The idle CPU of the core stack is about half. The real load was server-1 with its e2e workloads, now 18x lower. Disk use dropped by roughly 101 GB of volumes, 20 GB of images and 40 GB of build cache.

## 1. Measurements (before)

- **Idle CPU and memory** (server-1 and the import sources stopped): scheduler 11.2 %, postgres 3.6 %, git-fixtures 2.5 %, dashboard 1.4 %, horizon 1.1 % (208 MiB), valkey 1.0 %, vite 0.7 % (711 MiB), the rest under 0.5 %. Total 22.7 %. With server-1 started it ran at 204 % and 4.94 GiB.
- **Scheduler**: 45 scheduled events. 16 `everyMinute` commands and 3 `everyFifteenSeconds` ones (liveness, moves tick, imports tick) meant about 28 fresh `php artisan` processes a minute, each ~0.33 s, with OPcache off for the CLI. That is the scheduler's 11 %. Backups, transfers, previews, updates, app updates, alerts, security updates and deployments sweep tick every minute. Security sync runs every 6 h, metrics rollup every 10 min, log and volume pruning every 15 min, and the rest is daily.
- **Horizon (local)**: lanes default/alerts/long had at most 3/1/2 workers.
- **Disk**: the largest launchroom-dev volumes were `server-1-docker` 42.0 GB, `dind-test-docker` 22.4 GB, `zot` 16.6 GB (mirror 8.4, cache 3.8, apps 3.2), `server-3-docker` 16.2 GB (no container left), `postgres` 11.5 GB, `golangci-cache` 10.4 GB, `dokploy-docker` 5.7 GB, `go-build` 5.2 GB, the leftover `itest-final7_*` project 5.6 GB, `go-mod` 2.9 GB and `coolify-docker` 2.9 GB. There were 79 dangling launchroom-dev images. In the build cache, 367 records (50.9 GB) were launchroom's: e2e production dashboard builds (14+ `[production 3/9]` layers of ~0.55 GB each) and 6 `xcaddy build` layers of 2.1 GB each.
- **Test suites**: full Pest has 4,780 tests and takes 190–224 s with 4 processes (gate logs). `--profile` of `tests/Feature/Imports` (242 tests, 44 s) puts `SupabaseImportRunTest` first: 3 tests at 4.7–5.5 s each, 35 % of the directory. The integration suite has 82 tests and 43 min of test time. `TestBuild*` takes 14 min: Next adapter 189 s, Turbo 185 s, Laravel Filament 153 s, Laravel Postgres 111 s. `TestDatabaseStopsCleanly` takes 134 s and `TestFirewallIsolation` 108 s.

## 2. Cleanup (data, not code)

**Deleted through launchroom** (`launchroom:dev:clean`, i.e. `DeleteProject` with skipFinalBackup, so launchroomd tore the workloads down). 58 projects in Dev's team:
- From the import e2e runs (every project an import created): legacy, tools, tools 2, shop 2, shop 3, acme, acme 2, acme-marketing, acme-shop, acme-backend, side-project, storefront 2, notes, inventory, ledger.
- e2e-named: MariaDB e2e, WordPress e2e, whoami-e2e-1796498888, forgejo-1792438631, forgejo-1792439668, secupd (h-s2), all 14 `apps-*` (sample-app runs, including the `-probe` ones).
- Agent workstream projects named in the brief: r3-first-app, w2-nginx, w2-whoami, the 10 `int1-*`, the 6 `w12-*`, w12a-lscr, listmonk-check, listmonk-check-2 and listmonk-check-3.

Their 88 volume retirements (plus the `tpl-e2e` ones from 2026-12-05/06) were confirmed and their retention ended. `launchroom:volumes:retire` then had server-1 delete the volumes.

**Also through launchroom**:
- All 15 import runs. Open ones were cancelled first and every vault purged.
- All 15 import sources.
- The API token "p2-int cli e2e" (7 days).
- The team templates Whoami and Echo board.
- The git connection `git-fixtures:8080/vercel-storefront`.

**Host Docker** (by name or label only):
- Dropped 514 test databases: every `launchroom_test_*` except `launchroom_test` and its workers 1–4.
- Removed the stopped one-off containers `launchroom-dev-ux-round` and `launchroom-dev-src-replay-certs-1`.
- Removed 75 dangling launchroom-dev images. The 4 still used by stopped containers stayed.
- Removed the stale e2e images `launchroom-dev-e2e-update-*` (2 weeks old) and `launchroom-dev/dashboard:test` (7 weeks old).
- Removed these volumes, all unused: `dind-test-docker`, `server-3-docker`, `golangci-cache`, `launchroom-dev-gomod`, and `launchroom-dev-itest-final7_*`, a killed ITEST run.
- Pruned launchroom's build cache records by ID. Records carry no labels, so they were picked by build steps only launchroom's Dockerfiles have.

**Inside server-1** (all ours):
- `docker image prune -af` reclaimed 26.5 GB.
- `buildctl prune` in `lr-system-buildkit` cleared 7 GB.
- Volumes were not pruned blindly: 44 unattached volumes (0.5 GB) can belong to the owner's undeployed projects. Retention handles them.

**Left alone, for the owner to decide**:
- October projects with agent-style names still holding 10 running workloads: p3exit, platform-shot, p5-umami, p5-kuma, p5-search, p5ai-generated, p5ai-generated-2, p5ai-shots, "p5-mongo mongodb 7.0", "p5-clickhouse clickhouse 26.8", p5-mongo2, p5-clickhouse2, umami-dbfix, secint, uvi-repro, first-fail, volumes. `make dev-clean PROJECTS="p3exit p5-umami …"` removes them.
- Demo-looking projects without placements: acme-store, blog, analytics, shop, empty-demo, pitr-demo, storefront, jobs, and brochure (team "Testing").
- Test users (ui-*, ui2-*, pv-admin, ws6-admin, intf-*, fbb-viewer, newcomer, r3-newbie, w2-nodev, uifin-owner), the robot users int2-e2e and int2-e2e-2, and the token "Full access laptop".
- Git connections: the "(shot)" seeds, forgejo, the GitHub demo repos, and emdash.
- Servers server-2, server-3 and small-1g (offline). 13 volume retirements stuck in `requested` since October, 7 of them "belongs to another service".
- `launchroom-dev-p3d-exp`, a valkey experiment container started today by another agent (labelled, running, 0.2 % CPU).
- The import-source containers and volumes, stopped: dokploy 5.7, coolify 2.9, caprover 1.4, portainer 0.7 GB. `make down-import-sources SRC="dokploy coolify caprover portainer"`, `down-import-replay` and `down-import-supabase` delete them.
- Go/npm caches: go-build 5.2, go-mod 2.9, golangci-mod 1.4, npm-cache 1.3 GB.
- `launchroom-dev-e2e-{dashboard,daemon,caddy}:test`, for SKIP_BUILD reuse.
- Zot at 16.6 GB. Its retention is shorter now and shrinks it over the next GC cycles.

## 3. Changes

- **Optional parts on demand**: `make up` never started the import sources, and still doesn't. The new `make down-dev-extras` stops the import sources (all profiles), Forgejo, versitygw, the up-multi servers and the site containers, and keeps their state. The import-sources README and AGENTS.md say to stop them after e2e work.
- **Caps** (`dev/compose.yml`, `compose.server.yml`, `import-sources/compose.yml`):
  - Fake servers: `LR_DEV_SERVER_MEM` 4g, CPUs unchanged at 2. `LR_BUILD_SLOTS=1` (`LR_DEV_BUILD_SLOTS`): launchroomd derived 3 slots from the VM's 12 cores despite the 2-CPU cap.
  - Import-source hosts: `LR_DEV_SRC_MEM` 3g.
  - Tool containers: `LR_TOOL_MEM` 4g. dind-test and dind-rootless-test use `LR_DEV_SERVER_MEM`.
  - Core services: postgres 4 CPUs/2g, dashboard 2/1g, vite 2/2g, horizon 2/1.5g, scheduler 1/512m, reverb 1/256m, valkey 1/512m, zot 1/1g, git-fixtures 1/256m, mailpit 0.5/128m, forgejo 1/512m, versitygw 1/256m.
  - All documented in `dev/.env.example` and docs/11 §6.
- **BuildKit**: launchroomd's GC limit (`maxUsedSpace` 60GB in `cmd/launchroomd/runtime.go`) can't be set by configuration. I didn't add a production knob. `make dev-clean` prunes it in the fake servers, and one build slot limits the load.
- **Scheduler (dev only)**: `launchroom.schedule.relaxed` (`LAUNCHROOM_SCHEDULE_RELAXED`, only with `APP_ENV=local`, default false) changes two things:
  - The moves and imports ticks run every minute instead of every 15 s. Jobs nudge them right after their tasks anyway.
  - Eight housekeeping sweeps run every 5 minutes: node-states refresh, check-gates, sessions, remote access, dashboard domain, cert-storage user, audit deliver and Dockerfile generations.
  - Liveness stays at 15 s for the failover test, and the progress ticks (backups, transfers, previews, updates, app updates, alerts, security updates, deployments sweep) stay at every minute.
  - Production is unchanged.
- **OPcache file cache for the dev CLI** (`dev/dashboard/php/zz-dev-opcache.ini` through `PHP_INI_SCAN_DIR`): `launchroom:imports:tick` went from 0.33 s to 0.19 s. Timestamps are still validated.
- **Horizon local**: the default lane goes from at most 3 workers to 2.
- **git-fixtures healthcheck**: it called `GET /` every 10 s, which rescans and hashes every fixture. It now uses `nc -z` (the server publishes before it listens).
- **Dev Zot**: keeps 5 app tags instead of 10, and mirrored images pulled within 7 days instead of 30. Production config is unchanged.
- **Tests**:
  - A parallel Pest run with a non-default `TEST_DB` drops its `_test_<n>` workers afterwards (`DROP_TEST_WORKERS`). This is where the 246 worker databases came from.
  - The integration run prunes the dind-test daemon (containers, volumes, BuildKit cache, dangling images; pulled images stay as cache) before removing it. This is where the 22 GB `dind-test-docker` came from.
  - `slow(t)` in `daemon/test/integration/build_test.go` skips the five tests that take 110–190 s each under `ARGS=-test.short`, for a quick pass. The full gate is unchanged, and no coverage was removed.
  - `LR_TOOL_CPUS` stays 4 (a third of the 12-core M4 Pro): the full Pest run takes 3.5 min with it, and memory, not CPU, made the Mac lag.
- **`make dev-status`** (`dev/bin/dev-status.sh`, read-only, about 11 s): shows container CPU and memory, optional parts running, the fake servers' nested Docker, test databases, the heavy lock, and launchroom-dev disk (big and unused volumes flagged).
- **`make dev-clean`** (`down-dev-extras` + `dev/bin/dev-clean.sh` + `launchroom:dev:clean`):
  - e2e projects (`e2e-…`, `…-e2e-…`, `apps-…`, `forgejo-<n>`, import-created, `PROJECTS=…`) through launchroom, with their volumes' retention skipped.
  - Import runs and sources, and `…e2e…` API tokens.
  - Workstream test DBs (one in use is kept).
  - Fake-server unused images and BuildKit cache.
  - Leftover `compose run` containers, dangling images, killed ITEST caches, and launchroom's host build cache records.
  - Test: `tests/Feature/Console/DevCleanCommandTest.php`.
- **AGENTS.md Tooling**: new rules: at most two Docker-heavy agents, optional parts stopped after use, e2e projects named `e2e-*` and deleted with `make dev-clean`, `make dev-status` in hand-offs. docs/10 §2.4 and §4 and docs/11 §6 are updated.

## 4. Checks run

- `make check-dashboard` on the command, its test, `routes/console.php`, `config/launchroom.php` and `config/horizon.php` passes: Pint, Rector, PHPStan, and Pest with 2 tests plus `ScheduleMutexTest`. `tests/Arch` passes 35/35.
- `go vet -tags integration ./test/integration/` is clean.
- `make lint-deploy` shellchecks the new scripts cleanly. It still fails on SC2209 in `deploy/install/server.sh:931` and `deploy/control-plane/launchroom:225`, which come from another workstream and were left alone.
- `make dev-clean` ran end to end in 27 s. `schedule:list` shows the relaxed cadence in dev.

## Files

- `Makefile`: `down-dev-extras`, `dev-status`, `dev-clean`, `DROP_TEST_WORKERS`, `ITEST_PRUNE`, and the scripts added to shellcheck.
- `dev/compose.yml`, `dev/compose.server.yml`, `dev/import-sources/compose.yml`, `dev/.env.example`, `dev/zot/config.json`, `dev/dashboard/php/zz-dev-opcache.ini`, `dev/bin/dev-status.sh`, `dev/bin/dev-clean.sh` and `dev/import-sources/README.md`.
- `dashboard/app/Console/Commands/DevCleanCommand.php`, `dashboard/tests/Feature/Console/DevCleanCommandTest.php`, `dashboard/routes/console.php`, `dashboard/config/launchroom.php` (`schedule.relaxed`) and `dashboard/config/horizon.php`.
- `daemon/test/integration/{build_test,build_ops_test,php_extensions_test,next_adapter_test,dbstop_test}.go`.
- `AGENTS.md`, `docs/10-codebase-conventions.md` and `docs/11-installation-and-dev.md`.

## Follow-ups

- A launchroomd setting for BuildKit's `maxUsedSpace` (60GB hard-coded) would let dev cap it at a few GB.
- `SupabaseImportRunTest` (3 × 5 s) is the slowest Pest file seen. Its time goes into the template deploy, not sleeps.
- The owner decides on the October projects and the other items listed above.
