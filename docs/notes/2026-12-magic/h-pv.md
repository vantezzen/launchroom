# Hand-off PV: site previews (D166)

## State

Done and verified end to end in the dev stack (2026-12-21): `e2e-preview` (node-hello) went live on fake server-1,
launchroomd took the capture (2880×1800 WebP, 17 KB, 2.3 s), the dashboard stored it (`source` `capture`) and the
project card shows it in light and dark. The browser container was gone afterwards.

Three bugs found by the real run and fixed:
- The reconciler removed `lr-system-browser` between create and start ("network not found"): it deletes managed networks
  without `launchroom.system`. The network now carries `launchroom.system=browser` (`ensureNetwork`, test updated).
- headless-shell ignores `--remote-debugging-address` and listens on 127.0.0.1 only. The container now uses the image's
  `/headless-shell/run.sh` (socat forwards :9222 on the container address to 127.0.0.1:9223); our port/address flags are
  gone (`browser.Entrypoint`, `browser.Args`; the guard compares against the same values).
- headless-shell starts without a page target: `pageTarget` opens one with `PUT /json/new?about:blank`.

Outside PV's area, for whoever owns import relay: `importrelay.EnsureNetwork` creates `lr-system-import` without
`launchroom.system` too, so the reconciler can remove it while no import container is attached. Same one-line fix.

Cleanup: `make dev-clean PROJECTS="e2e-preview"` ran. No e2e projects, site previews or browser containers are left.
Note: dev-clean dropped every workstream test database, including `launchroom_test_lv` (LV may need to recreate it).
Fake server-1 keeps `LR_BROWSER_ALLOW_LOCAL=on` (dev/compose.server.yml) and the current launchroomd build.

## Files

launchroomd
- `daemon/internal/state/screenshot.go` (spec, result, reasons, WebP scalar), `task.go`, `enums.go`, `messages.go`,
  `vocabulary.go`
- `daemon/internal/browser/browser.go` (container shape shared by launchroomd and the guard)
- `daemon/internal/screenshot/{screenshot,proxy,cdp}.go` + `screenshot_test.go`
- `daemon/internal/guard/container.go` (class `browser`, `checkBrowser`) + `browser_test.go`
- `daemon/internal/firewall/{ruleset,firewall}.go` (chain `browser`) + `TestBuildBrowserChain`
- `daemon/internal/{names,policy,config}`, `daemon/internal/backup/remotefile.go` (exported `AlwaysBlocked`, `PublicAddr`)
- `daemon/cmd/launchroomd/{runtime,screenshot}.go`, `systemimages_test.go` (browser pin is now printed)
- `protocol/fixtures/v1/task-lease.screenshot.json`, `task-completion.screenshot.json`,
  `task-completion.screenshot-skipped.json`; schemas regenerated (+ `site/public/schema`)
- `deploy/control-plane/images.env` (`LR_BROWSER_IMAGE`), `deploy/release/check-pins.sh`, `dev/compose.server.yml`

dashboard
- Protocol: `Data/Protocol/V1/ScreenshotResult.php`, `Tasks/ScreenshotSpec.php`, `Tasks/ScreenshotViewport.php`,
  `TaskResult.screenshot`, `TaskSpec` map, `DaemonTaskType::Screenshot`, `DaemonFeature::Screenshot`,
  `DaemonTasks::attempts` (1)
- Model/policy/enum: `Models/SitePreview.php`, `Policies/SitePreviewPolicy.php`, `Enums/SitePreviewSource.php`,
  `Deployment::sitePreview()`, `InstanceSettings.site_previews`, `AuditAction::SitePreviewsChanged`
- Migration `2027_06_21_200000_add_site_previews.php`
- Actions `Actions/SitePreviews/{StartSitePreview,RecordSitePreview,FallBackSitePreview,PruneSitePreviews,UpdateSitePreviewsSetting}.php`
- Jobs `Jobs/SitePreviews/{CaptureSitePreviewJob,SitePreviewFallbackJob}.php`, listener
  `Listeners/SitePreviews/CaptureSitePreviewOnLive.php`, `RouteFinishedDaemonTask` (Screenshot → RecordSitePreview)
- `Services/SitePreviews/SitePreviewStore.php`, `Services/Projects/{FaviconFetcher,SiteFacts}.php` (`site()` = icon +
  title + og:image in one page load; `fetch()` unchanged for project icons)
- Images/HTML: `Support/Images/{Jpeg,PreviewImage}.php`, `Support/Html/PageMeta.php`
- Serving: `Http/Controllers/SitePreviews/SitePreviewController.php`, route `deployments.site-preview`
  (`routes/deployments.php`)
- Setting: `SystemController::updateSitePreviews`, route `PUT settings/system/site-previews` (`system.site-previews`),
  `Data/SitePreviews/SitePreviewsSettingInput.php`
- Data: `Data/SitePreviews/SitePreviewData.php`; fields on `DeploymentSummaryData.preview`,
  `ProjectSummaryData.preview`, `PreviewData.sitePreview`; builders `DeploymentSummaries`, `ProjectSummaries`,
  `Previews/PreviewList`
