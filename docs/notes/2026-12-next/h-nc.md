# h-nc: shared Next.js cache (D155)

Workstream NC of [brief.md](brief.md), owner item 3, built from [rs-design.md](rs-design.md) §1 and the owner decision. Decision log: **D155** in docs/README.md.

## What was built

- **Cache node**: a Valkey database with the new **cache flavour** (`DatabaseFlavour::Cache`). It runs Valkey's own image (`usesEngineImage()`, no image of its own) with `--maxmemory 64mb --maxmemory-policy allkeys-lru --save '' --appendonly no` (`RedisCompatible::cacheArgs`, through `DatabaseEngines::startCommand`). It gets a 128 MB / 0.5 CPU container and has nothing to back up: `BackupSubjects` returns none, no schedule, no canvas backup status, and the Backups tab says why. The flavour is not offered in Add database. Canvas subtitle: "Next.js cache, Valkey 8".
- **Connection style `next-cache`**: Valkey and Redis targets only. It injects `LAUNCHROOM_NEXT_CACHE=redis` (in `VariableExposure::BUILD_TOOLING_KEYS`, so build and runtime) and `LAUNCHROOM_NEXT_CACHE_URL=${{<cache>.REDIS_URL}}`. It is the default style from a Next.js app to a cache. The canvas edge reads "Next.js cache". Added to the `launchroom.json` schema enum (dashboard and site copies) and to docs/18.
- **Automatic creation**: `App\Actions\Scaling\AddNextCache`, called from `UpdateServiceSettings` when an App goes from ≤1 to >1 replicas. That covers Settings → Scaling, "Add a replica" (D153), the API, `launchroom.json` and blueprints. Eligibility (`App\Queries\NextCacheCandidates`): the plan or the last build says Next.js through the adapter (decision `deployment-adapter`, or `summary.next` present), no own handler reported, not a preview. Idempotent: an app with a `next-cache` connection gets nothing new; a cache from another environment is provisioned into this one. The node is placed 460 px right of the app on the canvas. Going back to one replica keeps it.
- **Review & apply**: `StagedServiceData.note` adds one line under the new node ("Added because web runs more than one replica: …") and under the app's rebuild ("Builds once more so its replicas use web cache …").
- **Settings → Scaling**: one line under Replicas for eligible apps. It shows what saving adds, or the cache the replicas share, or **Add a shared cache** (`POST …/next-cache`, `NextCacheController`, the `update` permission) for apps already above one replica. The ISR warning is hidden for eligible apps and for apps with a cache. The plan chip reads "shared cache" or "own cache handler".
- **Adapter 0.3.0** (`packages/next-adapter`, vendored with `make next-adapter`, which now also copies `dist/cache/*.mjs`; the CI diff covers them):
  - `src/cache/resp.mts`: RESP2 client over `node:net`/`node:tls` with AUTH/SELECT, pipelining and 500 ms connect and command timeouts.
  - `src/cache/shared.mts`: the store. Keys are `lrn:<deploymentId>:{i,u}:<key>`. Tag revalidations go into the `lrn:tags` hash, shared across deployments. Three failures in a row switch to a 32 MB in-memory LRU for 30 s. Without a URL it caches in memory.
  - `cache-handler.mts`: the `cacheHandler` class.
  - `use-cache-handler.mts`: the `cacheHandlers` object, modelled on Next's `cache-handlers/default`.
  - `cache-install.ts`: copies the modules into `<project>/.launchroom/next-cache/` and bakes the deployment id into `deployment.mjs`.
  - `modifyConfig` sets `cacheHandler` and `cacheHandlers.default`/`remote`. An own handler wins (`cache-handler-kept`). Unknown modes warn (`cache-mode-unknown`).
  - The manifest and summary gain `cacheHandlerSource`. Package exports: `./cache-handler`, `./use-cache-handler`.
- **launchroomd**: `NextBuildInfo.cacheHandlerSource` (enum `launchroom`/`own`, `omitzero`, only with `cacheHandler: true`) is parsed from the summary line. The `nextjs` preset leaves out `isr-cache-warning` when `LAUNCHROOM_NEXT_CACHE` is a build variable and the adapter applies. Protocol CHANGELOG entry and `make gen-protocol` (site copies synced).

## Open questions RS marked, answered

- **Handler file outside the project**: it does **not** work. Verified on Next 16.4.2: `build/index.js` writes `cacheHandler`/`cacheHandlers` into `required-server-files.json` as `path.relative(distDir, …)`, `next-server` loads them with `formatDynamicImportPath(distDir, …)`, and `collect-build-traces` traces them only under `outputFileTracingRoot`. A file in `/opt/launchroom/next-adapter` would resolve to `<standalone>/.next/../../opt/…`, which doesn't exist. Inside the project (`/app/.launchroom/next-cache/`) it is traced into `.next/standalone/.launchroom/next-cache/` and the relative path matches. Checked with a real build (files present, `"cacheHandler": "../.launchroom/next-cache/cache-handler.mjs"`). The modules are `.mjs` (tsc `.mts` sources), so they load as ESM whatever the project's package type. `<distDir>` was not an option: `next build` deletes it after loading the config.
- **Build-time prerenders**: build workers load the custom handler too. With no URL at build, the handler caches in memory, so prerendering works and the build output is unchanged. At runtime the custom handler doesn't read the build's disk seed (`FileSystemCache` does), so each prerendered page renders once on its first request per deployment, then it is shared. Seen in the two-replica test: `/stamped` rendered fresh, then both replicas served the same value.
- **Stale tags** (`revalidateTag(tag, profile)`): the singular handler returns `lastModified: -1` (Next renders before answering) for pages and an old timestamp for fetch entries (refreshed in the background). The plural handler returns `revalidate: -1`, like Next's default handler.

