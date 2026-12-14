# h-dj: Django fixes and the two app test failures (DJ, wave A, items 1 and 2)

Decision: **D154** (docs/README.md; D152 and D153 were taken by CR while this ran). Follow-up sentence added to D132.

## 1. Django (item 1)

| Problem | Root cause | Fix |
|---|---|---|
| Stock `startproject`: admin login 500 (`OperationalError`) | `migrate` ran only as the release command, in its own container; the app's SQLite file (app root, no volume) never got tables | `start-migrations` (settings use `sqlite3`): start command `python manage.py migrate --noinput && exec <server>`. The release migration stays for every database (Rails precedent: `db:prepare` at release and start). With a volume the release migrates the kept file (releases mount the service's own volumes) and the start is a no-op; a service with a volume runs one replica that stops before its successor starts, so two starts never migrate one file |
| Admin CSS 404 | No `STATIC_ROOT`, no whitenoise in stock settings | Through the D88 settings shim: `static-root` sets `STATIC_ROOT=/app/.launchroom/static` only when the settings have none (`LAUNCHROOM_STATIC_ROOT`), collectstatic at build with the same shim (`PlanPatch.BuildFiles`, variables on the command line). `whitenoise` now applies whenever the settings don't mention it and installs pinned whitenoise 6.12.0 (`installPinned`, shared with gunicorn) when the dependencies don't list it. Dockerfile builds unchanged (warnings) |
| gunicorn < 25 crashes on start | `FORWARDED_ALLOW_IPS ← TRUSTED_PROXY_CIDRS` (`<gw>/32,100.64.0.0/10`); gunicorn reads CIDRs only from 25 | Facts `PythonSpecs` (requirements, pyproject PEP 621 and poetry, Pipfile) and `PythonLocked` (uv.lock, poetry.lock, Pipfile.lock), `Facts.PythonBelow(pkg, major, minor)` (lock first, else the specifier's upper bound: `==`, `<`, `<=`, `~=`, `==X.*`, poetry `^`/`~`/bare). gunicorn < 25 or uvicorn < 0.30 → new alias source `TRUSTED_PROXY_ADDRESSES`: gateway address plus the mesh IPs of the team's approved edges (`SystemVariables::edgeAddresses`), plain addresses. `*` rejected: containers of the same environment reach the app over the bridge (docs/05 §1) |
| Found on the way: `django-env-settings` build failed (`ImproperlyConfigured: Set the DJANGO_SECRET_KEY`) | collectstatic at build imports settings that read runtime-only values | collectstatic gets `NAME=${NAME:-placeholder}` for the `SECRET_KEY` variable and a database URL read with no default (`env.db("…")`), command line only, a build-time variable wins |

Protocol: `EnvAliasSource.TRUSTED_PROXY_ADDRESSES` (Go `state.AliasTrustedProxyAddresses`, PHP enum + `needsSubnet()`), CHANGELOG entry, `make gen-protocol` (site copies synced) and `make gen-types` run. Django preset version 5, python-web 4 (build recipe `django5 python-web4`, so Python images rebuild on their next deploy).

Fixture `django-gunicorn23` (recipe `dev/apps-e2e/gen/django-gunicorn23.sh`, pin `LR_FIXTURE_GUNICORN_OLD=23.0.0`, generated with `make fixture-gen`; probe branch reports gunicorn's `wsgi.url_scheme`) and case `dev/apps-e2e/cases/django-gunicorn23.sh`. Running container: `FORWARDED_ALLOW_IPS=10.231.11.1,100.64.0.1`.

## 2. App test failures (item 2)

- **Laravel duplicate-route** (root cause found, reproduced): the branch was on `laravel13-react`, whose Wayfinder Vite plugin generates `resources/js/routes/index.ts` with one export per route name; two routes named `about` give `Identifier 'about' has already been declared` and `npm run build` fails on any machine. Not a launchroom bug: the fixture tested an app nobody can build. The branch moved to `laravel12-filament` (no Wayfinder; `route:cache` still refuses duplicate names); the G64 check moved with it and also asserts `/about-us` answers 200 uncached. (First tried `laravel10-stock`, which can't deploy at all today, see §5.) Moving it surfaced a harness bug: `open_preview` derived the preview host from `$HOST`, which `deploy_branch` inside `check_main` overwrites; it now uses `$APP`.
- **SvelteKit exit 143**: real, not a flake, see §4.

## 3. Verification

- `make test-daemon PKG=./internal/build/...` pass; `make lint-daemon PKG=./internal/build/...` and `./internal/state/...` 0 issues.
- New Go tests: `TestDjangoStockProject`, `TestTrustProxyAddressesForOldServers` (17 manifest/lock cases plus old uvicorn), `TestCollectstaticPlaceholders`; existing Django/whitenoise tests updated.
- `make check-dashboard` (EnvAliasSource, SystemVariables, EffectiveDeploy, ServiceVariablesView, DevStatusCommand, Grammar, EnvAliasesTest with two new tests) green; `tests/Feature/Contract` 173 pass.
- `make lint-deploy`, `make lint-site`, shellcheck of the touched harness files: pass.
- `make test-daemon PKG=./internal/reconcile/...` pass (new `TestReplacementIsNotAnExit`), `make lint-daemon` reconcile 0 issues.
- apps e2e, final code (`make dev-daemon` each time): run A `django-env-settings django-startproject django-gunicorn23 laravel10-stock laravel13-react sveltekit-node sveltekit-auto`: Django cases, laravel13-react (16 checks) and sveltekit-auto all pass; sveltekit-node failed main deploy ("exited with code 0 before it became healthy", which led to §4), laravel10-stock can't plan (§5). Run B after the §4 fix: `sveltekit-node` twice (8/8 each, main and pr-1 preview), `django-startproject` 10/10, `laravel12-filament` duplicate-route pass; its preview check failed on the harness bug above, then 5/5 after the fix. Every Django case green: django-startproject 10 pass (login POST, admin CSS), django-gunicorn23 6 pass (gunicorn 23 starts, `wsgi.url_scheme` https, forged header ignored), django-env-settings 5 pass.

## 4. SvelteKit preview exit 143

Reproduced in run A on the production deploy (exit 0 this time; the INT run saw 143 on the preview, same mechanism, SIGTERM vs a clean shutdown). Deployment log: container created and started, `Listening on :3000`, then "Container replaced by launchroom: its settings changed", and the health step failed on the old container's exit. launchroomd's log: `remove wl_… (spec changed)` about 4 s after the create, for every new Railpack workload of the run.

Root cause: built images carried no image facts (`BuildSummary.image` is never set by builds). The dashboard learns them from the server's first report (`Deployment::recordImageFacts`) and re-renders; a Railpack image has no `User`, so it "starts as root" and `appCapabilities` now adds the capability allow-list (OD10), the workload's spec hash changes and launchroomd replaces the container while the rollout is checked. The health step sees a placement in phase `exited` (the old container, observed by `Watch` or the pass) and fails the deployment. Timing decides whether the old exit is seen before the new container, so it looked like a flake. Not memory, not a timeout (dev caps: 4 GB per fake server; nothing was OOM-killed).

Fix, both sides of it:
1. `railpackSummary` sets `BuildSummary.image = {}` (checked on server-1: every Railpack image has an empty user and no exposed ports), so the first render already has the facts and nothing re-renders.
2. launchroomd: a workload it replaces itself (`spec changed`, `port not bound`) drops the old observation and reports `pending` ("replacing the container: its settings changed") until the new container is observed; `Watch` ignores an inspection of a container that is no longer the observed one. Any other re-render during a rollout (Dockerfile images, which still learn their facts from the report) no longer fails it.

docs/04 §8 (exit facts), D154 (4), protocol CHANGELOG.

## 5. Notes for INT

- **laravel10-stock can't deploy** (pre-existing, not fixed here): its `composer.json` asks for `^8.1`, Railpack 0.42 takes 8.1 and checks Docker Hub for `dunglas/frankenphp:php8.1.*-trixie`, which doesn't exist (FrankenPHP images start at 8.2), so planning fails with `no version available for php 8.1`. launchroom's `raisePhpVersion` only raises the version after planning. A fix would pass a PHP floor of 8.2 to Railpack before it plans (`RAILPACK_PHP_VERSION` or a `railpack.json` packages entry); left for a decision, since it changes the PHP an app asked for.
- Cleanup: the 12 `apps-*` harness projects of my runs deleted through `launchroom:dev:clean --project=…` (dry run first: only mine), 9 volumes removed; server-1 back to its 3 system containers; my test DB `launchroom_test_dj` dropped; no optional parts started. `make dev-status`: core stack, 5 test databases (others'), dev DB 576 MB, heavy lock free.

- One accidental `git rm` of the old laravel13-react branch file was unstaged right away with `git restore --staged` (the index is as it was; the file is deleted in the work tree only).
- `make gen-types` also regenerated CR's scaling types (shared tree).
- New harness option: `launchroom:dev:status … --build-log=<dpl> --all-steps` prints rollout/health/route lines; `open_preview` prints them under a failed preview (`preview_log`).
- docs: docs/04 §3 Django and python-web rows and alias list, §8 exit facts, docs/06 §3.1 alias table, docs/README D154 (+ D132 sentence), protocol/CHANGELOG, site `builds/frameworks/django.mdx`, dev/fixtures/README.
