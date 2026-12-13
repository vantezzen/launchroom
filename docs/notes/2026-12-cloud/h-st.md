# h-st: Static sites served by the edge, without a container (workstream ST)

Decision: **D149** (docs/README.md). DBU took D148, BK takes D150.

## What was built

1. **Detection** (launchroomd, `build/staticserve.go` `staticSite`, called from `build.go` after the container's own static adjustments).
   - Candidates are Railpack's Node SPA deploy (`nodeIsSPA`: Vite, CRA, Angular, Astro static, Next `output: 'export'`, React Router SPA) and its `staticfile` provider (plain HTML, a `Staticfile` root, a committed `public/`).
   - Railpack's Caddyfile is read for exactly one `root *` folder, its `try_files` (a trailing `/index.html` means SPA) and a `caddy run --config` start. Vite's `base` comes from the existing `viteBase`.
   - Output is `BuildSummary.static {root, spa, base}`, or `staticKept`: `own-caddyfile`, `workspace`, `start-command`, `unknown-server` or `turned-off`. The plan line is "Served by the edge without a container: …" or "Runs as a container because …".
   - SSR frameworks and Dockerfile builds never get `static`.
   - Decision `edge-static` is in `static-spa` (now version 2) and the new preset `static-files` (staticfile provider). Removing the chip is "Run as a container".
   - `build/staticserve.go` stays for the container override. It now shares `state.HashedAssetDirs` with the edge.
2. **Protocol** (feature `edgeStatic`; Go types in `state/staticsite.go`):
   - `NodeState.staticSites [{id, image, root, service}]`, where `id = sha256(image + "\n" + root)`. launchroomd checks it, and the image must be under `127.0.0.1:5000/apps/`.
   - `RouteSpec.static` and `RoutePath.static` are `{site, spa?, base?, fallback ≤ 3}`, with no upstreams. They never combine with stopped, maintenance, redirect or clientAuth.
   - `Report.staticSites [{id, state pending|ready|failed, files, bytes, failure, message}]`.
   - Schemas regenerated (plus the site copies), fixtures `node-state.static-site.json` and `report.static-sites.json`, CHANGELOG section.
3. **Copy and GC** (`internal/staticsite`):
   - Each edge pulls the image by digest (registry token, forwarder). It reads `root` through a container created from the image and never started. The new dockerd-guard class `static` (`lr-stat-<hex>`) allows only an app image, no network, mounts, env, ports or user, and refuses start, upload and exec.
   - The archive is extracted into the static volume. Only directories and regular files are written; symlinks, devices, `.git` and `.env*` are skipped, and `..`, absolute names or a second top folder fail the copy. Limits: 1 GiB and 100k files, with 512 MiB free disk checked every 32 MiB. Archive mtimes are kept, so ETags match across edges.
   - `.zst` and `.gz` copies are written for text files of 256 B to 32 MiB.
   - Files are staged in `tmp/` and then renamed to `sites/<id>/files` plus `site.json`.
   - A failed copy is retried after 30 s, then with doubling waits up to 30 min.
   - A site is deleted 2 min after it leaves the list, and never before the first NodeState.
4. **Multi-edge**: each edge pulls and extracts on its own. The pull reuses digest verification, tokens and Zot retention, so no new transfer path was needed. The extra mesh traffic is the site layer once per edge and deployment, because the Caddy layer is shared. The dashboard waits for every online edge before it switches the route.
5. **Static volume** `lr-system-static`:
   - The compose files create it (`deploy/daemon/compose.yml`, `deploy/control-plane/compose.yml`). It is mounted at `/static` in launchroomd (`LR_STATIC_DIR`) and read-only at `/srv/launchroom/static` in Caddy (`caddy.WithStaticMount`; the first update recreates Caddy once).
   - The guard lets Caddy mount it with only the managed label. Compose can't set the server id, which makes this the one exception.
   - launchroomd writes a token to `.volume-id` and reads it back through Caddy's mount. Only when the two match does it announce `edgeStatic` and render static roots.
   - Dev fake servers set `LR_STATIC_DIR=/var/lib/docker/volumes/lr-system-static/_data` (`dev/compose.server.yml`), and launchroomd creates the volume itself there.
6. **Serving** (`ingress/caddy/static.go`, golden files `static-{spa,pages,pending}`):
   - `file_server` takes the proxy's place, after the allow-list, www redirect, rate limit, firewall, forward auth, headers and paths.
   - Caching: hashed folders get `immutable` for a year, everything else `no-cache`, plus `nosniff`. Precompressed zstd and gzip are served.
   - Lookup order: path, path.html, path/index.html. Hashed paths also try the `fallback` sites (asset bridging).
   - Fallback on a miss: SPA requests get `/index.html` (but not under the hashed folders), then the build's `/404.html` with status 404, then the edge's 404 page.
   - A site that isn't ready answers 503. The trace origin is `edge`.
7. **Dashboard** (sub-agent; full list in its report, summarised):
   - Migration `2027_05_25_120000_add_static_sites` adds `deployments.static_site` and `servers.static_sites` (jsonb).
   - `StaticRuntime` decides at rollout. All of these must hold: the plan has `static`; the image is under the apps registry; the service is an app with no start command of its own; there is at least one approved edge; and every edge announces `edgeStatic`. Otherwise the deployment runs as a container, with the note "Runs as a container because X runs an older launchroom. Update it to serve the site from the edge."
   - A static deployment creates no placements and reserves no memory. All edges are rendered. Health means every online edge has observed the version and reports `ready`, with `launchroom.deployments.static_timeout_seconds` = 600. Failure codes map to failure classes.
   - The Health step meta records `files` and `bytes`. Routing then runs unchanged, so old containers drain.
   - Retention keeps active, ready and in-flight sites plus the last 3 superseded deployments that went live. Those 3 also become the `fallback` list, newest first.
   - Routes, paths, immutable URLs and previews get `static`. Stopped or held instances get the stopped or maintenance route instead.
   - FeatureGate drops static routes, static paths and `staticSites` for older edges. `NodeStateFacts.images` includes the static images, so registry tokens cover the pulls.
   - Hibernation blocker `StaticSite`.
   - UI:
     - The canvas shows a "Static" badge, 0 MB and "Served by the edge".
     - Settings → Build gets a Static site card with the "Run as a container" switch, or one line saying why the site keeps its container.
     - The deployment overview shows "Served by the edge, 42 files, 1.8 MB".
     - The Logs tab for a static site shows "Static sites have no server logs. Requests are on Analytics."
     - The hibernation page shows one line.
     - The ray says "Served by the edge from the deployment's files."

## Files (main)

- **daemon**: `internal/state/{staticsite.go,staticsite_test.go,nodestate.go,routerules.go,messages.go,build_results.go,vocabulary.go}`, `internal/build/{staticserve.go,staticserve_test.go,build.go}`, `internal/build/presets/{frameworks_static.go,presets.go}`, `internal/staticsite/{staticsite.go,extract.go,staticsite_test.go}` (new), `internal/ingress/caddy/{static.go,static_test.go,render.go,rules.go,manager.go}` plus 3 goldens, `internal/guard/{container.go,handle.go,exec.go,static_test.go}`, `internal/names/names.go`, `internal/reconcile/reconciler.go` (`SetStaticSites`), `internal/config/config.go` (`LR_STATIC_DIR`), `cmd/launchroomd/runtime.go`, `daemon/README.md`.
- **integration**: `test/integration/static_test.go`, plus the fixtures `testdata/build/vite-spa` and `vite-spa-v2`.
- **deploy and dev**: `deploy/daemon/compose.yml`, `deploy/control-plane/compose.yml`, `dev/compose.server.yml`.
- **protocol**: schemas, fixtures and CHANGELOG.
- **docs**: README D149, 04 §3 table row plus new §3.3, 05 new §4.3, 09 R57 (07 and 08 by the sub-agent).
- **site**: new page `builds/static-sites.mdx` (added to `builds/meta.json`), plus edits to `frameworks/javascript.mdx`, `frameworks/nextjs.mdx` and `projects/hibernation.mdx`.
- **dashboard**: see the sub-agent list above. Tests are in `tests/Feature/StaticSites/StaticSiteFlowTest.php` (22), `tests/Feature/Contract/StaticSitesContractTest.php` and `tests/Unit/Support/Ingress/StaticRouteTest.php`.

## Tests run

- `make test-daemon` passes on state, build/..., staticsite, ingress/..., guard, names, reconcile, config, cmd/....
- `make lint-daemon` on all the touched packages reports 0 issues. The one gofmt issue left is in DBU's `state/dbupgrade_test.go`.
- Integration, ITEST=st: `TestStaticSiteServedByEdge` passes (140 s). It checks:
  - Vite v1 and v2 are built with `summary.static`, and node-hello gets none.
  - The edge serves with no workload container.
  - `/` is `no-cache` with an ETag.
  - The hashed chunk is `immutable` and arrives as zstd or gzip.
  - The SPA fallback works.
  - A missing chunk gets 404 `no-store`.
  - After switching to v2, v1's chunk is still served through `fallback`.
  - Rolling back to v1 serves it 64 ms after the route switch, with no copy.
  - v2 is deleted after the grace period, and no static helpers are left behind.
- Dashboard: `make check-dashboard` on the touched files is green (Pint, Rector, PHPStan max, tsc, vp check, 113 Pest tests). A regression run gave 3147 passed and 3 failed:
  - 2 failures come from BK's in-progress `ObjectCopyBackings` enum.
  - `CanvasQueryBudgetTest` measured 82 queries against a cap of 81. The extra query is CF's `rateLimitUpdate`.
- `make gen-protocol`, `make lint-deploy`, `make site-build` and `make lint-site` all pass.
- Dev e2e with project `e2e-static` (vite-spa fixture, server-1), all through launchroom:
  - The first deployment went active with `placements: []`, Rollout meta `static: true`, Health meta `files: 2, bytes: 1093`. The fake server ran only `lr-system-*` containers.
  - Over the dev HTTPS port: `/` 200 `no-cache` with an ETag; asset 200 `immutable` `content-encoding: zstd`; deep link 200; missing chunk 404. The web firewall was in its default Block mode.
  - With "Run as a container" on (`disabledDecisions: [edge-static]`), the build log said "Runs as a container because Run as a container is on" and a workload container ran.
  - Turning it off again redeployed as static, and the container drained after the switch.
  - Deleting the project removed the site files from the volume. The images were pruned.
- Screenshots (sub-agent, taken from gallery sample data): `dev/screenshots/st-d149/{desk,desk-dark,phone}-{canvas,build,build-off,build-kept,deployment,logs,hibernation}.png` (git-ignored).

## Measurement for the changelog

- **Setup**: the same Vite fixture (`dev/fixtures/vite-spa`) and the same commit on the dev stack (server-1, a dind fake server capped at 2 CPUs and 4 GB, Caddy 2.11.7, web firewall in Block). It was served once from the edge and once from its container ("Run as a container", Railpack's Caddy).
- **Load**: `curl` through `127.0.0.1:8443` with `Accept-Encoding: zstd, gzip`, new TLS connections, 40 warm-up requests, then 400 requests per path with 8 in parallel (`xargs -P 8`). The script is in the session scratchpad and follows the description here.
- **Timings**: "server" is TTFB minus the TLS handshake. Order of the runs: edge, container, container2, edge2.

| Run | `/` TTFB p50 / p95 | `/` server p50 / p95 | hashed JS TTFB p50 / p95 | hashed JS server p50 / p95 |
|---|---|---|---|---|
| edge | 8.93 / 13.63 ms | 1.17 / 2.19 ms | 6.90 / 10.61 ms | 1.01 / 1.61 ms |
| container | 7.73 / 13.63 ms | 1.29 / 2.24 ms | 15.28 / 30.04 ms | 2.39 / 7.19 ms |
| container2 | 9.67 / 17.30 ms | 1.59 / 2.93 ms | 11.57 / 35.40 ms | 1.74 / 3.73 ms |
| edge2 | 12.23 / 19.48 ms | 1.49 / 3.21 ms | 14.09 / 34.08 ms | 1.74 / 4.61 ms |

- **Memory and containers**:
  - In container mode, the site's container used **13.7 MiB** and placement reserved **512 MB** (the default memory limit) for it. That made **1 app container** next to the three system containers.
  - In edge mode there are **0 app containers** and **0 MB reserved**. Edge Caddy's own memory was 143.5 MiB in run 1 and 95 MiB in edge2, against 122.8 MiB with the container. That spread is GC noise from the web firewall's rule set, not the site.
- **Reading the numbers**:
  - On this laptop, time to first byte is within noise between the two modes. The second edge run was slower than the first because another workstream's tests were running on the same machine.
  - Without the extra proxy hop, the hashed asset was faster in the first pair (p50 1.0 against 2.4 ms server time). The second pair didn't repeat it.
  - The changelog claim should be memory and containers (a 512 MB reservation and one container fewer per static site, nothing to wake, instant rollbacks), not speed.
  - A clean speed graph needs a quiet machine or a real server: repeat the same script there.

## Decisions taken here (see D149)

- **Distribution**: each edge pulls the image instead of receiving a tar.
- **Ids**: content-addressed by image and root, so promotions and rollbacks reuse the files.
- **Retention**: the last 3 deployments that went live. They double as `fallback` sites for old chunks.
- **Compression**: zstd and gzip, not brotli. Brotli would add a dependency, while zstd and gzip are covered by klauspost/compress and Caddy's precompressed modules.
- **Kept as containers for now**: workspace builds (`workspace`). Monorepo SPAs keep their container until checked.
- **Volume**: Caddy's static volume is verified by a token instead of trusting the mount.

## Unverified / for INT

- Full gates were not run.
- Install and update e2e with the new compose volume were not run (`test-install`, `test-update`). The first update recreates Caddy once to add the mount; that is expected but not tested end to end.
- A real multi-edge rollout (up-multi) was not run. The rule that the dashboard waits for every online edge is covered only by the dashboard tests.
- A static service inside a preview environment and protected previews have no e2e. The dashboard covers them only through a staged immutable URL test.
- A Ready static deployment that is superseded keeps its files until that edge's next render.
- `make dev-clean` was not run as a whole. It removes leftover `compose run` containers, and another workstream's test container was running. I ran its project-cleanup step (`launchroom:dev:clean`, which deleted `e2e-static`), pruned images on server-1 and dropped `launchroom_test_st`.
- I applied BK's pending migration `2027_05_26_100000_add_bucket_backings` (additive) to the dev DB. Without it, the dev dashboard's deploy path failed on BK's code (`storage_provider`).
- server-1 was recreated (`compose up -d server-1`) to pick up `LR_STATIC_DIR`. Its Caddy was recreated with the static mount.

## make dev-status (end)

Core stack only (dashboard, horizon, reverb, scheduler, postgres, valkey, vite, zot, mailpit, git-fixtures, server-1), about 9 % of one core in total. No optional parts are running. server-1 has 3 system containers, and no ITEST=st project is left. The heavy lock was free.
