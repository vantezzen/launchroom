# h-int: integration of the 2026-12-next round

INT pass over CR (D152, D153), DJ (D154), NC (D155), DNS (D156), IN (D157), BP (D158), EX (D159), BS (D160), MS (D161), EX2 (D162). Nothing was committed. One new decision: **D163** (PHP version, owner decision).

## 1. Regeneration, migrations, decision log

- `make gen-protocol`, `gen-types`, `gen-openapi`, `gen-cli`, `gen-installers` run (and again after the API change below); site schema copies synced (`site/public/schema/launchroom.v1.json` is a byte copy of the dashboard's).
- Dev DB: nothing pending (BP's `add_bot_check` had been applied in the meantime); all five round migrations show Ran.
- `make dev-daemon` (twice, the second after the PHP change), `make restart-workers`.
- Dev Caddy: the edge ran a Caddy without `lr_bot_check`. Rebuilt `make caddy-image` from the tree, `caddy-image-load`, `caddy-image-pin`, `make up`: server-1's `lr-system-caddy` now runs `launchroom-dev-caddy@sha256:2f164043…` (label `io.vantezzen.launchroom.botcheck=1`), and the server announces `botCheck`, `meilisearch`, `bucketMirror`.
- Decision numbers: D152–D162 are unique and in order; D163 added. docs/09 had **R60 before R59**: swapped; R59 (D158), R60 (D159, D162), R61 (D160) are cited correctly from README and docs/06.
- Shared-file conflicts: none left broken. What surfaced was integration fallout, all fixed below: the `launchroom.json` schema had lost the `next-cache` style when EX/EX2 rewrote it; `OpenAlerts`/`TeamActivity` didn't know BS's alert rule; Pint/Rector/vp-fmt issues in DNS and EX2 files.

## 2. Carry-over, each fixed with a regression test

- **DNS routes authorization (security)**: `dns/plan` and `dns/apply` did authorize, but inside a private helper the route-coverage guard can't see, so the by-construction rule wasn't checkable. `DnsSetupController` now calls `Gate::authorize('use', $connection)` in each action; the per-domain `update` check and the team-scoped lookup stay. The policy matrix test now also covers `apply` for developer/viewer (403, no Cloudflare batch) and someone outside the team (404). `RouteCoverageTest` green.
- **`ProjectPolicy::moveExternal`** (and `ServiceInstancePolicy::manageExternal`) added to `tests/Feature/Projects/PolicyMatrixTest.php` (own team per role, other team denied).
- **`CanvasQueryBudgetTest` +1**: it was BS. `CanvasGraph` eager-loaded `bucketStandby.server` and `bucketStandby.failedOverFrom` for every instance (one query even without buckets; canvas and the panel tabs that build the canvas). Now loaded only for Bucket instances; budgets back at 52/62/81 without a bump. Bucket standby tests green.
- **`ServerMoveTest` bucket-at-a-provider**: the assertion compared `created_at >=` (second-granular) and counted the pre-move deploy from the same second. It now compares deployment ids.
- **`ProjectsTest`**: expects D152's message ("Workers run the image of an app service").
- **`ConfigFileValidatorTest`**: the kind enum expectation now includes `external`; the real bug was the schema's connection `style` enum missing `next-cache`, `api`, `smtp` (added to both copies, docs/18 and the site's config-as-code page). The cron `of` description now says an app or image. Rector's unused import in `ImportPlanner.php` was already gone.
- **Meilisearch fails closed**: `Placer::plan` refuses a Meilisearch on a server without the `meilisearch` feature ("Meilisearch needs a newer version of launchroom on <server>. Update launchroom on the server, then deploy again."). docs/04 §10. Test: `tests/Feature/Databases/MeilisearchServiceTest.php`.
- **Meilisearch master key changed by hand**: `VariableStore::updateValue` now evaluates the signed rows of the changed variable again (`regenerateSigned`, same service, environments the signing row covers; JWTs of the Supabase template too). A derived row replaced by hand has no generator and stays. docs/06 §3.1. Test in the same file.
- **PHP decision (D163)**: `build/phpversion.go`. The newest of PHP 8.2–8.5 (`frankenPHPMinors`) that `require.php` allows and, when one fits both, that every locked package allows. Railpack reads the version only from `composer.json`, so launchroomd writes it into `require.php` for planning (through `os.Root`, never a symlink) and restores the file; the build copies the original. The plan says "Uses PHP 8.5, the newest version launchroom builds on that composer.json allows (^8.1)" or names the locked package that capped it. A constraint with no supported version fails with a configuration message; unreadable syntax keeps Railpack's choice and the old lock floor. Why not 8.6: FrankenPHP has 8.6.0 images (checked on Docker Hub), but a .0 release often lacks PECL builds; add it to the list when extensions catch up. Tests: `phpversion_test.go` (constraint table, choice incl. lock caps, restore, symlink refused), `phpdeps_test.go` (newest for `^8.1`, capped by lock, unsupported `^7.4`). docs/04 §3.1, site PHP/Laravel pages. **Owner check**: every PHP app with `^8.2` now builds on 8.5 at its next build (that is the decision as worded).
- **`make test-apps APPS=laravel10-stock`: PASS 4/4** (PHP 8.5). It first failed at the release: stock Laravel 10 defaults to MySQL, and the case deployed it without a database (hidden while planning failed). The case now connects a database like the Laravel 12 case (`DATABASE=1`, `DB_STYLE=laravel`).
- **Cron run pairing, verified in dev**: `e2e-cron` (nginx image + a per-minute cron of it, deployed after `make dev-daemon`): runs 83–85 each one row with start, end and exit 0. Panel screenshot retaken (`dev/screenshots/int-2026-12/desk-cron-panel.png`, five "succeeded" rows, no "still running").
- **"Add a cron" in the node menu**: app nodes get "Add a worker…" and "Add a cron…", image nodes "Add a cron…" (`processAdds`, vitest); the Add sheet opens with that node preselected (`openAddService({choice, parent})`). Schedule settings now say "Starts the command in a new container of the image <parent> runs." Screenshots looked at.
- **CPU hint clock**: a miss keeps the finding (and `since`) for 30 minutes after the last holding evaluation while the service runs with the same replicas (`EvaluateReplicaHints::GRACE_MINUTES`); stop, removal or a replica change clears at the next evaluation. Tests: one quiet check keeps `since`, a later hold continues it, clearing after the grace, stopping clears at once. docs/15 §2.5.
- **CPU hint in the API and CLI**: `ServiceResource.replicaHint` (`ApiReplicaHintData`: title, detail, replicas, since; same visibility as the dashboard), OpenAPI and CLI enums regenerated, `launchroom status` prints it under the table. Tests: Pest (API shows it, dismissed hides it), CLI `TestLinkAndStatus`, `TestModelsMatchOpenAPI`.
- **Next preset version bump: not needed** (recorded in D155): without `LAUNCHROOM_NEXT_CACHE` the adapter and the preset change nothing, and an app that gets the cache gets it as a build-affecting build variable, which rebuilds that app anyway; a bump would rebuild every Next.js app for an identical image.
- **`next-cache` row** in dev/fixtures/README.md.
- **NC's unbuilt design items**: built the **32 MB cache for previews** (`NextCache::PREVIEW_MEMORY_MB`, 64 MB container; tested in `NextCacheTest`, docs/04, site). Not built, for the owner: "Shared cache: off" kept after Discard, a "Remove" offer at one replica, filling the cache from the build output.
- **BS popover**: the confirm popovers in callouts used the default `align="end"` under a left-aligned button, so they hung left over the sidebar on any page. Both callout popovers ("Use the copy", "Delete them on the copy too") now `align="start"`; screenshot looked at.
- Not done: BS end to end with two dev servers, MS server move end to end (both covered by integration tests only). IN's notes (helper script untouched, pty harness not committed) stand as follow-ups.

## Found on the way (fixed)

- **External services injected blank optional values**: a webhook secret or Sentry auth token left empty reached the app as `STRIPE_WEBHOOK_SECRET=` (seen in the dev e2e), which overrides a framework's own default (Laravel's `env('X', $default)` returns ""). `SpecVariableResolver::withoutBlankExternalValues` leaves out connection-injected variables (and processes' inherited copies) that only reference a blank external value. Test in `ExternalServiceTest`; re-verified in dev.
- **`OpenAlerts::label` and `TeamActivity::topic` had no arm for `AlertRule::BucketCopy`**: an `UnhandledMatchError` on Needs you and Activity once a bucket copy alert fires. Fixed; new `AlertRuleCoverageTest` runs every rule through both.
- DNS: PHPStan (`array_values` on lists, `verified_at` type), Pint and Rector in `DnsSetupOffers.php`. EX2: the 44 preset YAML files and both schemas weren't vp-formatted (`make lint` failed); formatted, catalog tests unchanged.

## 3. End to end in the dev stack (one at a time, all `e2e-*` projects deleted)

- **Bot protection** (`e2e-bot`, node-hello + custom domain, Bot protection On with `/health` excluded, through `UpdateDomainRouting`): a browser request (Safari UA, `Accept: text/html`) gets "Checking your browser", 200, `cache-control: no-store`, `x-robots-tag: noindex, nofollow`; curl gets the app (200); `/health` and `robots.txt` pass; the generated host has no check. Dev can't get a certificate for a made-up public name (Let's Encrypt staging refuses it, and the edge retried), so requests used the generated host's TLS name with the custom `Host` header. Solving in a real browser was covered by BP's integration and Playwright runs.
- **External service move** (`e2e-outside`: web with `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, `SENTRY_DSN`): Stripe and Sentry suggested; the canvas prop holds names only; moving created two external nodes with connections (style `api`) and reference rows; the Stripe check ran ("Stripe refused the key" for the fake key, save not refused), Sentry "not checked"; the deployed container gets the values (and, after the fix above, no blank ones).
- **Meilisearch backup + restore** (`e2e-meili`, dev backup S3 started and stopped): 3 documents, manual backup succeeded (3 KB dump), index deleted, in-place restore succeeded, 3 documents and search back; launchroom's search key searches (200) and can't write (403).
- **`make test-next-cache`**: all five steps ok.
- **Cron pairing**: see above.

## 4. Changelog (site/content/changelog, all dated 2026-12-13)

- New: `crons-for-image-services`, `replica-hint`, `set-up-dns`, `installer`, `django-and-php-apps` (Django fixes, PHP decision, SvelteKit start; no lead image).
- Merged `outside-services-in-variables` into `external-services` (one post: nodes, detection, 44 presets, names, checks, previews, blank optional values).
- Corrected: Next.js cache (32 MB in previews), Meilisearch (master key follows, old servers refuse), bucket copy ("confirmation", not a dialog). Bot protection checked against the code and the e2e, unchanged.
- New screenshots (2x, light and dark, imported with `scripts/import-screenshots.mjs`): `image-cron` and `replica-hint` (real dev pages from CR's runs), `set-up-dns` (design gallery, retaken at 2x). `make lint-site` green.

## 5. Gates

All run once, strictly one after another; failures fixed at the root and re-run.

| Gate | Result |
|---|---|
| `make lint` (dashboard, launchroomd, deploy, workflows) | pass, after fixing DNS Pint/PHPStan, the two `BucketCopy` match arms and EX2's unformatted YAML/schemas |
| `make test-dashboard` | pass: 5724 passed, 8 skipped (first run stopped at Rector in `DnsSetupOffers.php`, fixed) |
| `make test-daemon` | pass (60 packages) |
| `make lint-daemon` | 0 issues |
| `make test-daemon-integration ITEST=int-next` | pass: 103 passed, 6 skipped (rootless, helper processes, perf benchmarks) |
| `make test-cli`, `make lint-cli` | pass, 0 issues |
| `make lint-site` | pass |
| `make lint-deploy` | pass |
| `make test-caddy-module`, `make lint-caddy-module` | pass, 0 issues |
| `make test-install` | PASS (fresh install, routing, enrollment, re-run, dashboard domain, backup, wipe, restore, uninstall) |
| `make test-update` | PASS |
| `make test-install-side-by-side` | PASS |
| `make test-install-docker-host` | PASS |
| `make test-apps` (django-env-settings, django-gunicorn23, django-startproject, laravel10-stock, laravel12-filament, laravel13-react, sveltekit-auto, sveltekit-node) | 54 PASS, 0 FAIL |
| `make test-next-cache` | all steps ok |

## 6. Cleanup

- `make dev-clean`: no e2e projects or imports left (all `e2e-*` projects were also deleted through `DeleteProject` right after each check), dangling images removed, build cache records pruned (45.7 GB to 37.5 GB). `launchroom_test_int` dropped. The five `launchroom_test*` databases left are the default test DB and its full-run workers (kept by design).
- `make down-dev-extras`: nothing optional running (the backups S3 I started for the Meilisearch check is stopped).
- `make dev-status` at the end: core stack only, about 2.4 % of one core; server-1 with its 3 system containers; heavy lock free.
- Docker objects or processes I didn't create: none touched. `make dev-clean` removed dangling images and launchroom build cache records by its own rules. The orphan warning about `launchroom-dev-server-2-1`/`launchroom-dev-headscale-1` (stopped containers from an earlier `up-multi`) was left alone.
- Dev state changed on purpose: `dev/.env` (git-ignored) now pins the rebuilt dev Caddy with the bot-check module; server-1 runs the launchroomd built from the final tree.
- Tree check: no secrets or local files in the untracked set. Fixture Django settings carry Django's generated `django-insecure-…` keys (as every fixture does). `docs/notes/2026-12-next/h-in-install.cast` is 1.2 MB with a redacted, fake setup token; drop it before committing if the size matters. Scratch scripts live in the session scratchpad; screenshots and their scripts in `dev/screenshots/int-2026-12/` (git-ignored).
- Changelog posts are dated 2026-12-13, the round's date, like the drafts (the integration ran past midnight).