- Schedule `launchroom:site-previews:prune` daily 04:55 (`Console/Commands/PruneSitePreviewsCommand.php`)
- Frontend: `components/site-preview.tsx`, `features/site-previews/site-previews-setting.tsx`,
  `features/design-gallery/pv-site-preview-states.tsx` (registered in `pages/dev/design.tsx`, id `site-previews`),
  `pages/projects/index.tsx`, `pages/projects/previews.tsx`, `pages/settings/system.tsx`, settings search keywords;
  `preview: null` added to deployment fixtures in `list-head.test.ts`, `stopped.test.ts`, `deploy-failure-states.tsx`,
  `st-static-states.tsx`
- Tests: `tests/Feature/SitePreviews/SitePreviewTest.php`, `tests/Unit/Support/Images/JpegTest.php`,
  `tests/Unit/Support/Html/PageMetaTest.php`

docs
- `docs/09-security.md` R63 (+ R32), `docs/03-daemon-protocol.md` §13.10 and task table, `docs/README.md` D166,
  `docs/05-networking-ingress.md`, `docs/07-data-model.md`, `docs/08-dashboard-ux.md` §13, `daemon/README.md`
- User docs: `site/content/docs/projects/site-previews.mdx` (+ `meta.json`)

## Contract for LV (deployment page and live view)

`DeploymentSummaryData.preview: SitePreviewData | null`. Null: no preview started (not live yet, no public domain,
setting off). Otherwise:

```ts
type SitePreviewData = {
  pending: boolean;            // capture or fallback still running
  source: 'capture' | 'og_image' | 'icon' | null; // null + !pending: nothing found
  host: string;                // the domain pictured
  imageUrl: string | null;     // dashboard path with ?v=<hash>, checks view on the deployment
  width: number | null; height: number | null;    // pixels of the stored image (capture: 2880×1800)
  iconUrl: string | null;
  title: string | null;        // page title, plain text, render as text
  reason: string | null;       // 'protected' (never fetched), 'no_server', 'task', or a screenshot reason
  takenAt: string | null;      // ISO time it finished
};
```

Component: `import { SitePreview, sitePreviewState } from '@/components/site-preview'`.
`<SitePreview preview={deployment.preview} host={fallbackHost} variant="page" />` renders a 16:10 frame naming the
address; `variant="card"` (default) positions itself absolutely inside a 150 px `ObjectCard` media stage.
`sitePreviewState(preview)` returns `'picture' | 'icon' | 'nothing' | 'waiting'`. Timing: the capture starts 60 s after
`DeploymentStatusChanged → Active` (`CaptureSitePreviewOnLive::DELAY_SECONDS`) and takes up to ~10 s plus image pull;
a "You're live" screen can show `waiting` and reload the deployment props (there is no broadcast for preview changes
yet; reload on `deployment.updated` or poll).

## Decisions

- Task on a team server, not the control plane; prefers a server running the deployment. One attempt, 600 s deadline;
  a task that never runs fails and goes to the fallback.
- Isolation copies the import relay (D142): own bridge `lr-system-browser` (10.232.3.0/24), nftables chain `browser`,
  filtering CONNECT/GET proxy in launchroomd on the gateway (:15434) with public-address pinning; the guard admits the
  container only in its exact shape.
- Never behind preview/environment protection or IP allow-lists; no bypass header is given to the browser. Protected PR
  previews therefore keep the address card.
- A capture whose final URL is the dashboard host is dropped (sign-in pages).
- Result inline as base64 WebP ≤ 768 KiB, rebuilt by `Webp::normalize` before storing. og:images rebuilt by
  `Png`/`Webp`/new pure-PHP `Jpeg` (drops APPn/COM, refuses arithmetic/lossless).
- Project cards show the picture instead of the mini canvas only once a preview row exists.
- Setting lives on Settings → System (owners), default on.

## Tests run

- `make test-daemon PKG=./internal/screenshot/... ./internal/guard/... ./internal/firewall/... ./internal/state/...
  ./internal/config/... ./cmd/launchroomd/...`: pass. `make lint-daemon` on those plus `./internal/backup/...`,
  `./internal/browser/...`: 0 issues.
- `make check-dashboard TEST_DB=launchroom_test_pv FILES=…` (all PV PHP files, ProjectIconTest, arch tests,
  PolicyDiscovery, ControlPlaneOps): Pint, Rector, PHPStan clean; 104 tests pass. tsc and `vp check` clean on the touched
  frontend files.
- `tests/Arch/SourceRulesTest.php` has two failures from another workstream: `app/Actions/Recoveries/TrackRecoveries.php`
  (status mass-assigned) and `app/Queries/RecoveryStories.php` (restated status set). Not touched by PV.
- Screenshots looked at: gallery at desktop light and dark and at 390 px.

- After the e2e fixes: `make test-daemon PKG=./internal/browser/... ./internal/guard/... ./internal/screenshot/...` pass,
  `make lint-daemon PKG=./internal/screenshot/...` 0 issues. `make gen-protocol` and `make gen-types` re-run.

## Unverified

- The fallback with real data: in dev it finds nothing, because SafeHttpClient refuses the `.localhost` loopback
  addresses (correct). Covered by Pest only.
- dockerd-guard against the real browser container (fake servers run without the guard; unit tests only).
- Preview environment cards with a real capture (protected by default, so they keep the address card).

## make dev-status (end)

```
Running: dashboard, git-fixtures, horizon, mailpit, postgres, reverb, scheduler, server-1, valkey, vite, zot (total 9.5% CPU)
Optional parts running: none
Fake server-1: 3 running / 3 containers, images 809.7MB, nothing reclaimable
```
