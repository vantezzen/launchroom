# Hand-off ST: CPU steal, disk wait, server test (D168)

## What it does

- **Passive (always on)**: launchroomd reports `stealPct` and `iowaitPct` per host minute next to `cpuPct` (feature `hostSteal`). `cpuPct` keeps its old meaning (steal counted as busy).
- **Sustained-steal notice** on the server page when the last 60 minutes average 10 % steal or more (at least 45 samples). Below that, one calm line for overviews.
- **CPU chart** splits "Used by this server" and "Taken by other customers" once steal reaches 1 % in the range. "Waiting for the disk" shows from 5 %.
- **"Test this server"**: an opt-in typed task `server_test` (feature `serverTest`, spec `{}`). About 55 s of Go code, no tools and no containers. Results are worded against `ServerTestReference`. It is offered once in the first 14 days and never runs on its own.

## Contract for QC / INT (the CPU line in "Handled for you")

- `App\Queries\Metrics\HostSteal::forServers(list<Server>)` returns `array<serverId, HostStealData>`. `forServer(Server)` returns one.
- `HostStealData`:
  - `serverId` (public id)
  - `reported` (bool, feature `hostSteal`)
  - `stealPct` (?float, 1 decimal, average of the last 60 min)
  - `iowaitPct`
  - `minutes` (samples with steal)
  - `sustained` (bool)
  - `line` (?string)
- `line` comes from `server_metric_samples.steal_pct` (resolution 1, last 60 minutes):
  - "Gets its full CPU" (< 2 %)
  - "Gets most of its CPU" (2 to 10 %)
  - "Other customers on its host take N% of its CPU" (sustained)
  - `null` while unknown (older server, or fewer than 45 minutes). Show nothing in that case.
- I didn't wire it into QC's view. INT should do that if QC hasn't.

## Files

**Daemon**
- `internal/metrics/{host,metrics,metrics_test}.go`: `CPUTimes`, `CPUShares`, `ParseCPUTimes`, steal and iowait.
- `internal/state/{metrics,features,vocabulary,enums,task,messages}.go`, new `internal/state/servertest_task.go`.
- New `internal/servertest/{servertest,disk,direct_linux,direct_other,servertest_test}.go`.
- `cmd/launchroomd/runtime.go`: handler registration and `freeBytes`.

**Protocol**
- New fixtures in `fixtures/v1/`: `task-lease.server-test.json`, `task-completion.server-test.json`, `report.host-steal.json`.
- `CHANGELOG.md`.
- Regenerated schemas, plus the site copies.

**Dashboard (PHP)**
- Enums: `DaemonFeature` (HostSteal, ServerTest), `DaemonTaskType::ServerTest`.
- Protocol data: `Data/Protocol/V1/{ServerTestResult,ServerTestCpu,ServerTestDisk}.php`, `Tasks/ServerTestSpec.php`, `TaskResult`, `TaskSpec`.
- Migration `2027_06_21_100000_add_host_steal.php`: `steal_pct`, `iowait_pct`, `servers.server_test_dismissed_at`.
- Metrics storage: `MetricSamples`, `RecordMetrics`, `RollupMetrics`, `ServerMetrics`, `HostSeriesData`.
- Consumer fixes: `CpuHigh`, `ServerLoad`, `ControlPlaneLoad`, and the `AlertRule` description.
- New queries: `Queries/Metrics/HostSteal.php`, `Queries/ServerTests.php`.
- New data: `Data/Servers/{HostStealData,ServerTest*Data}.php`.
- New `Support/Servers/ServerTestReference.php`.
- New actions: `Actions/Servers/{RunServerTest,DismissServerTestOffer}.php`.
- New `Http/Controllers/Servers/ServerTestController.php`.
- Routes `servers.test.store` and `servers.test.dismiss`.
- `ServerPages` (props `steal` and `serverTest`), `RouteFinishedDaemonTask`, `DaemonTasks` (1 attempt).

**Dashboard (frontend)**
- New `features/servers/{cpu-steal-notice,server-test}.tsx`.
- `features/metrics/server-charts.tsx` (`cpuSeries`).
- `pages/servers/show.tsx`.
- New `features/design-gallery/server-test-states.tsx`, wired into `pages/dev/design.tsx` (`#server-test`).

