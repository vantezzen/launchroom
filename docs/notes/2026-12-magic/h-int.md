# Hand-off INT part 1: fixes and the live e2e check

**Docker hung partway through part B (around 21:30 UTC, 2026-12-21).** `docker ps`, `docker version` and `docker exec … psql` stopped answering. The host was short on memory: 472 MB free, 9 GB in the compressor. Per the rules I didn't restart anything and stopped all Docker work. Everything after "You're live, waiting" below is **not verified**, and **cleanup has not run**.

## A. Code fixes (done)

1. **Server test, usable cores** (`daemon/internal/servertest/cores.go`, new):
   - `UsableCores(affinity, procRoot, cgroupRoot)` takes the minimum of:
     - the affinity CPUs (`runtime.NumCPU`, which reads the mask at start);
     - the cgroup v2 `cpu.max` quota÷period on launchroomd's own cgroup and every parent up to the mount;
     - cgroup v1 `cpu.cfs_quota_us`/`cpu.cfs_period_us` at the mount root.
   - It rounds up, never goes below 1, and is capped at 1024.
   - `Tester` gets `Options.CgroupRoot` and `Options.Affinity`. The all-core phase and `cpu.cores`, which drives "All N cores" and its warning in `ServerTestReference`, use that number.
   - Why it walks the parents: the dev fake server runs launchroomd in `/init`, whose `cpu.max` is `max`, while the 2-CPU limit sits on the namespace root (checked live: `200000 100000`). This is also why Go's own GOMAXPROCS reported 12.
   - Tests: `cores_test.go` has 13 table cases (v2 root, a parent of the own cgroup, the tightest level, fractions, tiny quota, v1, garbage, a path leaving the root) plus `TestRunUsesUsableCores`. The existing test now points at a fake cgroup root.
   - `make test-daemon PKG=./internal/servertest/...` ok. `make lint-daemon PKG=./internal/servertest/...` 0 issues.
   - Docs: `docs/03-daemon-protocol.md`, the `server_test` row.
   - Not re-run on the dev server (needs `make dev-daemon`). Expect "All 2 cores" there now.
2. **QC, CPU line**: `HandledForYou::cpu(Server, ?HostStealData)`.
   - It reads `HostSteal::forServers()` once for all servers.
   - Sustained steal gives Warning with `line` + "." and links to the server. Otherwise Active with `line` + ".". It returns null while `line` is null.
   - Placeholders removed. docs/08 §26 updated.
3. **QC copy**:
   - The security updates unit is now "security update(s) in 30 days". It is used by the row and by the verdict facts (gallery fixture too).
   - The needs-you row came from the `control_plane_degraded` alert title, "launchroom has trouble on <server>". `ControlPlaneDegraded` now builds the title from what fails:
     - services down first, then out of memory, then a dashboard that doesn't answer, then restarts;
     - one service reads "Horizon isn't running on control plane"; two read "X and Y aren't running on …"; more read "The dashboard, Horizon and 2 more aren't running on …";
     - the other cases read "The dashboard doesn't answer on …" and "launchroom restarted Horizon on …".
   - The rule label "launchroom itself has trouble" (settings, alert docs) and the summary sentences are unchanged. Firing alerts pick up the new title on their next evaluation, since `fill()` rewrites it.
   - The verdict shows no facts line while something needs you (`handled-view.tsx`), so the lone "4 servers" is gone. docs/08 §26 says so.
4. Tests:
   - `make check-dashboard FILES="app/Queries/HandledForYou.php app/Services/Alerts/Conditions/ControlPlaneDegraded.php tests/Feature/Systems/HandledForYouTest.php tests/Feature/Alerts/OpsAlertRulesTest.php resources/js/features/handled/handled-view.tsx resources/js/features/design-gallery/qc-handled-states.tsx" TEST_DB=launchroom_test_int`: Pint, Rector, PHPStan and tsc clean, 21 tests passed.
   - New tests: "the CPU line comes from the last hour of steal" and "control_plane_degraded names the services that aren't running in its title". Title asserts were added to the existing control_plane_degraded test.
   - `vp check --fix` clean on both TS files.
   - Not tested: no Pest test covers the security updates unit wording.

