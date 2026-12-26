# Hand-off LV: the live moment (D166, wave B)

## What changed

- **"You're live"** replaces the first-live card. It floats at the top right of the canvas (380 px). On phones it is the first item of the service list and scrolls with it. It shows the site preview, "You're live" with a check that draws once, "web went live in 1m 12s", the address as a link with copy, **Visit** (primary), the next steps that still apply, and a footer link to the deployment. It takes no focus, hides while a service panel is open, and closes with ✕ or Esc for the whole team.
- **When it shows** (`App\Queries\LiveMoment`): the deployment is its instance's first go-live, still `active`, less than 60 min ago, not dismissed, and the service has a public address (custom domain first, else the generated one; redirects never count). One of these must also hold:
  - it is the project's first site (no service with an address in the project went live before it; a tie in the same second goes to the lower id)
  - `services.from_template` is set
  - `services.imported_from` is set

  It never shows in preview environments. Services that went live together show as one moment (`alsoLive`).
- **Toast**: "web is live" now has **Details** and **Visit** (sonner draws `cancel` left of `action`). Visit opens `DeploymentUpdatedData.url`. A private service gets Details only. A moment's toast stays quiet while its canvas is open (`DeploymentUpdatedData.liveMoment` plus `showLiveMomentsOn(env)`). Progress toasts are no longer quieted, because the first-deploy card is gone and the node strip shows progress.
- **Deployment page**: a live site gets **Visit** as the primary action (first on phones). Runtime logs, Roll back and Redeploy stay outline. The overview card puts the picture left of the facts, and the picture opens the site while it is live. Finished deployments drop the Status and Duration facts. The summary strip keeps its caption only for a replaced deployment or a service that isn't running, and the probation line moves into the strip. If a preview's state is "nothing", the overview shows no picture column.
- **Canvas node**: a node that goes from progress to active while on screen cross-fades its status, draws the check (240 ms), and returns to the dot after 4 s (`useGoLive`). The first deploy's running segment no longer pulses.
- **Design system**: §1.7 now reads "celebrate a concrete result once, by showing the result". §8 has a "live moment" bullet, and its "not allowed" list gains particles, sound and pulsing step segments. §13.4 covers the toast's second choice and §13.7 the components.

## Files

Backend
- `dashboard/database/migrations/2027_06_22_100000_add_live_moment.php` (`services.from_template`, `deployments.live_moment_dismissed_at`)
- `dashboard/app/Queries/LiveMoment.php`, `dashboard/app/Data/LiveMoment/LiveMomentData.php`, `dashboard/app/Actions/LiveMoment/DismissLiveMoment.php`, `dashboard/app/Http/Controllers/Projects/LiveMomentController.php`
- `routes/projects.php`: `POST p/{project}/{environment}/-/live-moment/dismiss` (`projects.live-moment.dismiss`, `view` on the environment, throttle 60/min)
- `CanvasController`: the `liveMoment` prop
- `BroadcastDeploymentStatus`, `DeploymentUpdated`, `DeploymentUpdatedData`: `url` and `liveMoment` on going live
- `AddTemplateToEnvironment` and `CreateProjectFromTemplate` set `from_template` (now inside a transaction)
- `Service` and `Deployment` docblocks and casts
- Removed: the `onboarding.first-app` and `onboarding.first-app.dismiss` routes, `OnboardingController::firstApp`/`dismissFirstApp`, `DismissFirstAppCard`, `FirstApp::card`, `OnboardingChecklist::firstAppSeen`. `FirstApp::for` stays for Get started. The `firstAppSeenAt` stored state is now unused but harmless.

Frontend
- New: `components/live-check.tsx`, `features/projects/live-moment.tsx`, `features/canvas/use-go-live.ts`, `features/design-gallery/lv-live-moment-states.tsx` (gallery id `#live-moment`)
- Changed: `pages/projects/canvas.tsx`, `features/canvas/canvas-list.tsx` (`header`), `features/canvas/service-node.tsx`, `features/canvas/first-deploy-strip.tsx`, `features/deployments/deploy-toasts.tsx`, `features/deployments/overview-card.tsx` (`pagePreview`), `features/deployments/deployment-stage.tsx`, `pages/projects/deployments/show.tsx`, `pages/dev/design.tsx`, `resources/css/app.css` (`animate-check-draw`)
- Deleted: `features/projects/first-live-card.tsx`
- Regenerated: `make gen-types` was run last, after all source changes.

