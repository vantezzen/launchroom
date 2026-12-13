# h-int: integration pass of the cloud round (INT)

Workstreams merged: CF (D147), DBU (D148), ST (D149), BK (D150), ND (D151); R56 to R58 in docs/09 (CF amended R42). No new decision number: the fixes below are recorded inside D147, D150 and docs/11, 14, 16, 22.

## 1. Regeneration and consistency

- `make gen-protocol` (26 schemas, site copies synced), `make gen-types`, `make gen-openapi`, `make gen-cli`: run, outputs current. Dev DB: every migration of the round had run (`migrate` had nothing to do). `make dev-daemon` rebuilt launchroomd on server-1.
- D147 to D151 and R56 to R58: one entry each in docs/README.md and docs/09, unique, and every citing doc, PHP and Go comment cites the right topic (grep of each number against its topic words: no mismatch).
- Shared files (route spec, Caddy render, NodeState, report features, canvas, settings): no merge conflict found; the one real overlap was three queries of the same edges in `ServiceSettings` (below). Contract and Arch tests green (208).

## 2. Fixes (root cause, regression test)

| Fix | Root cause | Test |
|---|---|---|
| `CanvasQueryBudgetTest` settings 82 > 81 | CF's `rateLimitUpdate` queried the team's approved edges, next to `EdgeAddresses::records()` (reachable edges, for DNS records) and ND's `$teamEdges` (reachable edges again). The settings panel now loads the approved edges once; the reachable ones are filtered in PHP and `EdgeAddresses::recordsOf()` builds the records from them. 80 queries; budget lowered from 81 to 80 (DBU's +1 hold source is the only justified new query of the round). | `tests/Feature/Canvas/CanvasQueryBudgetTest.php` (budget 80) |
| Rate-limit counts missing on the team Security page (CF gap) | Only `ServiceFirewall` summed `rate_limited`/`rate_detected`. `SecurityOverview::requests()` now returns requests, limited and detected from one sum (no extra query); `SecuritySummaryData.rateLimited/rateDetected`; one line in the Security page's Web firewall section, in the page's range and scope, only when there were any. docs/22 §6.8, D147, site web-firewall.mdx. | `tests/Feature/Metrics/RequestMetricsTest.php` (rate limit case asserts `/security/-/data` 22/5) |
| An external bucket (D150) broke server moves | The move planner moves the volume a bucket at a provider leaves behind (kind `files`); after the import `AdvanceServerMoves` redeployed it, and `DeploymentFactory::assertRunsSomething` threw `DomainRuleViolation` inside the move tick: the item stayed in Importing forever. `AttemptRedeploy` now refuses ("Its files live at Cloudflare R2, so nothing of it runs on a server.") for every caller; a move finishes such an item without a deployment ("Its files live at Cloudflare R2. The volume it left on droplet is on netcup now."), and a rollback only puts the volume back. docs/14 §16. | `tests/Feature/Moves/ServerMoveTest.php` ("a bucket whose files live at a provider …") |
| apps e2e: Laravel apps 500 (SQLite) | `launchroom:dev:deploy-app` always connected the database in URL style; Laravel reads `DB_CONNECTION`, so the app ran on a missing SQLite file. New `--connection-style` option; cases set `DB_STYLE=laravel` like the import picks it (`dev/apps-e2e/lib.sh`). | `make test-apps APPS=laravel13-react`: 12 of 13 checks pass (was 2) |
| GitHub Action examples at `@v0.2.0` (no such tag) | The release commit only bumps `VERSION`; nothing moved the docs. Examples now `@v0.1.6`; `check-pins.sh` (`make lint-deploy`, CI) fails when `deploy/actions/launchroom/action.yml`, deploy-from-ci.mdx or preview-in-ci.mdx name another tag than `v$(VERSION)` for a final VERSION (prereleases leave them). docs/11, docs/16 §6. | checked with VERSION 0.1.7 (fails, names the three files) and 0.1.7-rc.1 (passes) |

## 3. Verification

