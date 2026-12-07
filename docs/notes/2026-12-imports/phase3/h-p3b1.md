# Hand-off P3B1: dev proofs, H1, plain Docker host inspection

Status: **done** (2026-12-07), resumed after the pause for machine load. One gap: the dev-stack e2e could not run (§5). Nothing in git was touched.

## 1. Dev proofs (design §7)

| | Verdict | Evidence |
|---|---|---|
| V1 | **Holds** (iptables-nft and Docker's nftables backend) | Own dind (Docker 29.9.1). Without launchroom's table, a workload on a launchroom-like bridge reaches a foreign container's published port through the host (`10.231.250.1:15432`, `<eth0>:15432`) and a swarm service's ingress port (`:18080`). Docker's isolation already drops the foreign container's own IP. With launchroom's table as built, the published-port hairpins are **blocked** on both backends. The swarm ingress port is **reachable without H1** when `docker_gwbridge` is outside the private ranges (`198.51.100.0/24`) and **blocked with H1**. Now the integration test `TestFirewallForeignPublishedPorts`. |
| V1 note | Fact | Docker 29.9.1 refuses `--firewall-backend=nftables` together with swarm mode ("incompatible with swarm mode"), so swarm hosts always run the iptables backend. Docker's nftables backend also needs the `nft` binary in the engine's image. |
| V2 | **Holds**, with a detail for the relay | From the host namespace (launchroomd's), these are all reachable: `127.0.0.1:18080` (swarm ingress), `127.0.0.1:15432` (bridge-published), the foreign container IP and a swarm task's `docker_gwbridge` address (`198.51.100.3:8080`). **Detail**: an ingress-mode task's container inspect lists only the `ingress` overlay. Its `docker_gwbridge` address appears only in `GET /networks/docker_gwbridge` `.Containers`, keyed by container id (endpoint `gateway_<sandbox id>`). The relay's source resolution (§1.7 c) must read it there. No design change. |
| V3 | **Not run** | Needs `--side-by-side` in `make test-install` (not built yet; workstream "standby edge") and three browsers. Known but unproven: Chrome and Firefox treat `http://localhost` as a secure context and keep `Secure`/`__Host-` cookies. Safari is the open question. Run this first in the standby workstream. |
| V4 | **Not run** | Caddy standby with DNS-01 against pebble, plus listener switching by `/load`. This belongs to the standby workstream and needs a pebble plus DNS stub setup. Skipped to keep load low. |
| V5 | **Not run** | Needs the Dokploy and Coolify dind sources (several GB, the heaviest dev parts). Run it with the same-server workstream, one source at a time. |
| V6 | **Partly holds** | Pinned versitygw in dind, through P3B3's integration tests (`ITEST=p3b1`, both PASS: `TestObjectCopyBucket` 11.4 s, `TestObjectCopyBucketServiceAndURLs` 21.8 s). Anonymous read of a public bucket's object gives 200, a private bucket gives 403 and an anonymous list gives 403. A multipart object copies, twice idempotently. **Not proven**: IAM users and rename-based writes (volume snapshots while live). |
| V7 | **Not run** | Needs P3S's Supabase stack. Do it with P3S's unfinished Supabase UI e2e. |
| V8 | Skipped | Decision 8 deferred replication. |

No proof failed in a way that changes the approved design.

## 2. H1 (done before the pause, unchanged)

- `daemon/internal/firewall/ruleset.go`: `egress` drops `oifname "docker_gwbridge"` after `br-*` and `docker0` (`firewall.DockerGWBridge`). The golden order test is in `firewall_test.go`.
- `daemon/test/integration/firewall_swarm_test.go` `TestFirewallForeignPublishedPorts`: **PASS**. docs/05 §1 and D143 (last sentence) describe it.

## 3. Host inspection

### launchroomd and dockerd-guard (`daemon/`)

- **Switch**: `config.ParseHostInspection` (`LR_HOST_INSPECTION=off|read|read,volumes`, `LR_HOST_INSPECTION_UNTIL`, at most 30 days ahead). It is documented in `daemon/README.md` and `cmd/dockerd-guard/main.go`.
- **Guard**: `internal/guard/foreign.go` and `guardapi/foreign.go`. The foreign scope header, GET only, five calls, typed projections, no launchroom or install objects, and the switch reported on the status endpoint. Golden files are in `internal/guard/testdata/`.
- **launchroomd**: `internal/docker/foreign.go` (`ForeignOps`), `internal/hostinspect` (collect, env diff, secret labels, limits, seal, counts-only log), the handler and the feature (only while the guard reports the switch on), and `Report.host.runtime.hostInspectionUntil`.
- **Fixed this session**:
  - Foreign reads now carry the client's API version prefix. The guard reads an unversioned `/volumes` as a bad version prefix (`/v…`), so the volume list failed against a real guard. The integration test found it.
  - `docker.DockerFacts` was renamed to `docker.EngineFacts` (revive), and the status switch is now tagged (staticcheck).

### Protocol (`protocol/`)

- New fixtures: `task-lease.host-inspection.json` and `task-completion.host-inspection.json`.
- `make gen-protocol` regenerated the schemas and the site copies. This also picked up P3B3's types (object_copy, buckets), so their fixtures validate now.
- `protocol/CHANGELOG.md` has a "Host inspection" section.
- `make gen-types`, `make gen-openapi` and `make gen-cli` were run (`docker_host_dump` reaches the OpenAPI document and `cli/internal/api/enums_gen.go`).

### Dashboard (`dashboard/`)

- **Protocol mirrors**: `DaemonTaskType::HostInspection`, `DaemonFeature::HostInspection`, `Data/Protocol/V1/Tasks/HostInspectionSpec`, `Data/Protocol/V1/HostInspectionResult` with `HostInspection/{HostDocker,ForeignContainer,ForeignCompose,ForeignPort,ForeignMount,ForeignNetLink,ForeignVolume,ForeignNetwork}`, and `TaskResult::$hostInspection` (stored in `daemon_tasks.result`, which holds only ciphertext for values). `HostStatus` has the rule `runtime.hostInspectionUntil`, and `ServerRuntimeData::$hostInspectionUntil` is added. `DaemonTasks::attempts` gives one attempt, and `RouteFinishedDaemonTask` routes the result to null.
- **Reader**: `Services/Imports/Readers/DockerHost/DockerHostReader` and `DockerHostInventory`, registered in `ImportsServiceProvider::READERS` (one line).
  - The first discover makes a sodium key pair, seals it into the run's vault, creates the pinned task and pauses for 5 s.
  - Later discovers check the task, give up after 10 min, and open the box when the task is done.
  - `allowedUntil()`, `assertAllowed()` and `command()` are static helpers.
- **Connect**: `POST imports/docker-hosts` (`imports.docker-hosts.store`), `ImportSourceController::dockerHost`, `ConnectDockerHost`, `ConnectDockerHostData {server}`. The source stores the **server's public id in its sealed token slot**: no credential exists, and every token-based path keeps working. The audit entry is `import.source_connected` with `{kind, server}`.
- **UI**: `features/imports/docker-host-form.tsx` (server list with "Reading allowed until …" or a lock, the command with copy, Check again, "What launchroom reads"). `pages/imports/new.tsx` renders it for `docker_host` with "Read this server". `ImportNewPageData::$dockerHosts` holds `ImportDockerHostData`, filled only for `?source=docker_host`. On the discover page, docker hosts show no "rate limit" wait and get no token reconnect.
- **Shared changes (additive)**:
  - `SourceConnection::$teamId`, set by `ImportVault::connection()`.
  - `ImportSourceKind::connectsWithToken()`. Its label is now "Docker host".
  - `DataUnlock::DockerHostDump` with its copy in `needs-you.tsx`.
  - `SourceGuide` gets a Docker host guide and revoke hint (the unreachable `default` arms were removed).
  - `InstallCommands::hostInspection()` and `PublicKeyFormat::formatX25519()`.
  - `ImportSourceRecheck` skips docker hosts.
  - `ConnectImportSource` refuses `docker_host`.
  - The API platform list shows `docker_host` as not available, because the API connects with tokens only.
  - `ImportNewPage` leaves docker hosts out of "Still connected".
  - `sources.ts` phases.
  - The design-gallery runtime literal gets `hostInspectionUntil: null`.
- **Planner**: unchanged.

### Installer and helper (`deploy/`, done before the pause)

- `./launchroom host-inspection on [--days N] [--volumes]|off|status` and `server.sh` `LR_HOST_INSPECTION=on|on,volumes|off` plus `LR_HOST_INSPECTION_DAYS`. Only the guard is recreated.
- `deploy/daemon/compose.yml` passes the switch to the guard.
- This session: shellcheck SC2209 is fixed (`mode="read"`), and `deploy/test/server-sh-test.sh` has host-inspection cases.

### Docs

- **docs/25 §2.6** "A Docker host" is new, with D143 in §10.
- **docs/03 §13.6**: the task and the task table row.
- **docs/09**: R53 and §6.2 item 5.
- **docs/05 §1**: H1.
- **docs/11 §2.3**: the helper command.
- **README**: D143.
- **Site**: `migrate/from-another-platform.mdx` has a "Docker host" section (`#docker_host`, matching `SourceGuide`'s docs anchor), `migrate/import-projects.mdx` mentions it, and `reference/installer.mdx` has the helper row.

## 4. Tests run (targeted)

- **Go unit**: `make test-daemon PKG=` for hostinspect, guard, state, config, firewall, docker, `cmd/launchroomd` and `cmd/dockerd-guard`. All ok.
- **Go lint**: `make lint-daemon` on the same packages. Mine are clean. The two remaining findings are in P3B3's files (`internal/state/objectcopy_test.go` gofmt, `objectcopy.go:477` revive comment form).
- **Integration**, `ITEST=p3b1`, all PASS:
  - `TestHostInspection` (new, 3.8 s): a compose-style project (web with a Traefik rule and a basic-auth label, db with a named volume, a socket-mounting tool, a bind mount) plus a `launchroom.managed` container and a `com.docker.compose.project=launchroom` container. It checks:
    - The switch off or expired refuses.
    - The result validates.
    - Launchroom's own and the install's containers are absent.
    - Values and the basic-auth label open only with the task key.
    - Neither the completion JSON nor the log carries a value, and the log names no object.
  - `TestFirewallForeignPublishedPorts` (before the pause).
  - The two P3B3 object-copy tests (V6).
- **Pest**, via `make check-dashboard`, `TEST_DB=launchroom_test_p3b1` (dropped afterwards). Pint, Rector, PHPStan and tsc are green on every file touched.
  - `DockerHostReaderTest` (10): task creation, key binding, pause, inventory mapping, foreign key refused, failed task, switch off or expired, other team, stale containers.
  - `DockerHostConnectTest` (5): owner, switch off, other team's server, viewer forbidden, page props.
  - `TaskResultsContractTest` gained the host-inspection completion dataset. `TaskSpecContractTest` picks up the lease fixture by glob.
  - `FeatureTableContractTest`: its list of task types with their own feature now includes `HostInspection` and `ObjectCopy`. The ObjectCopy entry is P3B3's case and was failing.
  - Also run: `EnumContractTest`, `ImportApiTest` (its `docker_host available: false` stays true for the API), `ImportPagesTest`, `ImportSecretsTest`, `tests/Arch`.
- **Installer**: `make lint-deploy` and `make test-server-sh` pass.

## 5. Not done, unverified, requests

- **Dev e2e not run.** The dev fake servers (`dev/dind/entrypoint.sh`) run launchroomd straight on their Docker, **without dockerd-guard**, so the host switch can't exist there and launchroomd never announces `hostInspection`. Wiring a guard into server-1 by hand would have pushed the owner's existing dev workloads through the guard's policy, a risk to the dev setup and its load. What covers it instead:
  - `TestHostInspection`: real guard, real Docker, real compose-style stack.
  - The Pest reader test: the real task row, the real seal format through sodium, the fixture both sides validate.
  - **Request**: for the integration pass, either (a) a `make test-install` scenario that runs `./launchroom host-inspection on`, starts a small compose stack and reads it through the dashboard, or (b) dockerd-guard in the dev fake servers (also a parity win for every other feature).
- No `e2e-*` projects were created, no import runs were started in the dev dashboard and `make dev-clean` was not needed. P3S's Supabase run is still in the dev DB for its e2e.
- **Unverified**:
  - The real UI flow in a browser. Pest asserts the props and tsc passes.
  - Very large hosts. The completion can reach a few MB, which fits like inventories do.
  - The non-control-plane command (`curl … | sudo env LR_HOST_INSPECTION=on sh`) on a real second server. `server.sh` records the switch on re-runs (tested with stubs).
- **Deviations from the design**:
  - The audit is `import.source_connected` with `{kind: docker_host, server}`, not a separate `import.host_inspected` with counts. The reader has no user to audit as. R53 now says so.
  - Wake-up is polling every 5 s, not a task-finished listener.
  - `HostInspectionPolicy` is the existing ImportSource/ImportRun create policies plus the server lookup in the team.
  - The "Also on this server" section and the crontab paste field (`ConfigFiles/Crontab`) are not built. docs/25 §2.6 lists them as gaps.
- **For later workstreams**:
  - Same-host data for docker hosts: the relay (databases, now `docker_host_dump`) and the stopped-source volume copy (`--volumes` is already accepted by the switch and the guard status).
  - API and CLI support for docker hosts (`imports/docker-hosts` is web-only).
- **Docker objects created and removed this session**: the `launchroom-dev-itest-p3b1-*` compose project (four runs, torn down by the make target, nothing left) and the test DB `launchroom_test_p3b1` (dropped). No dev extras were started. `make dev-status` at the end showed 14.7 % total CPU, no optional parts running, and 5 test databases (138 MB).
