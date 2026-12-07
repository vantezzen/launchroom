# Hand-off INT: imports phase 3, integration pass

Status: done (2026-12-07). Every carry-over item is fixed at its root with a regression test, the Docker host install scenario and the Supabase e2e passed, and all full gates are green (§6). Nothing in git was touched, and Docker/OrbStack was never restarted. Two dev services were recreated on purpose: dev Postgres for a config change (§2.13) and the fake server's launchroomd through `make dev-daemon`.

## 1. Regeneration and numbering

- `make gen-protocol`, `gen-types`, `gen-openapi` and `gen-cli` ran, and ran again after the Data changes below. The site schema copies are synced (`diff -r protocol/schema/v1 site/public/schema/v1` and `launchroom.v1.json` are equal). `make migrate` ran `2027_05_14_100000_add_same_host_volume_imports` on the dev DB. `make dev-daemon` rebuilt the dev launchroomd.
- **Decision table**: D141 to D144 had two columns instead of the table's four. They now have Doc and Status (`accepted`) cells. The citations of D141 to D145 and R52 to R55 in docs/03, 04, 05, 09, 11, 14 and 25 match what each decision says.
- **docs/25 §4**: it went from loose bullets straight to 4.6 and 4.7, while the code cites §4.1 and §4.4. It now reads 4.1 Databases, 4.2 Several logical databases, 4.3 Redis and Valkey, 4.4 Volumes (new text), 4.5 Object storage (was 4.6) and 4.6 Same server (was 4.7). Every `docs/25 §4.6/§4.7` reference in docs/ and dashboard/app was renumbered.
- **docs/05**: nine D141 code comments (dashboard and `state/standby.go`) cited "docs/05 §4.6" for the standby edge, which is §4.2. They are fixed.

## 2. Carry-over fixes (root cause, fix, regression test)

1. **Loopback cookie condition (R52)**. The old condition was `Origin::isLoopback($request->getHost()) && ! $request->isSecure()`. Two gaps:
   - `getHost()` and `isSecure()` trust `X-Forwarded-Host`/`-Proto` from the trusted proxy ranges (10/8, 172.16/12 and others).
   - `isLoopback` accepted any name starting with `127.` (`127.0.0.1.nip.io`).
   - No real exploit: Caddy routes only its routes' hosts and overwrites X-Forwarded-*, and an attacker only changes their own response. Still not "by construction".
   - Fix: `UseDashboardOrigin::isTunnel` counts the raw `Host` header only (never `X-Forwarded-Host`) and the connection's own `HTTPS` (never `X-Forwarded-Proto`), and refuses any request that carries `X-Forwarded-*`, `Forwarded` or `X-Real-IP`. Caddy always sets these, so nothing proxied qualifies. `Origin::isLoopback` takes `localhost`, `::1` or an IPv4 literal in 127/8 only.
   - Second bug: `DashboardOrigin::apply()` reset the cookie name only for https dashboards. On an http dashboard, a long-running worker kept `loopback-…` after a tunnel request. It now resets on every request and restores the boot `session.secure`.
   - Tests: `LoopbackSessionCookieTest` (14), 7 spoofing cases (X-Forwarded-Host localhost through a trusted proxy, Forwarded, X-Real-IP, `localhost.attacker.example`, `127.0.0.1.nip.io`) and an http worker case. docs/09 R52 is updated.
2. **Certificate retry after the switch** (built). In standby only DNS-01-covered hosts get certificates. After Switch now, on-demand custom domains waited for their first visitor.
   - `caddy.Manager.obtainAfterSwitch`: on the load that moves standby to public, every routed host without an issued certificate (not rate-limited, no wildcard) gets a TLS knock on the HTTPS port, 4 at a time, then a status refresh.
   - Test: `TestSwitchObtainsCertificates` (a TLS listener records the SNIs: exactly the two hosts without a certificate, nothing on later reloads). docs/05 §4.2 is updated.