- **Forwarded headers, PHP (FrankenPHP), SvelteKit, Django** (`make test-apps APPS="laravel13-react sveltekit-node django-startproject"`, second run after the harness fix: 27 pass, 4 fail, 3 todo; 8:18 min). New D147 assertions in the cases (`cf_visitor`, `value_of` in `dev/apps-e2e/lib.sh`; Django's probe reports `forwardedFor`):
  - without a Cloudflare range: Laravel `request()->ip()`, SvelteKit `getClientAddress()` and Django's `X-Forwarded-For` are the visitor (not the edge), and neither a forged `CF-Connecting-IP` nor a forged `X-Forwarded-For` gets through; `request()->secure()`/`is_secure()` stay true with a forged `X-Forwarded-Proto: http`; Laravel `config('app.url')`, `Storage::url()`, login POST (CSRF) pass.
  - with a fake Cloudflare range (server-1 recreated with `LR_DEV_CLOUDFLARE_IPS=192.168.147.1/32`, new knob in `dev/compose.server.yml`, `LR_E2E_CLOUDFLARE=1`): all three apps see `203.0.113.77` from `CF-Connecting-IP`, the forged XFF ignored; server-1 then back to the default and the negative check passed again.
  - Remaining failures, not caused by this round: `laravel13-react` duplicate-route branch fails in `npm run build` (fixture branch); `sveltekit-node` pr-1 preview was stopped by launchroom before healthy (exit 143) in run 2 only (passed in run 1); `django-startproject` admin login 500 (`OperationalError`: SQLite with no migrations, G62 todo) and admin CSS 404 (no `collectstatic` in a plain startproject).
- **Static volume through install and update**: `deploy/test/e2e-install.sh` now checks `lr-system-static` mounted read-only in Caddy and `edgeStatic` announced (passed); `deploy/test/e2e-update.sh` builds 1.0.0 from compose files without the static volume and checks that the update to 1.1.0 creates the volume, Caddy mounts it read-only and launchroomd announces `edgeStatic` (result in §5).
- **Static site in a protected environment/preview**: Pest `StaticSiteFlowTest` "a static site of a protected environment …" (domain and immutable URL carry `protection` with the exception, no upstreams) and Go `TestStaticSiteBehindProtection` (forward auth before `file_server`, exception kept, a refused forward-auth target serves no file). No e2e.
- **External bucket: hibernation and server moves** (decision: it has no workload, so nothing hibernates, wakes or deploys; a move carries the volume it left behind and starts nothing): `ServerMoveTest` case plus the `AttemptRedeploy` refusal; hibernation needs no code (groups come from placements). docs/14 §16.
- **Multi-edge static rollout**: not run (up-multi with two edges and a dind rebuild is a heavy step; the "every online edge before the switch" rule stays covered by `StaticSiteFlowTest` only).

## 4. Changelog and screenshots

- Posts (date 2026-12-13): `site/content/changelog/cloudflare-and-rate-limits.mdx` (D147), `database-upgrades.mdx` (D148; DBU's measured 51,234 rows and about 44 s of stopped apps), `static-sites.mdx` (D149; `<Comparison>` with ST's numbers only: 1 → 0 app containers, 512 → 0 MB reserved, no speed claim), `bucket-files-at-a-provider.mdx` (D150). ND's `public-server-in-front.mdx` kept.
- Screenshots at 2x, light and dark (screenshot fork, scripts and raw files in git-ignored `dev/screenshots/int-cloud/`): the 21 earlier 1x ids retaken, `domain-routing`, `bucket-add` and `ray-blocked` from live pages (a real blocked request through the dev edge), `add-database-mariadb` now with dark; new `domain-rate-limit`, `domain-through-cloudflare` (the domain's DNS check row set to Cloudflare in the dev DB), `database-upgrade-review`, `static-site-node`, `bucket-where-files-live` (a real backing on the dev S3, its row then relabelled R2 in the dev DB). No `scale: 1` entries remain. `hibernation-wake-screen` is the dashboard's wake-screen preview, not the live page (the dev server wakes in under a second).

## 5. Gates (strictly sequential, 2026-12-13)

| Gate | Result | Time |
|---|---|---|
| `make lint` | pass (re-run; first run stopped on Pint in BK's `BucketBackingTest.php` and `ImportPlannerBucketsTest.php`, fixed with Pint) | 57 s |
| `make test-dashboard` | pass: 5443 passed, 8 skipped (re-run; first run stopped on the same Pint issue) | 217 s |
| `make test-daemon` | pass | 79 s |
| `make lint-daemon` | pass | 12 s |
| `make test-daemon-integration ITEST=int-cloud` | pass | 47 min |
| `make test-cli` / `make lint-cli` | pass | 15 s / 4 s |
| `make lint-site` | pass | 8 s |
| `make lint-deploy` | pass (includes the new action-version check) | 16 s |
| `make test-caddy-module` / `make lint-caddy-module` | pass (lrtrace, lrwake, lrratelimit) | 21 s / 2 s |
| `make test-install` | pass, with the new static volume check | 9 min |
| `make test-update` | pass (re-run; first run failed in my new 1.0.0 compose stripping, which left a 4-line volume block half removed; fixed to drop the whole indented block) | 10.5 min |
| `make test-install-side-by-side` | pass | 4 min |
| `make test-install-docker-host` | pass | 7.5 min |

## 6. Unverified

- A multi-edge static rollout (up-multi); a real VPS plus home box for D151; real R2/S3/B2/Hetzner providers for D150; MySQL 9.7 apps end to end; what Cloudflare Workers send as their address (CF).
- The static-site speed graph: ST's TTFB was within noise; the changelog claims memory and containers only.
- apps e2e failures left as they are (see §3): laravel13-react duplicate-route build, a one-off sveltekit-node preview stop, Django admin login/CSS on a plain startproject.
- `hibernation-wake-screen` screenshot is the dashboard preview, not the live edge page.

## 7. End state

- `make dev-clean` and `make down-dev-extras` run; no e2e projects left; no optional parts running.
- `make dev-status`: core stack only, about 7 % of one core; server-1 3 system containers; 5 test databases (149 MB); dev DB 564 MB; heavy lock free.
- Tree: no `.env`, logs, dumps or helper folders added; screenshot scripts and raw captures live in the git-ignored `dev/screenshots/int-cloud/`. Nothing committed (git untouched).

## Actions on Docker objects not created by INT (reported to the lead)

- `launchroom-dev-server-1-1` was recreated twice by INT (`compose.sh up -d server-1`), once with `LR_DEV_CLOUDFLARE_IPS=192.168.147.1/32` to check the fake Cloudflare range, then back to the default; it now runs with an empty `LR_CLOUDFLARE_IPS`. Its workloads restarted from their volumes.
- The screenshot fork ran `make caddy-image-pin` and `make up`: the git-ignored `dev/.env` now pins the locally built launchroom-caddy with the rate-limit module, and the core stack was re-applied with it. Revert by removing the pin from `dev/.env` and running `make up` if unwanted.
- The fork's `make dev-clean` deleted every project in the dev dashboard; the audit log lists only `e2e-*` and `apps-*` projects (no owner projects existed in the dev DB that day). It also pruned unused images and build cache records as the target does.
- The fork killed only its own hung `tinker` processes (`pkill -f "tinker storage/int-shots"`).
