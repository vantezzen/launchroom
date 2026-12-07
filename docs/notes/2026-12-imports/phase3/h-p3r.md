# Hand-off P3R: Fly.io, CapRover and Portainer readers

Readers for Fly.io, CapRover and Portainer, registered and shown as active tiles. CapRover and Portainer run in the dev stack (dind, seeded through their APIs, recorded fixtures). Fly.io is answered by the replay server from fixtures built from its docs. One real e2e import per self-hosted source ran through the dev dashboard UI, with data copied and row counts checked. docs/25 §2.5 describes the system as built.

## Files

New (owned):
- `dashboard/app/Services/Imports/Readers/CapRover/{CapRoverApi,CapRoverDiscovery,CapRoverReader}.php`
- `dashboard/app/Services/Imports/Readers/Portainer/{PortainerApi,PortainerReader,PortainerDiscovery,PortainerContainers}.php`
- `dashboard/app/Services/Imports/Readers/Fly/{FlyApi,FlyReader,FlyDiscovery,FlyRepositoryConfig}.php`
- `dashboard/app/Support/Imports/ConfigFiles/{CaptainDefinition,ProxyLabels,FlyToml,FlyTomlConfig,FlyTomlMount}.php`
- `dashboard/tests/Fixtures/imports/{caprover,portainer}/` (recorded and scrubbed, with `manifest.json`) and `fly/` (from Fly's documented shapes, with a README listing the doc URLs and `repo/acme/web/fly.toml`)
- Tests: `tests/Feature/Imports/Readers/{CapRoverReaderTest,PortainerReaderTest,FlyReaderTest}.php`, `tests/Feature/Imports/CapRoverConnectTest.php`, `tests/Unit/Imports/ConfigFiles/{ProxyLabelsTest,FlyTomlTest}.php`
- Dev: `dev/import-sources/{caprover,portainer}/{install,seed,record}.sh`, `portainer/inventory-compose.yml`, `data/{notes,inventory,ledger}.sql`
- The e2e driver (git-ignored): `dev/screenshots/imports-p3r/{drive.py,lib.py}` and its screenshots

Shared code, all additive (listed per the brief):
- `Readers/SignsIn.php` (new interface): a reader whose platform has only a dashboard login. `signIn(connection, ?code): string` returns the credential to store.
- `Readers/Support/ContainerDatabases.php` (new): a database container becomes a `SourceDatabase`. It handles image→engine, the login from the image's variables, and a public URL through a published port or the unlock. CapRover and Portainer use it, and the Docker-host reader can use it later.
- `Readers/Support/PanelClient.php`: `signIn()` (JSON POST, for sign-ins only). `get()` now shares its transport handling through a private `send()`, with the same behaviour.
- `Readers/Support/SourceValues.php`: `git(url, branch, root)`.
- `Services/Imports/SourceVerifier.php`: `credential()` runs `SignsIn` before verify, and its failures become field errors.
- `Actions/Imports/ConnectImportSource.php`, `ReconnectImportSource.php`: they store what `credential()` returns.
- `Data/Imports/Inputs/{Connect,Reconnect}ImportSourceData.php`: `?string $code` (4 to 16 digits, `#[Hidden]`, never stored).
- `Data/Imports/Pages/ImportSourceOptionData.php`: `?string $codeLabel`, `?string $codeHint`.
- `Enums/Imports/DataUnlock.php`: `caprover_port_mapping`, `portainer_publish_port`, `fly_proxy`, each with steps in `needs-you.tsx`.
- `Providers/ImportsServiceProvider::READERS`: CapRover, Portainer and Fly.
- `Support/Imports/SourceGuide.php`: three guides, revoke hints, docs anchors, and the CapRover code field.
- `tests/Support/RecordedSource.php`: `caprover()`, `portainer()`, `fly()`, `CAPROVER_URL` and `PORTAINER_URL`.
- `tests/Feature/Imports/Readers/LiveSourcesTest.php`: the two live tests. `tests/Feature/Imports/ImportApiTest.php`: the platform list now expects fly available and docker_host not.
- UI: `features/imports/{connect-form.tsx,sources.ts,needs-you.tsx}`, `pages/imports/{new,discover}.tsx` (the code field on Connect and Reconnect), `components/logo.tsx` (simple-icons marks for Fly.io, CapRover and Portainer), and the design gallery (`imports-sample.ts`, a CapRover connect state in `imports-states.tsx`).
- Generated: `make gen-types`, `gen-openapi`, `gen-cli`.
- Dev: `dev/import-sources/{compose.yml,lib.sh,topology.sh,README.md}`, `replay/server.py` (`fly` in KINDS), `Makefile` (`SRC=caprover|portainer`), `deploy/pins.env` (`LR_SRC_CAPROVER_*`, `LR_SRC_PORTAINER_IMAGE`). `lib.sh` gained `rec_post` and `REC_EXTRA`.
- Docs: `docs/25-imports.md` (intro, §2.5, §4 unlocks, §9 tests), `docs/09-security.md` R50 (sign-in credentials, Portainer GET-only), and the site's `migrate/from-another-platform.mdx` (`#fly`, `#caprover`, `#portainer`) and `migrate/import-projects.mdx`. I added Supabase to the site's platform lists too, since its section already existed.

## Decisions

- **CapRover credential: the session, never the password.** CapRover has no API keys. Its sessions are JWTs with `expiresIn: '480h'` (checked in 1.16.2's `Authenticator` and on the live instance: exp minus iat is 1,728,000 s). That is long enough for any run. A kept source reconnects with the password after 20 days, and CapRover ends the session early when the password changes. Keeping only the session is also the only option that works with 2FA, because a one-time code can't be replayed at discovery time. The code is a separate `code` field that goes to the sign-in only. I chose it over reusing `scope`, which is the reading scope and is stored.
- **CapRover databases** are detected only by image, and only for apps without a repository whose image isn't built by CapRover. A port mapping of the engine port gives a URL at the panel's host.
- **Legacy names**: every app and database has both `<app>` and `srv-captain--<app>` as hostnames. The e2e linked `DATABASE_URL=…@srv-captain--notes-db…` correctly.
- **CapRover apps without a repository** (upload, CLI, never deployed) get `SourceGit('caprover', <app>)`, the Heroku pattern, so the plan asks `pick_repository`. After the pick, `captain-definition` decides the build. The Dockerfile path is relative to the definition's folder, which CapRover uses as the build context.
- **Portainer grouping**: a stack is a project. Standalone containers on a user-created network form one project named after it; the rest are a project each. A Compose project Portainer didn't deploy becomes a project with a warning. Only GET list and inspect go to the Docker proxy: containers, plus one image inspect per image to drop the image's default variables and command.
- **Portainer entrypoint**: `start` is `Cmd` only, since launchroom keeps the image's entrypoint. A custom entrypoint is a note.
- **Fly** (from the sub-agent): Fly's GraphQL isn't documented for public use, so the reader only calls the Machines API (`/v1/apps`, `machines`, `volumes`, `secrets`, `certificates`, `/v1/postgres`). The org comes from the scope field and defaults to `personal`.

## Tests run (TEST_DB=launchroom_test_p3r)

- `make check-dashboard` on every P3R file (40 files): Pint, Rector, PHPStan max and tsc all clean. Pest: 86 passed, 4 skipped (live tests without env), covering the three reader tests, CapRoverConnectTest, ImportApiTest, ImportSourcesTest, ImportSecretsTest, ProxyLabelsTest and FlyTomlTest. `tests/Arch` passed (35).
- Live: `LiveSourcesTest` with `LR_LIVE_CAPROVER_*` and `LR_LIVE_PORTAINER_*` against the dev instances passed. The live inventory shapes match the fixtures.
- `vp check` on the changed TS files, `make lint-site`, `make lint-import-sources` and `make lint-deploy` (check-pins) all pass.
- **e2e through the dev dashboard UI** (Playwright, `dev/screenshots/imports-p3r/`):
  - **CapRover** (`irn_01M97WZY32ER3NY127DHNC983N`): connected with the password, so only the session is stored. notes-worker was left out, because building it on the near-full control plane wasn't the point. Both volumes started empty. The run finished: `notes-db` was copied over port mapping 5435, with notebooks 6, notes 30 and tags 8 matching the seed. `DATABASE_URL` and `REDIS_URL` of notes-web became references.
  - **Portainer** (`irn_01M97XNJ0879SZ554CJ6S9XAZ5`): connected and finished. The stack db came in from a `pg_dump -Fc` uploaded on the run page: warehouses 4, items 50. `ledger-db` was copied by URL over published port 5436: accounts 10, entries 80. Both apps' `DATABASE_URL` became references.

## Unverified

- Fly against a live account: everything comes from the docs (see the fixture README). This includes whether a read-only token may list secrets, certificates and MPG clusters (a 403 there is a warning), and whether `fly mpg attach` always uses `DATABASE_URL`. The Fly replay answers in dev (`/fly/v1/apps?org_slug=acme`). No Fly import ran through the UI.
- CapRover with 2FA on: the sign-in body (`otpToken`) is tested against fixtures, not a live 2FA instance. Not covered either: CapRover older than 1.14 (no projects route, handled as optional), multi-node placement, and private registries (CapRover's registry list holds passwords and isn't read, so images are treated as public).
- Portainer agent and Edge environments (only the local socket environment is seeded), Swarm stacks, git stacks (the 409 path is handled but not recorded), and Business Edition.

## Requests

1. **Planner, Compose translator note**: a Portainer stack whose domain the reader took from Traefik labels still gets the translator's "Add inventory.example.com as a domain after the import (labels aren't applied)". The import adds that domain itself. Drop the note when the stack's `SourceDomain` covers the host.
2. **Planner, `reach_database` for `fly_proxy`** (from the Fly sub-agent): don't offer `check_again` when a database has no URL and its unlock is `fly_proxy`, because it can never succeed. The default is already Upload.
3. **UI**: the canvas preview and the Review card show a GitHub mark for a `git` provider service (notes-worker from `http://git-fixtures…`). A plain git URL should get the git mark.
4. **Planner, optional**: a note when a picked repository has no fly.toml or captain-definition.
5. **Progress**: CapRover's discovery stores `done: 3, total: 4` at the end. The last report falls inside the 2-second nudge window. That's harmless, but the shared `DiscoveryProgress` could write the final count when discovery completes.

## State left in dev

- `launchroom-dev-src-caprover` and `launchroom-dev-src-portainer` are running, seeded, with about 0.5 GB together. Remove them with `make down-import-sources SRC=caprover` (or `portainer`).
- The e2e left the dev dashboard projects `notes`, `inventory` and `ledger`, plus their finished import runs, on the control plane. The replay container was restarted to load `fly`.