3. **Check again for `fly_proxy`**: `DataUnlock::canRecheck()` (false for `fly_proxy` and `docker_host_dump`, where reading the source again never opens anything). The planner leaves `check_again` out of `reach_database`. Tests: `FlyReaderTest` (choices without check_again) and `ImportPlannerTest` (Coolify keeps it). docs/25 §5 is updated.
4. **Duplicate Compose domain note**. The translator's "Add X as a domain after the import (labels aren't applied)" stayed when the reader had already imported X. `ComposeTranslator::labelDomainsNote()`/`labelDomainHosts()` make the note's shape explicit. `ImportPlanner::withoutImportedLabelHosts` drops the hosts the source's domains cover, and the whole note when none is left. Test: `PortainerReaderTest` (inventory.example.com). The translator's "launchroom starts databases first" claim was untrue and is gone (see 6).
5. **Git mark for plain git URLs**. `BlueprintPreview::logo` returned `github` for every app. It now returns `git` for repositories of a git connection (`gir_…`) and keeps `github` for `ghr_…` and for none. Test: `BlueprintPreviewTest`.
6. **Supabase template start order**. Root cause: launchroom had no start order at all (docs/17 claimed "databases deploy first", nothing implemented it). Auth, REST, Storage and Meta exited while the template's own Postgres image was still initialising, and launchroomd's `crash_loop` fail-fast failed their first deployments on a slow host.
   - Fix: `App\Queries\StartOrder` plus `AdvanceDeployment::waitsForStartOrder`. A **first** rollout places nothing while an image or app service it connects to (canvas connection, Compose `depends_on`) in the same environment also starts for the first time. The Roll out step shows `waitingFor`, and its timeout starts when the wait ends. A dependency that finishes advances its dependents at once.
   - Limits: direct cycles are never waited for, the wait has a 10-minute cap, managed databases are not waited for, and services that ran before never wait.
   - Tests: `DeploymentFlowTest`, 2 new tests (order, cycle, managed DB, cap). Seen live in the Supabase e2e: Postgres first, then Auth/REST/Realtime/Meta, then Storage and Studio, then the gateway, all on the first try. docs/04 §8 and docs/17 are updated.
7. **`TestDownloadRemoteRefusals/server_stops_sending`**: a real bug, not flaky timing. After the idle timer cancelled a download, the body read could still end in `io.EOF` (the server notices the cancel and ends its chunked response cleanly). With no Content-Length, the cut-off file was taken as complete.
   - Fix in `downloadRemote`: a stalled or cancelled context wins over EOF, and the idle timer starts only after `open` (which has its own connect and header timeouts), so a slow answer is no longer a bare "context canceled".
   - Evidence: 5 failures in 60 stressed runs before (`-count=30 -cpu 1,2`), 0 in 80 after.
8. **Transfer bar back to 0 at the restore**. The progress lines now carry `stage`/`stages`: a parallel dump then restore, or a remote download then restore. The tracker's `expectStages`; the parallel restore now reports on the dump's scale (the source size). `ImportCopyProgress::onOneBar` maps stage s of n onto one monotonic bar. The remote-file path had the same jump and is fixed too. Tests: `TestProgressStages` (Go) and `ImportCopyProgressTest` (Pest, 5). docs/03 progress lines are updated.
9. **`persistent_redis` default when reachable**. It never defaulted to start empty: it had no default, so a reachable persistent Redis blocked Start until answered, unlike every other reachable database. The new `NeedsYouQuestion::$default` (additive) is set to Copy when reachable. `isSettled()`/`choice()` use it, and the UI (`isOpen`, the preselected button) follows it. Unreachable ones still need an answer. Test: `ImportPlannerTest`. docs/25 §5 is updated.
10. **`same-server.mdx` §4** links to the Docker host database data and volume sections and gives the `host-inspection on --volumes` command.
11. **`make lint-deploy` SC2209**: already fixed at the root by P3B1 (quoted values, no suppression). It passes.
12. **P3D leftovers**: `ImportApiTest` platform list, design-gallery `tsc` and gofmt in `supabase_test.go` are all resolved (the gates are green). P3B3's lint leftovers too (0 issues).
13. **Found by the gates**:
    - **Bucket services in config files**. The exporter wrote `kind: bucket`, which the schema and `StageConfigFile` refused, so an exported project with a Bucket service couldn't be applied back. The schema has `bucket` and `buckets` now. The validator requires `buckets` for a new one and refuses duplicates. Stage creates the service (`StorageEngines::source`) and `applyBuckets` adds buckets and follows `public`, never deleting (a left-out bucket stays, with a note). The exporter writes them. Tests: `ConfigFileTest`, 2 new (create, export round trip unchanged, grow, never delete, errors). docs/18 and the site's config-as-code page are updated. This closes P3B3's config-as-code gap.
    - **Dev Postgres "out of shared memory"** during `make test-dashboard`, when the 4 worker DBs were fresh: 4 workers × `migrate:fresh` on about 150 tables overflowed the default `max_locks_per_transaction` 64. `dev/compose.yml` sets 256 (docs/11 §6), and the dev Postgres container was recreated with its volume kept.
