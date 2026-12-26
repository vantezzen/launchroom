# Hand-off: QC, quiet confidence (D167)

Workstream QC of the magic round. Decision: docs/README D167. UX: docs/08 §26 (plus §1 top bar, §12 Activity). Design: design-system §13.2 (`TopBar trailing`, `SystemsBadge`/`HandledView` row) and §13.9 entry. User docs: `site/content/docs/observability/handled-for-you.mdx` (added to `observability/meta.json`).

## What it does

- **One status** (`App\Queries\SystemStatus`): Needs you's problem and decision rows (`TeamAttention::all`, however old) plus every firing alert Activity counts (all but UpdateAvailable) that no row covers. States ok / needs_you / empty (no approved server, badge hidden).
- **Systems badge** at the far right of the team top bar. Realtime through a 30 s poll, refetch on focus, and `security.changed` / `backups.changed` nudges. Phones show icon + count.
- **Handled for you**: a dialog at `?handled=1` on any team page; `/handled` redirects to `/projects?handled=1`. Esc closes it and removes the param. It never opens by itself.
- **Recovery stories**: new table `recoveries`, written by `TrackRecoveries` from workload events of the active deployment (runtime section only). Rollbacks (D89) and watchdog restarts (D90) are read from their owners. Shown in the view and in Activity (kind `recovery`, filter **Recoveries**). No alerts, no badge count.

## Files

