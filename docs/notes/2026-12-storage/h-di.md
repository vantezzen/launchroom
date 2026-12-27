# Hand-off DI: disk incident fixes (D169)

All seven items are built. Nothing is committed.

## What changed

1. **Doctor**: `free-disk` is offered only when it would remove something, with the amount. Check and fix share `leftovers()`. Otherwise the check lists what takes the space (service, project, environment and container for volumes) and names a next step. When the dashboard can't resolve a volume, it says so.
2. **CPU and memory that add up**: launchroom's own containers are typed parts in the metrics report (feature `systemUsage`). What runs here lists services and parts together, sortable by CPU or memory, with "Other customers" and "Everything else" at the end.
3. **Disk cause and forecast**: a nearly full disk names its largest user and links to the service, on the server page, in Health, Needs you and the `disk_full` alert. New alert rule `disk_filling`, on by default.
4. **Server page**: `placement` (What runs here) and `hibernation` are deferred on Overview. Usage and Disk come first.
5. **Data tab**: tables come before their counts (feature `schemaCounts`). Time limits show a message and Retry.
6. **Maintenance** for managed Postgres: task `db_maintenance` (feature `dbMaintenance`), Settings, Maintenance, and `pg_maintain` for temporary access with writes on Postgres 17+.
7. **`./launchroom ps` and `./launchroom console NAME [--db]`**, both through the artisan command `launchroom:containers`.

## Review these

- **The guard allows one more read.** `GET /containers/{id}/stats` now also works for launchroom's own compose containers. It is read-only and nothing else about those containers changed. `daemon/internal/guard/{handle,exec}.go`, docs/09 §6.
- **`pg_maintain`** covers more than VACUUM: ANALYZE, REINDEX, CLUSTER, REFRESH MATERIALIZED VIEW and LOCK TABLE on every table. Only with Allow writes.
- **`launchroom:containers` reads across all teams.** It is a console command for whoever controls the server and no route uses it.
- **Migration** `2027_06_23_100000_add_system_components`.

## Decisions

- Rejected: the service name as a Docker label or in the container name. It changes the spec hash and would recreate every running container on update.
- Rejected: membership in the service's own Postgres user for versions before 17 (it is a superuser). Those versions are pointed to the buttons.
- Clean up estimates what deleted rows hold, and says the database usually takes the same room on the disk afterwards.
- VACUUM FULL reserves 1 % of the disk (512 MB to 2 GB) and is stopped when half of that is left.
- The forecast is the median of eight 6-hour steps. It needs a day of history, a half-full disk, 1 GB a day, and warns at 7 days left (clears above 10).
- The doctor has no CPU check. `ps` answers that.

## Entry points for Storage (D170)

| What | Where |
|---|---|
| Free space of a database's data directory, as the database sees it | `daemon/internal/dbmaint/dbmaint.go`: `space()`, `parseDF()` |
| Space a rewrite needs, and what stays free | same file: `need()`, `reserve()`. `reserve()` fits a move as well |
| What takes a disk, who owns a volume, what can be removed | `daemon/internal/doctor/disk.go`: `diskCause`, `volumeOwners`, `leftovers` |
| Largest user of a server's disk | `App\Queries\ServerDisk::cause()`, `App\Data\Servers\DiskCauseData` |
| Growth forecast | `App\Support\Servers\DiskForecast`, `App\Queries\DiskForecasts` |
| Sizes in text | `App\Support\Servers\DiskSize` |
| Nearly-full notice | `DiskPressure` in `resources/js/features/servers/server-disk.tsx`; "Move to another disk" fits into its actions |
| Free and total bytes on the Maintenance page | `DatabaseMaintenanceData` |
| Container to service names | `App\Queries\RunningContainers` |

Three things assume one disk per server and have to change: `ServerDisk::cause()` (Docker's disk, else the data disk), the forecast (the disk percentage of `server_metric_samples`) and the doctor's disk check. `dbmaint` already measures the filesystem the database is on.

## Seen working in the dev setup

- Maintenance on a real managed Postgres 18 (`e2e-maint`):
  - Clean up: 611 MB before and after, 549 MB of it estimated as left over from deleted rows.
  - Give space back: table 608,657,408 to 57,196,544 bytes, data directory 611 to 85 MB.
  - Refusal: "needs up to 780.1 MB free and the server has 744.2 MB", table unchanged.
  - A second action at the same time was refused. Cancel stopped a run in 3 s with the size unchanged.
- `ps` with names, and with the dashboard command broken (container names only). `console` for an unknown name, a shell, and `--db` for Postgres. These ran the real script through a shim against the fake server, not in an installed control plane.
- Server Overview in the browser at desktop light and 390 px, with a made-up server.
- Parts reported live: web traffic, builds, private network.

## Tests

| Check | Result |
|---|---|
| `make test-daemon` for state, doctor, dbmaint, access, guard, docker, session, metrics, update, cmd/launchroomd | passed |
| `make lint-daemon` for doctor, dbmaint, metrics | 0 issues |
| `make check-dashboard` on all changed PHP files plus ServerHealth and ServerFixActions | Pint, Rector, PHPStan ok, 101 tests passed |
| Pest `tests/Feature/Alerts` + `Sessions` + ServerPages | 161 passed (before the docs and last formatting) |
| Pest `tests/Arch` | 35 passed |
| vp check, tsc | clean |
| Vitest `features/servers`, `features/sessions` | passed, except `frames.test.ts`, which can't load `protocol/fixtures/session/frames.json` in the vite container (not mounted; file not touched) |
| `make test-launchroom-sh`, `make lint-site`, `make lint-workflows` | passed |
| `make lint-deploy` | **fails** in check-pins: three files use the action at v0.1.7 while VERSION is 0.1.8. None is changed here. The last step, check-pinned-images, did not run |
| `make gen-openapi` | no change to the document |

Server page numbers, in a test with 60 services and 7 days of samples:

| | Before | After |
|---|---|---|
| Queries for the page's data | 31 | 15 |
| Time | 18.7 ms | 4.0 ms |
| Size of the data | 30.6 KB | 4.3 KB |
| Queries, whole request | 48 | 32 |
| Time, whole request | 26.5 ms | 12.6 ms |

Both are fast, so this doesn't explain the slow page in production. A full disk or a busy database there may be the cause.

## Not verified

- The Data tab and the Maintenance page were only seen in the design gallery and in tests, not in a browser with a real database.
- `console --db` for MySQL, MariaDB, Redis, Valkey, MongoDB and ClickHouse.
- `ps` and `console` in an installed control plane. Dashboard, registry, cache and database parts were only tested in units.
- `pg_maintain` through a real temporary-access session.
- Delivery of the new alert, and Needs you in the browser.
- VACUUM FULL stopped by falling free space (`space_ran_out`), and anything near 180 GB.
- Full suites, integration and `test-install` were not run.
- In dark mode only the gallery states were looked at, not the server page. The maintenance card's "Started … ago" text changed after its last screenshot.

## Cleanup

- `e2e-live`, `e2e-maint` and the throwaway account, team and server are deleted.
- I once started `make dev-clean PROJECTS=""` by mistake in the background and it ran to the end. The audit log shows only `e2e-live` and `e2e-maint` deleted. It also dropped all `launchroom_test_*` databases that weren't in use and removed unused images and build cache on the fake server. The dev dashboard has no projects now.
- `make dev-status`: no optional parts, 11 core containers using about 2.1 GB, fake server with 3 system containers, heavy lock free. Images 17.0 GB, volumes 44.7 GB, build cache 45.25 GB (shared builder).
- Screenshots: `dev/screenshots/di-d169/`.