**Tests**
- New `tests/Feature/Servers/HostStealTest.php` (11 tests).
- `tests/Feature/Alerts/AlertConditionsTest.php`: the CPU high alert subtracts steal.

**Docs**
- `docs/README.md`: D168.
- `docs/03` §7 (`server_test` row) and §9.3.
- `docs/15` §2.4, §2.5 (what D153 reads), new §2.6 and §2.7, §3 `cpu_high` row.
- `docs/08` heavy-load notice.
- New `site/content/docs/servers/server-performance.mdx` (anchors `#cpu-taken-by-other-customers`, `#disk-wait`, `#test-this-server`), added to `meta.json`.

**Screenshots**
- `dev/screenshots/st-d168/shots/`: server page result (desktop light/dark, 390 px light/dark) and gallery states. Re-run with `run.sh`.

## Decisions

- **Which consumers subtract steal**: those asking "is this our load":
  - the `cpu_high` alert
  - the control plane load notice
- **Which keep total CPU**: those asking about capacity:
  - tiles and fleet load
  - the placement picker
  - D153's room check
- **D153** reads replica cgroup `cpu_cores`, which steal never inflates, plus the room server's hour-average `cpu_pct`. Details in docs/15 §2.5.
- **The scheduler** reads no host CPU (checked with grep).
- **Disk wait never notifies**. It is a chart line only, because iowait is idle time and misleading on its own.
- **No alert or notification for steal**: only the provider can fix it.
- **Thresholds** (10 %, 60 min, 45 samples) and the test references are estimates. The reasoning is on the class constants and in docs/15.

## Checks run

- `make test-daemon PKG="./internal/state/... ./internal/metrics/... ./internal/servertest/..."`: ok.
- `make lint-daemon` on servertest, state, metrics and cmd/launchroomd: 0 issues.
- `make check-dashboard` on all changed PHP/TS: Pint, Rector, PHPStan and tsc green. `vp check` green on the TS files.
- Pest:
  - `HostStealTest`, `AlertConditionsTest`, `MetricsTest`, `ServerFixActionsTest`: green.
  - `tests/Arch`: 2 failures in QC's files (`TrackRecoveries`, `RecoveryStories`), not mine.
- Contract tests `EnumContractTest`, `TaskSpecContractTest` and `FeatureTableContractTest` currently fail only on PV's `screenshot` task type/feature. Its schema is generated but the PHP enum doesn't exist yet. Server-test values pass.
- `make gen-protocol` and `make gen-types` re-run at the end.

## Dev run

- Rebuilt launchroomd (`make dev-daemon`) and ran the migration on the dev DB (forward only).
- Ran the test once on the dev control-plane server (`srv_01M570QPN2VT13ACR4M8Z1G422`, task `tsk_01MACZAT38WNRPCD91RJ9ZZWPT`). It succeeded in 28 s.
  - CPU: arm64, 12 cores, one core 232 MB/s, all cores 264 MB/s, steal 0.
  - Disk: write 558 MB/s, read 12.7 GB/s, 532k IOPS, fsync p99 5.9 ms.
- The result stays on that server as an example.
- Screenshots used the existing test user `intf-owner@example.test` (from `dev/screenshots/service-controls/lib.py`). The session state file was deleted afterwards.
- Dropped `launchroom_test_st`. No e2e projects created, no extras started. The running `mcp` container isn't mine.

## Unverified / open

- **"All 12 cores" warning in dev**: the fake server container is capped at 2 CPUs, a limit launchroomd can't see inside its cgroup namespace, so `GOMAXPROCS` is 12. This is a dev artifact. Real installs don't cap launchroomd's CPU. If launchroomd ever runs under a CPU quota, cap `cores` by the cgroup `cpu.max`.
- **Short run**: the dev test took 28 s rather than 55, because phases end early when their work is done.
- **Reference numbers** (one core 150 MB/s on amd64, 120 MB/s on arm64; disk bands) are estimates. Calibrate them on real VPSs (Hetzner, Contabo, DO).
- **Untested environments**: O_DIRECT on overlay/ZFS/tmpfs (it falls back to no read lines), and steal on hypervisors that don't account it.
- **Phone layout**: on 390 px the tiles stack one per row, which makes a long list. It might be worth a 2-column grid.