New (dashboard/):
- `database/migrations/2027_06_20_200000_add_recoveries.php` (**already applied to the dev DB on its own** with `--path`; ST's `2027_06_21_100000_add_host_steal` was left pending)
- `app/Enums/Recoveries/{RecoveryKind,RecoveryStatus,RecoveryStoryKind}.php`, `app/Enums/Systems/SystemState.php`
- `app/Models/Recoveries/Recovery.php`
- `app/Actions/Recoveries/{TrackRecoveries,PruneRecoveries}.php`, `app/Console/Commands/PruneRecoveriesCommand.php` (scheduled 04:51 in `routes/console.php`)
- `app/Data/Systems/{SystemStatusData,HandledForYouData,HandledServerData,HandledRowData,HandledLineData,RecoveryStoryData}.php`
- `app/Support/Recoveries/RecoveryWords.php`
- `app/Queries/{SystemStatus,RecoveryStories,HandledForYou}.php`
- `app/Http/Controllers/Systems/HandledForYouController.php`. Routes `handled.show`, `handled.status` (throttle 120/min), `handled.data` (60/min) in `routes/web.php`. Each action calls `Gate::authorize('viewAny', [Project::class, $team])`.
- `resources/js/features/handled/{use-system-status,systems-badge,handled-view,handled-for-you}.tsx`
- `resources/js/features/design-gallery/qc-handled-states.tsx` (registered in `pages/dev/design.tsx`, `#handled`)
- `tests/Feature/Systems/{RecoveryStoriesTest,HandledForYouTest}.php`

Changed:
- `app/Actions/Servers/RecordWorkloadEvents.php`: calls TrackRecoveries for runtime-section events.
- `app/Queries/TeamAttention.php`: adds public `all()` (no age filter, optional suggestions). `for()` behaves as before (NeedsYou/ProjectsHome tests pass).
- `app/Queries/TeamActivity.php`, `app/Data/Activity/ActivityFiltersData.php`: recovery entries and the `recoveries` filter.
- `app/Data/Attention/AttentionItemData.php`: doc comment only (kind `alert`).
- `routes/web.php`, `routes/console.php`.
- `resources/js/components/patterns/top-bar.tsx`: new `trailing` prop. `features/app-shell/app-layout.tsx` mounts `<HandledForYou />`.
- `resources/js/features/activity/{activity-feed.tsx,entry.ts}`: Recoveries filter, RotateCw icon, empty text.
- `resources/js/features/service-panel/panel-signals.ts` (+ test): audit change, below.
- Generated: `types/generated.d.ts`, `vocabulary.generated.ts`, wayfinder `routes/handled`.

## Contract for ST / INT: the CPU slot

- `HandledServerData::$cpu` is `?HandledLineData {tone: StatusTone, text: string, href: ?string}`. It defaults to null. The FE shows it under the server's roles with a `StatusIcon` when it is non-null.
- Fill it in **one place**: `App\Queries\HandledForYou::cpu(Server $server): ?HandledLineData`. It returns null now and carries a `@phpstan-ignore return.unusedType` comment and an `unset($server)`. Remove both when you fill it.
  - Steal stays under the D168 threshold: `new HandledLineData(StatusTone::Active, 'Gets its full CPU.')`.
  - Above the threshold: `new HandledLineData(StatusTone::Warning, <the same sentence as the server's steal notice>, Links::server($server))`. Read it from ST's owner of that sentence; don't write a second one.
  - The server hasn't reported steal yet: null.
- Optional: a `HandledRowData` with key `cpu` (the icon already exists in `ROW_ICONS`), only when any server has a line.
- A sustained-steal warning that should need the user must reach `SystemStatus` through TeamAttention or a firing alert. Don't add it to the badge separately.

## Decisions taken here

- Not counted in the status: staged changes, replica hints, quiet app updates. Age is not filtered, so a long-offline server keeps the badge amber, the same as Activity's open alert.
- Server metrics nudges don't drive the badge: they arrive every few seconds. Server down/up shows within the 30 s poll.
- A story needs 2 min of running after the restart (`SETTLE_SECONDS`). A relapse inside that window becomes `relapsed`, and the workload stays quiet for 10 min (`RELAPSE_QUIET_MINUTES`).
- Watchdog rows and stories are shown only to the control-plane team. The link to System is for instance owners only.

## Warning-surface audit

Changed (clear noise):
- **Canvas node / panel "Crashed" chip beside "Live"**. The opt-in `service_crashed` alert stays open for an hour after launchroom restarted the container. `secondarySignals` now leaves it out while the status is `live` or `running` (`HANDLED_WHEN`). The notification still goes out, and the story is in Activity.

Not changed. These warn about something launchroom handles or the viewer can't act on. Listed for the owner/INT, some touch PV's cards:
- `NodeStatus.php:173` "Unhealthy" shows on the first failing report, while launchroomd will restart after 3 failures and probation may roll back. Suggest a short grace.
- `NodeStatus.php:165-166,263` "Crashed" (red) shows from a single exit before the restart policy brings the container back.
- `NodeStatus.php:190-191` "Not running, sent to <server>" after 10 min counts pull time. A big image that is still pulling turns amber.
- `NodeStatus.php:87` "Paused: <hold>" is warning tone while launchroom's own import/restore runs. It also reaches project cards through `ServiceProblems.php:50`.
- `NodeStatus.php:106` "Last deploy failed" shows for failed automatic security updates, whose alert is deliberately suppressed.
- After an automatic rollback, three indicators say one thing: the red "Rolled back" chip on the node (`deploy_failed` alert), the auto-deploy-paused banner, and the paused Needs you row.
- When a stateful server is down, the node shows an amber chip and ring, a red status and a red banner. Suggest one indicator and one colour.
- `service-node.tsx:346-363` "N% errors" has no 50-request floor, unlike the `error_rate_high` alert.
- `project-top-bar.tsx:155-161` shows a red ✕ for LastDeployFailed, which is amber everywhere else.
- `preview-canvas-banner.tsx` shows a red ⚠ "<db> shared with <base>". That is a config choice, not a fault.
- The project card's 14-day deploy bars show failures that were already rolled back or were security updates.
- Viewers see action banners they can't use: auto-deploy paused (only the button is gated), placement-issue actions (not gated), "Add backup storage" and broken references links.
- The `progress` tone (Deploying, Waking) is the same amber as `warning`. Only the spinner shape tells them apart.

## Tests run

- `make check-dashboard FILES="…" TEST_DB=launchroom_test_qc`:
  - Files checked: Pint, Rector, PHPStan on all new and changed PHP.
  - Result: 71 tests passed (575 assertions).
  - Test files run: RecoveryStoriesTest (8), HandledForYouTest (10), NeedsYouTest, ProjectsHomeTest, Canvas/ServiceStatusTest, RouteCoverageTest, Arch/ArchitectureTest, Arch/ScheduleMutexTest.
- `vp test run panel-signals.test.ts`: 6 passed. `vp check --fix` is clean on all touched TS files.
- `tsc` is clean for my files. The last whole-project run fails in `features/deployments/list-head.test.ts`, `stopped.test.ts` and `design-gallery/deploy-failure-states.tsx` (missing `preview` on DeploymentSummaryData). That is PV's in-progress change, not this workstream.
- `make gen-types` and `wayfinder:generate --with-form` were rerun at the end.

## Unverified

- **Screenshots were not taken.** The dev DB has no `test@example.com` seed user, and I did not create an account or guess the owner's password. INT: look at `/dev/design#handled` and a team page with `?handled=1` (desktop light and dark, 390 px). Check the badge at 390 px next to the phone top bar, the server stage with 1/3/4+ servers, and the dialog's full-screen layout on phones.
- The realtime nudge path (Reverb) has not been run live. The poll path is covered by the query config.
- The Activity recovery entry is tested through `TeamActivity::get`. The rendered feed row has not been looked at.
- A failing LearnMore link check, if one exists, would need the site page, which is added.

## Leftovers

- The test DB `launchroom_test_qc` is kept. `make dev-clean` drops workstream test DBs.
- I created no e2e projects and started no optional parts. `launchroom-dev-mcp-1` was already running.

## make dev-status (end)

- Core stack is up, total CPU 21.9 %.
- Optional part running: `launchroom-dev-mcp-1` (not started by QC).
- Heavy lock: free.
- Fake server-1: 3 running containers.
- Disk: 22 images (17.0 GB), 34 volumes (44.6 GB), build cache 45 GB.