Docs
- `docs/design-system.md`: §1.7, §8, §13.4, §13.7
- `docs/README.md`: D166 row, item (7)
- `docs/08-dashboard-ux.md`: §3.1 bullet, new §13 "The live moment" bullet
- `docs/design/flows.md`
- Site: new `site/content/docs/projects/youre-live.mdx` (added to `meta.json`), and `getting-started/first-deploy.mdx` §5 updated

Screenshots: `dev/screenshots/lv-d166/` (`run.sh`, `shots.py`, `lib.py`). Outputs in `shots/`: `gallery-{light,dark}`, `gallery-phone-{light,dark}`, `golive-{light,dark}` (the node mid go-live).

## Decisions

- The PV contract had everything LV needed. No PV backend file was edited. `SitePreview` is used as it is: LV passes a synthetic `pending` preview for the first minute, and a `nothing` preview with `reason: 'off'` when site previews are off. It shrinks the frame for the icon and nothing states with an `aspect-*` class.
- Dismissal is per deployment, for the team, so a later template going live in the same project shows a new moment. Anyone who can view the environment may close it.
- The moment needs a public address: without one there is nothing to show or visit, so the toast covers it.
- There is no node picture, because canvas nodes show no preview. "The preview updating" happens inside "You're live" (a cross-fade from waiting to the picture, polled every 5 s for up to 4 min, since PV has no broadcast for pictures) and on the deployment page (polled while "being taken").
- A restart (progress → active) also plays the node check. The status goes from progress to active there too, so this was left as it is.
- The deploying state of the old card was dropped. The node's first-deploy strip (U30) already shows the steps.

## Tests

- `make check-dashboard TEST_DB=launchroom_test_lv` on all touched PHP files and these tests: `tests/Feature/Projects/LiveMomentTest.php` (new, 7 tests), `Instance/FirstAppTest`, `Instance/OnboardingTest`, `Blueprints/TemplatesTest` (asserts `from_template`), `DeploymentsUi/RealtimeAndPaletteTest`, `Projects/PolicyMatrixTest`, and `tests/Arch`. Result: Pint, Rector, PHPStan and tsc clean, 81 tests pass. The two known `SourceRulesTest` Recoveries failures did not show up in this run.
- `vp check --fix` on every touched frontend file: no warnings.
- The test DB `launchroom_test_lv` was dropped afterwards.

## Unverified

- No end-to-end deploy. The dev DB has no projects or deployments, and the Docker budget was shared with PV. The following are covered only by Pest and the gallery: the real canvas with a moment, a real toast with Visit, `showLiveMomentsOn` against a live socket, and the deployment page with a real picture. Suggested check for INT: deploy `e2e-live` (an image with a generated domain), watch the canvas and toast, then run `make dev-clean PROJECTS="e2e-live"`.
- Esc closes the moment unless a `[role=dialog|menu|listbox]` is open. Its interplay with the canvas's own keyboard shortcuts was not tested in a browser.
- I ran `php artisan migrate --force` on the dev DB to apply `add_live_moment`. It was not `migrate:fresh`.
- PV's D166 row in docs/README has no separate refs/status columns (its refs are inline). I appended item (7) inside it as it is.

## make dev-status (end)

```
== Running containers (CPU % of one core, memory / limit)
  launchroom-dev-dashboard-1      0.00%  151MiB / 1GiB
  launchroom-dev-git-fixtures-1   1.96%  10.83MiB / 256MiB
  launchroom-dev-horizon-1        0.13%  426.2MiB / 1.5GiB
  launchroom-dev-mailpit-1        0.00%  16.32MiB / 128MiB
  launchroom-dev-postgres-1       2.71%  173.4MiB / 2GiB
  launchroom-dev-reverb-1         0.00%  72.7MiB / 256MiB
  launchroom-dev-scheduler-1     15.74%  129.7MiB / 512MiB
  launchroom-dev-server-1-1       9.38%  522.2MiB / 4GiB
  launchroom-dev-valkey-1         0.47%  9.574MiB / 512MiB
  launchroom-dev-vite-1           1.88%  1.242GiB / 2GiB
  launchroom-dev-zot-1            0.19%  56.72MiB / 1GiB
  total                          32.5%
== Optional parts running: none
== Fake servers: launchroom-dev-server-1-1: 3 running / 3 containers
== Test databases: 5 databases, 149 MB (launchroom_test_lv dropped); dev database 583 MB
```