## Tests

- Adapter: `make test-next-adapter`, 50 tests including `test/cache.test.ts` against an in-process RESP server (`test/fake-redis.ts`). Covered: RESP parsing/auth/pipelining/timeouts, codec, deployment prefixes and TTLs, size cap, errors as misses and the memory fallback, tags shared across replicas for both handlers, stale vs expired, pending sets, config, install and manifest source.
- Real two-replica check (manual, in Docker): a fixture build with the adapter, two `node server.js` containers and `valkey/valkey:8`. Shared values, `revalidateTag` on A invalidated B (use cache, unstable_cache and the prerendered page). With Valkey stopped, every request answered 200 and the log said "caching in memory for 30 s".
- launchroomd: `make test-daemon PKG="./internal/build/... ./internal/state/..."` green. New `presets/frameworks_nextcache_test.go` and parser cases in `build_test.go`. `make lint-daemon` on those packages green.
- Dashboard: `tests/Feature/Scaling/NextCacheTest.php` (12 cases):
  - auto-creation with the cache settings, variables and Review notes
  - no duplicate across 2→3→1→2
  - not for laravel, no adapter, own handler or no plan
  - another environment
  - previews get the node `new_empty`
  - no backups
  - the ISR warning goes away
  - style rules
  - the route and its permission
  
  Also a cache-flavour case in `tests/Unit/Drivers/DatabaseEnginesTest.php`. Related suites run green: Unit/Drivers, Canvas (query budgets unchanged), DeploymentsUi, Scaling, Backups flow/volume, Contract, Promotions, Compose, worker connections, variables. Checked with `make check-dashboard` (Pint, Rector, PHPStan, tsc) and `vp lint`/`vp fmt` on the touched TSX.
- **Dev e2e**: `make test-next-cache` (`dev/next-cache-e2e.sh`, fixture `dev/fixtures/next-cache`, project `e2e-next-cache`) passed. Steps: deploy at one replica, stage two replicas through `UpdateServiceSettings` (cache node and reason staged), apply, both replicas serve the same cached values, POST `/api/revalidate` on one replica, the other replica serves the new value. On the cache node in dev: `maxmemory 67108864`, `allkeys-lru`, `save ""`, `appendonly no`, keys `lrn:dpl_…:i:…`, `lrn:dpl_…:u:…`, `lrn:tags`. The script deletes its project at the end. Verified: no project, no workloads left on server-1.

## Screenshots (looked at; `dev/screenshots/nc-d155/`, git-ignored)

Files: `desk-scaling-draft.png` (the line before saving, no ISR warning), `desk-review.png` and dark/phone versions (both notes), `desk-canvas.png` and dark/phone versions (the edge "Next.js cache", node "Next.js cache, Valkey 8"), `desk-dark-scaling-shared.png`. The site got `next-cache-canvas` and `next-cache-review` (light and dark, 2×, cropped, `site/lib/screenshots.json`).

## Docs

- D155.
- docs/04: §3 table row, §12.1 vendoring and multi-replica.
- docs/06: §3.2 style, §3.3 build key.
- docs/08: scaling line.
- docs/14: §1 table row.
- docs/18: style enum.
- docs/12: roadmap item removed.
- Adapter README (new "Shared cache" section) and RELEASING.
- Site: Next.js page (new "More than one replica" section), Scaling page.
- Changelog draft `site/content/changelog/shared-nextjs-cache.mdx` (tag Deploy, lead screenshot `next-cache-canvas`). `make lint-site` is green; `make site-build` was not run.

## Not done / for INT

- **Not built from RS's design**: a 32 MB preview size (previews get 64 MB like their base); the "Shared cache: off" setting on Discard (discarding removes the rows; the next 1→2 change adds them again, 2→3 doesn't); a "Remove" offer on the node at one replica; seeding the cache from the build output.
- **No `nextjs` preset version bump**: the preset only drops a warning when the variable is set, and a bump would rebuild every Next.js app. The adapter change reaches builds through the vendored digest. `presets_test.go` (DJ's file) still expects version 3.
- **Database upgrades of a cache node** were not looked at. Only Valkey 8 is configured, so there is nothing to upgrade to yet. A future upgrade should recreate it empty.
- `dev/fixtures/README.md` (DJ has it modified) needs a row for `next-cache`.
- The full suites and `make test-daemon-integration` were not run. `TestBuildNextAdapterAndRun` should still pass: the adapter changes nothing without `LAUNCHROOM_NEXT_CACHE`.
- `make dev-daemon` and `make restart-workers` were run, so the dev server-1 runs a launchroomd built from the shared working tree, DJ's changes included.
- Test DB `launchroom_test_nc` was dropped. `make dev-clean` was not run (it would remove other workstreams' projects). `launchroom-dev-e2e-vps` and `-e2e-s3` are running but are not mine.
- dev-status after the e2e: core stack plus those two, server-1 with only its 3 system containers, heavy lock free.
