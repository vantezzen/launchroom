# Hand-off CR: crons on image services (item 6, D152) and the CPU-bound hint (item 5, D153)

Item 5 was built by a sub-agent in parallel; its section follows item 6 unchanged. Nothing was committed.

# Item 6: crons on image services (D152)

## What changed

- One rule, `ServiceKind::acceptsParent()`: a worker's parent is an app, a cron's an app or image service. Used by `CreateService`, `BlueprintValidator`, `ConfigFileValidator` (`of`), the canvas `parentCandidates` (now with `kind`), and the Add sheet (the Worker form lists apps, the Cron form apps and images under "Runs the image of"; the command helper says it runs after the image's entrypoint).
- Deploy: `DeploymentFactory::knownImage` sets no image for workers or crons. `BuildOrchestrator::fromParent` takes the parent deployment's `image` and also `image_facts` (user, for capabilities and volume owners). `AdvanceDeployment::start` wakes waiting crons once an image deployment pins its digest.
- Following the parent:
  - `ChangeServiceImage` writes the new reference to the image's crons too. The change is staged for both and deploys them in one revision. App updates (D106) use the same path.
  - `DeployLatest` on an image (tag resolved again) redeploys its running crons.
  - `DeployPreview::fromRepository`: in a preview, an image's cron starts with the image, never with a PR commit.
  - `ServiceControls` counts an image's crons for "Include its crons". This adds one panel query; the budget was bumped with a comment.
- Templates: `x-launchroom: {parent, schedule}` makes a template process a cron (string or `{cron, timeZone, timeoutSeconds}`). A bad schedule skips the service with the reason (`BlueprintValidator::scheduleProblems`, now public). `BlueprintPreview` says "Cron of X".
- Imports (`ImportPlanner`): scheduled jobs of image apps become crons of the image service (they used to be refused). A source cron service with its own command that runs the image of an image service in the same project becomes that service's cron. Otherwise it stays a service that runs all the time, with a note.
- Request-path crons (D139) already worked for any app with a port. I checked placement, follow and render: no kind restriction.
- No protocol change and no feature flag. A cron workload is still a workload with an image and a schedule.
- Fix found by the e2e (all crons, not just image crons): a run shorter than launchroomd's pass was reported exit first, by the exit watcher, and start second. The history then showed a run that started and never ended, and every later exit was paired with the run before it.
  - Daemon: `exitSeen` now reports the run's start before its exit, through `startLocked`, which `trackLocked` shares.
  - Dashboard: `RecordWorkloadRuns` completes an exit-only row when a late start arrives.
  - The dev daemon was **not** rebuilt (DJ uses server-1), so the daemon half is covered by tests only.

## Files

- Dashboard app:
  - `Enums/ServiceKind.php`
  - `Actions/Services/{CreateService,ChangeServiceImage}.php`
  - `Actions/Deployments/{AdvanceDeployment,DeployLatest}.php`
  - `Actions/Previews/DeployPreview.php`
  - `Actions/Servers/RecordWorkloadRuns.php`
  - `Services/Builds/BuildOrchestrator.php`, `Services/Deployments/DeploymentFactory.php`
  - `Support/Blueprints/{BlueprintValidator,BlueprintPreview}.php`
  - `Support/ConfigAsCode/ConfigFileValidator.php`
  - `Support/Compose/{ComposeTranslator,ServiceDraft}.php`
  - `Support/Imports/ImportPlanner.php`
  - `Http/Controllers/Projects/CanvasController.php`
  - `Queries/ServiceControls.php`
  - `resources/schema/launchroom.v1.json`, plus the copy in `site/public/schema/`
- Frontend: `features/add-service/{simple-forms,add-service-sheet}.tsx`, `pages/projects/canvas.tsx`.
- Daemon: `internal/reconcile/{lifecycle,exitwatch,exitwatch_test}.go`.
- Tests:
  - New: `Feature/Deployments/ImageCronTest.php`.
  - Extended: `Unit/Blueprints/BlueprintExtensionsTest.php`, `Feature/Blueprints/BlueprintExtensionsTest.php`, `Unit/Support/ConfigAsCode/ConfigFileValidatorTest.php`, `Unit/Templates/TemplateFormatTest.php`, `Unit/Imports/ImportPlannerTest.php`, `Feature/Servers/ServerOpsReportTest.php`.
  - Budget: `Feature/Canvas/CanvasQueryBudgetTest.php`.
- Docs:
  - `README.md` (D152)
  - `04` §1, plus the short-run sentence under Cron schedules
  - `08` (Add sheet), `17`, `18` (`of`)
  - `25` §3, §8, §10
  - Site: `projects/cron-jobs.mdx` (new section "Crons of an image", the launchroom.json example), `config-as-code.mdx`, `migrate/import-projects.mdx`

## Checks

- `make check-dashboard` on every changed file (Pint, Rector, PHPStan, tsc) and their Pest files: green. `vp check` on the three TSX files: green.
- Wider runs: AppUpdates, Imports/Readers, Canvas, Moves, Compose, BuildFlow, Previews, CronRunNow, CronRequest, ConfigFile. All green except:
  - `ServerMoveTest` "a bucket whose files live at a provider…" (D150) fails at line 642. Its `created_at >=` check is second-granular and counts the earlier deploy, so the failure is timing. None of my changes touch that path. Please look at it during INT.
- Daemon: `make test-daemon PKG=./internal/reconcile/...` and `make lint-daemon PKG=./internal/reconcile/...` are green.
- Full gates were not run (INT).

## Dev e2e `e2e-image-cron`

- I created a temporary admin user and the project in Dev's team. The `nginx:1.27-alpine` image service `web` was created through the action, because the empty canvas has no toolbar Add.
- The cron `cleanup` (`sh -c 'echo cleanup ran at $(date -u) && ls /usr/share/nginx/html'`) was added **through the Add sheet**, picking `web` under "Runs the image of". The schedule was set to `*/5 * * * *` and the environment deployed.
- Both deployments went active on the same digest (`…nginx@sha256:65645c7b…`). The cron container was created and not started.
- **Run now** in Settings → Schedule: Succeeded in 0.9 s.
- The scheduled run at 15:30 UTC logged "cleanup ran at … / 50x.html index.html" and exited 0. This run exposed the pairing bug above. The dashboard-side fix was verified on the next run.
- Cleanup: I deleted the project through `DeleteProject` (its workload is gone from server-1), removed the temporary user and its membership, removed the pulled nginx image from server-1 and dropped `launchroom_test_cr`. I ran `horizon:terminate` twice so Horizon would load the new code. I did not run `make dev-clean`, because other workstreams have projects in dev. `make dev-status` afterwards: core stack only, no optional parts running.
- Screenshots, looked at, in `dev/screenshots/cr-d152/` (git-ignored):
  - `desk{,-dark}-add-cron.png`: the Cron form with an image parent and the image helper text.
  - `desk-canvas.png`: the new cron, "Cron of web", source `nginx:1.27-alpine`.
  - `desk-run-now.png`: Run now Succeeded 0.9 s, every 5 minutes.
  - `desk-panel.png`, `phone-panel.png`: the panel with recent runs.
  - The script is `shots.py`, with `lib.py` copied from cr-d153.

## Open points

- The panel screenshot still shows the duplicate row from before the fix ("Started … still running").
- Workers of images are still refused, as recorded in the decision's "Rejected".
- The canvas node context menu has no "Add a cron" for a given node. The Add sheet's Cron form lists the image.
- Schedule settings say "a new container of the app's image" for image crons too. The wording is acceptable but could name the image.

# CR item 5: the CPU-bound hint (D153)

## What was built

- A pure detector, `App\Support\Scaling\ReplicaHint`, works on one hour of metrics. Its input is `ReplicaHintInput`, its output `ReplicaHintVerdict`, and refusals are `App\Enums\Scaling\ReplicaHintRefusal`. The thresholds are constants on the class and are documented in docs/15 §2.5:
  - The service is an app or image service: no database, no volume (own or shared), no SQLite app, no Settings → Scaling replica warning, and 1 to 63 replicas.
  - At least 45 of the last 60 minutes have samples.
  - CPU per replica was at 85 % or more of its capacity in at least 75 % of those minutes, and at 80 % on average. Capacity is the CPU limit, or the server's cores when there are fewer.
  - The highest replica's memory stayed under 85 % of its limit.
  - Latency rose with load: at least 6 five-minute buckets have 50 requests or more. Sorted by requests, the busier half has at least 20 % more requests than the quieter half, and a p95 at least 25 % and 20 ms slower.
  - There is room: `Placer::request` + `Scheduler::place` find a server for one more replica, and that server has at least min(limit, 1) cores idle.
- Scheduled evaluation: `App\Actions\Scaling\EvaluateReplicaHints`, run by `launchroom:scaling:replica-hints` every 10 minutes with `withoutOverlapping(30)`. It is idempotent. It reads through `App\Queries\Metrics\ReplicaHintMetrics`, which uses `workload_metric_samples`, `RequestMetrics::buckets` over a `MetricWindow(Hour)` folded into 5-minute buckets, and `server_metric_samples`. The finding is stored in `service_instances.replica_hint` (`ReplicaHintFinding`). `since` is kept while the hint keeps holding, and the finding is cleared otherwise. It sends no notifications.
- Display: `App\Queries\ReplicaHints` (`ReplicaHintData`). The hint shows while a finding exists, the service runs, its replicas still equal the finding's and it wasn't dismissed in the last 30 days.
  - Service panel: `ServicePanelData.replicaHint`, a row under the runtime facts.
  - Analytics → Resources: page prop `replicaHints`, cards above the metric cards, filtered to the selected service.
  - Needs you (`TeamAttention`, kind `scaling`, `StatusTone::Staged`): only after 24 h without a break.
- Actions:
  - **Add a replica**: `POST p/{project}/{environment}/s/{service}/replica-hint` → `AddSuggestedReplica`, which stages replicas + 1 through `UpdateServiceSettings`. It only works while the hint is visible, so a stale second click is refused. The UI then opens the staged changes sheet (Review & apply).
  - **Dismiss**: `POST …/replica-hint/dismiss` → `DismissReplicaHint` (30 days, also hides the Needs you row).
  - Both need the instance's `update` permission and use scoped `RouteScope` bindings. Controller: `App\Http\Controllers\Scaling\ReplicaHintController`.
- `ReplicaWarnings::usesSqlite()` is new: `DB_CONNECTION=sqlite`, or `DATABASE_URL`/`DB_URL` with an `sqlite:` or `file:` scheme, from config variables only.

## Files

New:
- `app/Support/Scaling/{ReplicaHint,ReplicaHintInput,ReplicaHintVerdict}.php`
- `app/Enums/Scaling/ReplicaHintRefusal.php`
- `app/Data/Scaling/{ReplicaHintFinding,ReplicaHintData}.php`
- `app/Queries/Metrics/ReplicaHintMetrics.php`, `app/Queries/ReplicaHints.php`
- `app/Actions/Scaling/{EvaluateReplicaHints,AddSuggestedReplica,DismissReplicaHint}.php`
- `app/Http/Controllers/Scaling/ReplicaHintController.php`
- `app/Console/Commands/Scaling/EvaluateReplicaHintsCommand.php`
- `database/migrations/2027_05_30_100000_add_replica_hints.php`
- `resources/js/features/scaling/replica-hint.tsx`
- `tests/Unit/Scaling/ReplicaHintTest.php`, `tests/Feature/Scaling/ReplicaHintTest.php`

Changed:
- `app/Models/ServiceInstance.php` (casts)
- `app/Data/Canvas/ServicePanelData.php`
- `app/Http/Controllers/Projects/{CanvasController,ProjectAnalyticsController}.php`
- `app/Queries/TeamAttention.php`
- `app/Services/Variables/ReplicaWarnings.php`
- `routes/projects.php`, `routes/console.php`
- `resources/js/features/service-panel/{service-panel.tsx,panel-target.ts,panel-target.test.ts}`
- `resources/js/features/analytics/project-resources.tsx`, `resources/js/pages/projects/analytics.tsx`
- `resources/js/types/generated.d.ts` (`make gen-types`)

Docs:
- `docs/README.md` (D153 row, between D152 and D154)
- `docs/15-observability.md` §2.5
- `docs/08-dashboard-ux.md` (Needs you list, panel)
- `site/content/docs/projects/scaling.mdx` ("When launchroom suggests another replica")
- `site/content/docs/observability/metrics.mdx` (one paragraph)

## Tests

- `make check-dashboard` on all of the files above with `TEST_DB=launchroom_test_cr5`. Pint, Rector and PHPStan are green.
- Pest: 50 tests pass. That covers the unit detection table (21 cases plus 5 stateful refusals plus determinism), the feature tests (finding and `since` kept, clearing, idle, no traffic, volume, SQLite, stopped, database, panel shown with exact copy, a viewer without actions, Resources prop only on Resources, Add a replica stages and the second click is refused, Dismiss for 30 days and back after, 403 for a viewer and 404 for another team, Needs you only after 24 h and not after a dismissal), plus `ProjectsHomeTest`, `ArchitectureTest` and `ScheduleMutexTest`.
- `tsc` is clean, `vp check` passes on the 4 touched TSX files, and the vitest run of `panel-target.test.ts` passes.
- The dev run found a lazy-loading violation (`activeDeployment`) that the tests didn't catch, because the test env doesn't prevent lazy loading. It is fixed by eager loading in `EvaluateReplicaHints`.

## Screenshots (looked at; `dev/screenshots/cr-d153/`, git-ignored)

- `{desk,desk-dark,phone}-panel.png` and `-panel-note.png`: the panel row.
- `{desk,desk-dark,phone}-resources.png`: the card above the metric cards.
- `desk-staged.png`: after Add a replica, the review sheet shows "replicas 1 → 2" and Apply.
- `desk-after.png`: the panel is back with "Changed" and Review & apply, and the hint is gone.

These come from a real dev project `e2e-cpu-hint` (a `traefik/whoami` image deployed on the control-plane dev server), with one hour of metric rows upserted, evaluated by the real action. The dev DB got the migration (`make migrate`). Afterwards I deleted the project through `DeleteProject` (and its seeded request rows) and dropped `launchroom_test_cr5`. I did not run `make dev-clean` because it would also remove other workstreams' e2e projects. Seed and screenshot scripts are in the same folder.

## Open points

- There is no hysteresis: one evaluation that misses resets `since`, so a hint that flaps never reaches Needs you. That is conservative on purpose. Add a grace window if it proves too strict.
- The Needs you row's `at` is the latest evaluation, so it passes the 7-day filter while the hint holds. Its age therefore reads as minutes, and the detail says how long it has been CPU-bound.
- On phones the buttons wrap under the icon column instead of under the text. It looks fine but could be aligned with the text.
- No API or CLI exposure. Workers are never hinted (queue depth isn't measured).