14. **Found in the screenshots** (§5): the Docker host tile showed a "DH" monogram (it now uses Docker's mark), the volume confirm said "on Docker host first" (now "on the server"), and bucket and volume rows hid their progress and result ("1,204 of 3,890 files", "212 files copied, 18.4 MB."): `run-view.tsx` `rowLine`.

## 3. Install scenario: Docker host on the same server

`deploy/test/e2e-docker-host.sh`, `make test-install-docker-host` (heavy lock, shellchecked by `lint-deploy`).

- **Setup**: a dind VPS runs a plain Compose project `shop` (busybox app with `DATABASE_URL`/`REDIS_URL`, Postgres 17 with 25 customers and 120 orders, Redis 7 with 12 keys, a volume `shop_uploads` with 3 files, owners and modes) and a stand-in proxy container on 80/443.
- **Install and switch on**: `install.sh --side-by-side`, launchroomd behind dockerd-guard, firewall applied. `./launchroom host-inspection on --volumes`: `hostInspection`, `importRelay` and `foreignVolumeCopy` announced. Connecting before the switch is refused with the command.
- **Import** through the dashboard's Actions: `ConnectDockerHost`, `SaveImportChoices`, `AnswerImportQuestion` and `StartImportRun`. Docker hosts have no public API yet (P3B1), so this is the web flow's code path, not HTTP.
  - The host_inspection task reads 2 projects, launchroom's own containers left out.
  - The plan has Postgres and Redis on `same_host` and the volume as `copy_from_server` (name typed).
  - The foreign app is stopped, then Start.
- **Result**: the run finished in 188 s (173 s in the first run).
  - customers 25, orders 120, through the relay.
  - 12 keys, `cart:7` = `items-7`, through the relay.
  - The 3 files with identical sha256, owner and mode.
  - `shop_uploads` unchanged and without launchroom labels, no foreign-read helper left, the foreign db and cache still running.
- **Switch**: the proxy stops, launchroomd reports 80/443 free, Switch now, the signed check passes, `https://test.localhost/up` answers 200 on 443.
- **Run times**: the first run failed only at its own assertion step: imported services keep the container's name (`shop-db-1`), and the script looked for `db`. The data was verified by hand at that moment and was correct. The fixed script then **PASSED end to end** (`SKIP_BUILD=1`, about 12 min).

## 4. Supabase e2e (dev, run alone)

`make up-import-replay up-import-supabase`. Run `irn_01M98SD07CXPE2CNAH9K79P5KN`, project `e2e-supabase`.

- **Connect**: a Supabase source with a dev token. Discovery found `acme-backend`.
- **Answers**:
  - SMTP pass and GitHub secret: leave empty.
  - The Storage bucket: keep at source. Its files sit behind the real `*.storage.supabase.co` S3 endpoint, which the replay doesn't serve.
- **Run**: the template's 8 services were active on the first deploy (start order, §2.6), then the restore: "3 tables copied, 11.5 MB", finished about 3 min after Start.
- **Through the imported gateway** (`supabase-production.e2e-supabase.localhost`) with the fixture anon key:
  - `POST /auth/v1/token` as ada@example.com / Dev-supa-pass-1 gives an access token.
  - `GET /rest/v1/todos` as ada returns **3 rows**: "Write the analytical engine notes", "Send Bernoulli numbers to Babbage", "Order punched cards".
  - As anon: 0 rows (RLS). Published notes as anon: 2 rows.
  - `GET /storage/v1/bucket` (service_role) shows `avatars` from the restored rows.
- **V7 (storage-api REST path)**: holds. Writing `avatars/6f1c…/avatar.png` over the restored `storage.objects` row keeps its id (`cca12a01-…`), gets a version and is served (200, the bytes written). My first try returned 500 because I had first written a stray object named like the folder, which made a file where storage-api's file backend needs a directory. That was a test artifact, deleted and retried cleanly. **Not verified**: the S3 protocol path (`/storage/v1/s3` with `S3_PROTOCOL_ACCESS_KEY_ID`), which an object_copy would use.
- Stopped afterwards with `make dev-clean` (it runs `down-dev-extras`) and removed through launchroom.

## 5. Screenshots

`dev/screenshots/imports-p3-int/` (git-ignored), desktop light/dark and phone, 39 files. Driver `shots.py` and `lib.py`.

- **New gallery section** `/dev/design#imports-p3` (`features/design-gallery/imports-p3-states.tsx`):
  - Docker host with the switch off and on.
  - The switch card: ports held, ports free, switched.
  - Add a Bucket service.
  - A run with a same-server volume and two buckets.
  - The same-host volume confirm.
  - The final copy, measured and running behind the maintenance page.
- **Live pages**: the source list, the Docker host form, the Supabase run (done) and its canvas.
- All were looked at. The three fixes in §2.14 came from them and were shot again.

## 6. Full gates (sequential, heavy lock)

| Gate | Result | Time |
|---|---|---|
| `make lint` | pass after `vp check --fix` on 4 files (formatting) | 56 s |
| `make test-dashboard` | pass: 5340 passed, 8 skipped (runs 1 and 2 found §2.13) | 215 s |
| `make test-daemon` | pass, 58 packages | 73 s |
| `make lint-daemon` | 0 issues | 3 s (cached) |
| integration `ITEST=int-p3` | pass, 93 tests (incl. TestSupabaseImport, TestRedisImport*, TestSameHost*, TestObjectCopy*, TestParallelPostgresCopy, TestHostInspection, TestFirewall*), nothing left behind | 2876 s (48 min) |
| `make test-cli` | pass | 12 s |
| `make lint-cli` | 0 issues | 5 s |
| `make lint-site` | pass | 7 s |
| `make lint-deploy` | pass | 16 s |
| `make test-install` | pass (images rebuilt with the final code) | 593 s |
| `make test-install-side-by-side` | pass (`SKIP_BUILD=1`) | 283 s |
| `make test-install-docker-host` | pass (`SKIP_BUILD=1`, final images; import finished in 176 s) | 469 s |

## 7. Unverified

- Supabase Storage through its S3 protocol endpoint (V7 S3 half). Real Supabase, Fly, Upstash and Heroku accounts (unchanged from the workstreams).
- The certificate knock against a real CA after a real switch. Unit-tested with a TLS listener; the side-by-side e2e has no ACME CA.
- `StartOrder` with a long dependency cycle relies on the 10-minute cap. Only a direct cycle is skipped.
- The Docker host import over HTTP (web routes) rather than the Actions. Docker hosts still have no public API or CLI (P3B1 gap).
- MongoDB through the relay, swarm tasks through docker_gwbridge, the "container started during the copy" race (P3B4, unchanged).
- Easypanel's proxy steps (P3B2, unchanged).

## 8. Clean-up and state

- `make dev-clean` (twice: before the gates and at the end) removed `e2e-supabase`, the import runs and sources, and the test DB `launchroom_test_int`. `make down-dev-extras` stopped the replay server, the Supabase source db and the other import sources (state kept; they were already there).
- Every e2e VPS (`launchroom-dev-e2e-dh-vps`, the install and side-by-side VPSes) and the ITEST project `int-p3` were removed by their scripts. `launchroom-dev-e2e-{dashboard,daemon,caddy}:test` stay for `SKIP_BUILD` reuse.
- `make dev-status` at the end: 17.8 % total CPU idle, no optional parts running, heavy lock free, 5 test databases (146 MB, `launchroom_test` and its workers), dev DB 822 MB. Fake server: 16 containers, 12 images (4.5 GB), BuildKit cache 0. launchroom-dev disk: 15 images (12.1 GB), 34 volumes (50.5 GB), build cache 29.5 GB.
- Tree: no secrets, logs, screenshots or state files outside ignored paths (`dev/screenshots/` is ignored). The untracked `tests/Fixtures/imports/{fly,supabase}/secrets*.json` are the workstreams' documented fake fixtures. New tracked files of this pass: `deploy/test/e2e-docker-host.sh`, `dashboard/app/Queries/StartOrder.php`, `dashboard/resources/js/features/design-gallery/imports-p3-states.tsx`, `dashboard/tests/Unit/Queries/ImportCopyProgressTest.php`, this file.
- To commit together: `make gen-*` outputs (`generated.d.ts`, `openapi.json`, `enums_gen.go`, `protocol/schema`, `site/public/schema`, including `launchroom.v1.json`).