No generated sources changed: no Data shapes, enums or protocol types. So `gen-types` and `gen-protocol` aren't needed for these fixes.

## B. Live check (partial)

Setup:
- `dev/screenshots/int-magic/`: `live.py` has modes watch, esc, close, redeploy, pages and url; `run.sh` runs it in `launchroom-dev-ui1-playwright`.
- `first-deploy.sh` runs `launchroom:dev:deploy-app --name=e2e-live --fixture=node-hello --without-database --replace` and opens the canvas as soon as the project exists.
- `canvas.sh` prints the canvas path. Canvas URLs use public ids, not slugs.

Verified on a real first deploy (`dpl_01MAD81VZ5AMYWW2J82SSZNGG0`, live in 43 s on the control-plane fake server):
- The canvas was open while the deploy ran: `shots/live-0-deploying-{light,dark,phone}.png`.
- **"You're live" appeared without a reload** the moment the deployment went active (21:28:37): `shots/live-2-waiting-{light,dark,phone}.png`.
  - Waiting state: "Taking a picture of the site" in a frame named after the address, "node-hello went live in 43s", the address with copy, **Visit** as the primary action, next steps, and "Deployment details".
  - Light and dark desktop look right.
- The generated domain is `node-hello-production.e2e-live.localhost`, and the address and Visit show it.

**Bug found and fixed**:
- On phones the "You're live" card was squeezed by the scrolling list (a flex column with `overflow-y-auto`) and clipped its footer. "Deployment details" was cut off; see `live-2-waiting-phone.png`.
- Fix: `shrink-0` on the card in `features/projects/live-moment.tsx`.
- Not re-shot, and `vp check` hasn't run on it.

Go-live on the node: `live-1-golive-light*.png` was taken 0.1 s and 0.7 s after the card showed. Both show the plain "Live" dot, no check, so the node's go-live either played before the card arrived or didn't play on this path. **Unverified.**

Not verified (Docker hung while the watch script waited for the picture):
- The real picture about 60 s later, and whether it needs a reload.
- Where Visit actually opens. The href is `https://<host>`, from the code.
- Esc and ✕ dismissing it, and staying dismissed after a reload.
- The redeploy toast with Visit and Details, and no "You're live".
- The deployment page header with the picture, Visit primary, Visit first at 390 px.
- The project card picture.
- QC leftovers: the Activity "Recoveries" row and the Reverb refresh of the badge or dialog.

The remaining modes are ready to run in this order once Docker answers. Set `LR_CANVAS=$(dev/screenshots/int-magic/canvas.sh)` first:
1. `run.sh esc`
2. reset `deployments.live_moment_dismissed_at` to null for that deployment
3. `run.sh close`
4. `run.sh redeploy <deployment path>`
5. `run.sh pages <deployment path>`
6. `run.sh url "/projects?handled=1" handled dialog`

For a recovery, kill the app's process inside fake server-1's nested Docker (`docker exec launchroom-dev-server-1-1 docker kill -s KILL <container>`). launchroomd restarts it, and a story appears after 2 min (`SETTLE_SECONDS`).

## Cleanup still owed (needs Docker)

- The `e2e-live` project and its workload on fake server-1: `make dev-clean PROJECTS="e2e-live"`. That also drops `launchroom_test_int`.
- A playwright container `launchroom-dev-int-magic-watch-*` may still be running. It ends by itself (`--rm`), at most 5 min after Docker recovers.
- No extras were started.
- Possibly left over: I once ran `gofmt` in a plain `golang:1.27` container (`--rm`, unlabelled) instead of the compose `go` service. If that image wasn't on the machine before, it was pulled then. It is not a `launchroom-dev*` object.

## make dev-status

- At the start: core stack up, total 6 % CPU, no extras, heavy lock free, fake server-1 with 3 containers.
- At the end: **not available** (Docker unresponsive).
