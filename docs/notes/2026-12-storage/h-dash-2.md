# Hand-off dashboard, part two (D170)

Everything in the contract's section 10 table now asks the planner, plus the check of a restored dashboard (5.5), storage names, the fixes from the review of part one and the downtime question. Nothing is committed. In tests and in the browser every report and task result was faked in the database.

## Open points

1. **No time of the last change.** `StorageFolder` and `VolumeUsage` don't carry one, so "Pick the current data" shows sizes only. This needs a protocol change.
2. **Unknown sizes.** A restore in place without a known size is refused. Copies, upgrades and imports with an unknown size start anyway: they write to a new place or take a backup first, and an import from a URL has no known size.
3. **Folders on a storage the restored dashboard doesn't know** aren't reported. The disk shows up as a found disk with our marker and is checked once it is added.
4. **Warnings that need no yes** (slow, network, not tested) show in the restore dialog and the move dialog. The Storage step shows only the speed mark on the card.
5. Restoring as a new service without a choice is checked only when the team has one server. Otherwise the first deploy picks the server.

## Built

- **Restores** in place, as new and to a point in time: plan when shown and under the lock, "Where the data goes" in the dialog, the switch to another storage with the old location as a copy (`restored`), and the way back when it fails. A lost storage is named, no backup of it is promised, and a disk can be set up from the dialog.
- **Verification** is skipped with a reason when there is no room. That neither raises nor clears an alert.
- **The Storage step** in Replace server, server moves, the control-plane move and recovery: own disk, a storage, or left out. Left-out services keep their record on the old server and can be restored later from the replaced server's page. The old storage stays with its old server.
- **Copies, upgrades, imports, a bucket's switch to its copy**: room checks and the right storage, see docs/14 §19.4.
- **Restored dashboard**: `volume_doubts`, a hold per service, "Pick the current data" as the first recovery step.
- **Names** on canvas nodes, Backups rows, the Backups tab and retired data.
- **Moves**: leave volumes out, honest downtime range, an estimate after every live pass, the `waiting` status with "Stop and move", alert, audit entry.
- **Fixes**: a found disk is offered for formatting only when it is blank, unmounted disks can be used as they are, "backup destination" instead of "storage" for backups.
- **Docs**: 05, 07, 08 §27, 14 §5.2 and §19, and the user docs on storage, restores, Replace server, moving, alerts.

## Decisions to check

- The downtime question comes above twice the accepted time and never below two minutes (`StorageMoveTime`). A first pass that took over a minute is followed by another before it counts.
- Replace server without any storage shows the step only when the new server has no room.
- A service left out of a server move keeps running on the old server, which can't be retired until it is moved. The control-plane move doesn't offer it.
- Volumes of stopped or held services stay in the state sent to servers.
- Data under the usual name on another server isn't questioned after a restore. Bucket copies and old server moves leave it there.

## Seen in the browser (local dev, faked data)

Screenshots in `dev/screenshots/storage-s4/`, light, dark and 390 unless noted: restore as new, in place and with the disk gone; the Storage step in Replace server and in a server move; a move that waits for a yes; Storage, a missing disk, the refused removal. Light only: leaving a service out, the replaced server's page, Backups, the canvas. The gallery (`/dev/design#storage`) has the rest, including "not mounted", no room, several volumes and data in two places.

Found there and fixed: a refused replacement showed no message; the restore dialog promised a backup of a disk that is gone; a storage that isn't connected showed free space in the Storage step.

## Only tested

- The restore's switch and its way back, all three outcomes of Replace server (also with one volume on each kind of disk), moves with left-out services, an installation without storage (same tasks and state as before).
- Recovery with data in two places, copies and upgrades without room, everything after "Stop and move".

## Not verified

- Anything with a real server: no restore, move or replacement ran against launchroomd.
- The recovery page, the control-plane move and the copy sheet's "no room" message in the running app. Recovery mode would have changed the shared dev dashboard, so only its parts were seen in the gallery; the "no room" message was not seen at all.
- The user docs in a browser (lint and format pass, no site build).

## Checks

- Pest on Arch, Storage, Backups, Moves, Servers, Instance, Transfers, Databases, Imports, Buckets, Canvas, Alerts and the route coverage: 1228 passed, 8 skipped (they need live accounts). AppUpdates and Contract: 250 passed. After the last PHP change, Servers and StorageStepTest again: 215 passed.
- PHPStan, Pint and Rector on the changed files, tsc, `vp check`, the frontend tests, site lint. The OpenAPI document is unchanged. No full suite.

## Dev dashboard

The migration `2027_06_24_110000` ran there; unused columns of an earlier version were dropped by hand, so the table matches the file. The test team `e2e-storage` and everything in it is deleted. The storage `e2e-disk` on server-1 isn't mine and is untouched.

## Third round: file details, eight fixes, copies that differ

**Open**

- The scripted cancel test (while copying, and during the last changes) and removing the e2e-storage projects and disks wait until server-1 is free. Nothing was done on server-1 in this round. The shared dashboard and database did change: see the end.
- Eight Contract tests fail, all on protocol changes that aren't matched yet. `target_differs` is in the Go code and in the dashboard, but `protocol/schema` was not regenerated (1 test). `storage_claimed`, `storageClaims` and `streamTransfer` are in the schema and have no dashboard side yet (7 tests).
- Copies whose deletion was already requested aren't held back when the disk goes away afterwards.

**Built**

- `fileDetails` from backups, restores, verifications, exports and imports. Shown only when something is missing: a warning for a Bucket, one line in the details for others.
- A move stopped by its disk says what is wrong with that disk (missing, swapped, read-only, or the storage's own error).
- The first speed test starts when the server reports the storage ready, up to three times, without launchroomd's words. Storages from before aren't tested by themselves.
- "Waiting for data-disk" and "Moving to data-disk" as service statuses, with a link to the storage.
- No Delete for an old copy while the current storage isn't ready, refused in `DeleteStorageCopy` too.
- "Keep moving" and "Cancel move"; the popover closes when the move can't be cancelled any more. The move dialog keeps its height. Same names get their project. Recommended needs a measured reason, and an untested disk ranks like a fast one.
- The downtime estimate uses the wall time of the whole last pass, reading back included. The estimate before the copy adds reading too.
- `target_differs` ends the move at once and suggests checking the disk. No old copy is offered.
- Two more queries on the canvas and in the panel (storages and moves of the shown services); the query budget test was raised from 55 to 57, 65 to 67 and 84 to 86.

**Seen in the browser** with faked data (`dev/screenshots/storage-s4/`): waiting status, attention list, Volumes settings and Storage page with the disk missing (light, 390), moving status (light, dark), the move dialog with both targets (light, 390, same button position), a Bucket backup without details (light), the storage gallery (all three).

**Only tested**: the first speed test, the refusal to delete, a copy that differs, moving back. **Not seen or tested**: the cancel popover closing by itself while it is open.

**Checks**: Pest on Arch, Storage, Canvas, Backups, Transfers, Moves, Projects, Hibernation, Servers, Contract, Api: 1315 passed, the 8 above failed. PHPStan, Pint, Rector, tsc, `vp check`, 646 frontend tests, site lint and format. The OpenAPI document gained `details`; the CLI is unchanged.

**Dev dashboard**: migration `2027_06_24_120000` ran, and its check constraints were widened by hand for `not_copied`, so they match the file. Horizon and the scheduler weren't restarted, so they may still run older code: `make restart-workers`. My test team is deleted.

## Fourth round: copies between servers (S5), claims, the private network and images before a stop

**Not verified**

- Copies between servers over 100 GB. The largest real one was 2.1 GB.
- Another processor on a real server: both test servers are arm64. The registry's answers were faked in tests.
- **Connect again** as a button in a browser: its action ran for real, the button only in the gallery.
- An app that uses `TRUSTED_PROXY_ADDRESSES` starts again twice when an edge gets another address: once without the old one, once with the new one.

**Found and fixed on real servers**

- A move stopped a service although the target had lost its private network login and couldn't load the image. The planner looked only at the stored address, and a server that lost its login never got a new key.
- An empty volume couldn't be copied between servers: launchroomd leaves out a file count of zero, and the dashboard took that for a difference.
- A move waited up to a minute between its steps. Reports now move it on.

**Built**

- New keys by themselves (`RejoinMesh`, docs/05 §2), Connect again, images before the first stop (`MoveImages`, docs/14 §13.2 step 1), the platform check (§13.3).

**Tried on server-2 and server-3**

- Postgres (2.1 GB of files) and a Bucket with 3,000 objects there and back, launchroomd killed once on each side: rows, objects and content types right, source unchanged.
- Login lost (state file deleted): new key after 2 min 10 s, connected 20 s later. Node expired in Headscale: no key by itself, a new address after asking for it.
- `traefik/whoami` (scratch) with a volume: `true` ended with 127 and counted as loaded, and the move went through.
- The target lost its login right before a move back: the service kept running for 2.5 minutes, the target came back as 100.64.0.6 instead of .2, and the move finished by itself.

**Dev dashboard**: migration `2027_06_24_150000` ran. The e2e project, its volumes and images and my test user are deleted, server-3 has the build role only, and server-2, server-3, headscale and nat-router are stopped. server-2 is now 100.64.0.6 and server-3 100.64.0.5.

## Fifth round: network storage (S3)

**Not verified**

- Copies between servers over 100 GB (S5). The largest real one was 2.1 GB.
- A share used by two real servers, a real NAS, a public address and an address change on a real share: tests and the gallery only. One real server and the dev NFS server were used.
- "Restart the server" as the way out after a storage changed its address. Nobody has tried it (h-go-3.md).

**Open**

- The dashboard reads both addresses of a moved storage from launchroomd's sentence, because the report has no field for the old one (`StorageWords::moved`, `storage.go` `probeFailed`). Two fields would be sturdier.
- While a share is silent, a running service on it still says Running. The Storage page, the sidebar and the alert say what is wrong, and so do Stop and Restart.
- The setup shows one line instead of the contract's three steps, because the server reports none.
- `domain-card.tsx` opens its confirmation the way the service menu did (next section). Not touched.

**Found and fixed**

- Clicking **Stop…** or **Restart…** in a service's menu could do nothing: the closing menu took the focus back and the confirmation closed at once. Seen in Chromium with the mouse, not with the keyboard. It now opens after the menu has closed.
- After Stop on a silent share the toast said "is stopped" while the container still ran.

**Built**

- Backend, dialog, Connection section, address change, public confirmation, warnings before the private network takes over an address, texts and docs (docs/14 §19.8, 09 §6.7, 08 §27, 07, README D170, the user docs).
- No restart is suggested when a storage moved by itself. The page names both addresses.

**Tried for real** on server-1 with `make dev-nfs`

- A name that doesn't exist, then `nfs:/` pasted into the address: set up, speed test, Postgres deployed on it.
- NFS packets dropped: the page said "Doesn't answer" after 10 to 40 s and Postgres kept its container. Stop didn't end it (Docker gave up on the kill). It stopped by itself once the packets went through again.
- An old dockerd-guard (the dev server restarts it only together with launchroomd, and the binary was replaced twice) and an old storage tools image both ended as "didn't find" or "didn't finish". Neither says that the server's own parts are out of date.

**My mistake**: from 01:21:12 to about 01:23:45 on 2026-12-27 the share was silent while the Go builder's integration stack ran. The check listed it, but the command didn't wait for the answer. Reported at once; failures there from those minutes need another run.

**Screenshots** (`dev/screenshots/storage-s4/`): `nfs-4.png` (setup, refused), `nfs-5.png` (set up), `silent-storage.png`, `silent-stop.png`, `gn-public-{light,dark,390}.png`, `gn-form-*`, `gn-section-*`, `gn-change-*`.

**Dev dashboard**: migration `2027_06_24_160000` ran, the storage tools image is pinned again in `dev/.env`. My project, storage, user, `launchroom-dev-nfs-1` with its volume and `launchroom-dev-storage-shots` are gone.

## Sixth round: disks to another server (S6), one volume on several servers (S7)

Contract: [contract-2.md](contract-2.md) §3 and §4. The old "Open" points of the fifth round are solved: both addresses come from `StorageStatus.moved` and the server with a claim from `claimedBy`, so no sentence is read any more; a running service on a silent share shows the warning next to "Running"; `domain-card.tsx` opens its confirmation after the menu has closed.

**Not verified**

- Copies between servers over 100 GB.
- A real NAS, a real block storage volume, a public address and an address change on a real share.
- "Restart the server" after a storage changed its address.
- Two servers with separate kernels: the fake servers share one.
- A server without power. launchroomd was frozen on it, and its Postgres kept running.

**Open**

- **An app volume whose server changed can't be deleted.** launchroomd says it "belongs to another service". A volume gets its owner labels only from a workload in the same NodeState, and after a hand-over the workload comes a moment later (`daemon/internal/reconcile/diff.go`, `reconcile/volumes.go`). The lead decided how launchroomd handles it, the fix is with the Go builder. Not tried here: launchroomd on server-1 must not be updated until the lead says so, because it would then delete seven older volumes. `e2e-share` and `e2e-disk` stay in the dev dashboard with one such volume each.

**Different from the contract**

- `volume_takeovers` instead of two columns on `volumes`: a volume can be taken over from more than one server, and the row keeps the person, the time and what the old server still ran.
- Use by several servers needs a deployed service. The contract let the first start happen on one server; this says "Deploy it first" instead.
- While it is on, a move to another storage and a restore to another place are refused. The contract allowed copying.
- One server does the tasks (`Volume::taskServer()`), and only that one declares the volume while the service is held or stopped. Otherwise launchroomd refuses a restore, because the other server keeps its claim as long as the volume is declared.

**Decisions to check**

- A private image that contains a database isn't recognised. The dialog and the user docs say so.
- `ServerMoveStatus::Running` may go to `completed` directly, because a disk or a service retires no server.
- After a person confirmed that the old server is off, `takeoverFrom` is sent for apps too, otherwise they couldn't start. `takenOver[]` is sent for databases only.

**Found and fixed**

- The server move page showed the newest move of any kind, also one of a disk.
- A storage whose data a server refused to delete said it goes "when its retention ends". Its page lists the data of deleted services now, with the volume, the server and the reason, and so does the message when you remove or disconnect it. Seen with real data.
- `storage_claimed` had no page in the user docs.
- The plan for a disk with two services failed (a relation that wasn't loaded). The tests only had one service on a disk; there is a test with two now.
- A planned move on a share waited up to 5 minutes for the target to look at the claims again. The source's own report counts now too; the target still looks before it starts. Tested with Pest, not timed again on real servers.
- The panel now says that a taken-over database waits to make sure that the old server has stopped. Tests and gallery only.

**My mistakes**

- I overwrote the committed `app/Data/Moves/StartHandoverData.php` with a new file of the same name and put it back exactly as in HEAD.
- Replacing "§13.6" with "§13.8" in my comments also hit six comments that mean other docs. They are back as in HEAD.
- Two of my own test runs shared one database for some minutes, so one group had to run again.

**Tried for real**

Two dev servers (control plane and small-1g), Docker 29, `make dev-nfs` and a loop disk.

- Several servers: turned on without a restart, two instances on two servers read each other's files, going back refused with two instances, then done with one.
- Planned move of Postgres on the share: 200,000 rows, same checksum. Before it, the backup failed because the dev S3 was off: nothing was stopped, and "Try again" went through.
- Old server frozen, "is turned off" ticked although Postgres still ran there: when it came back, its Postgres was stopped within 9 seconds and the new one started after that. Same checksum. The audit log has the person and the time, the page and the alert ask to check the data. The app's instance started elsewhere without a question.
- Disk with Postgres and an app to the other server (the disk's file was copied over by hand): 300,000 rows with the same checksum, and the app's file.
- The original attached again: shown as a copy, "Use as a separate storage" worked.

Screens seen with real data: both use-by-several-servers dialogs and the refusal, the volume card, the canvas, the server move dialog (share, disk, old server off), the panel (preparing, not ready, waiting for the disk, moved), the note about two servers, the Storage page with a copy, the copy's dialog. All in light at 1440 px (`dev/screenshots/storage-s4/real-*`).

**Only in the gallery**

- Bringing a disk along in Replace server and server moves, another server while the disk is on its way, "Doesn't start", the wait for the old server.
- Dark and 390 px of the screens of this round, except those of the addition below.

**Dev dashboard**: my projects, user and the loop disk of server-1 are gone. Still there: `e2e-disk` (loop disk 1 of server-2) and `e2e-share` with `launchroom-dev-nfs-1`, for the deletion fix. small-1g (`launchroom-dev-server-2-1`) and headscale run for the same reason. Two backup snapshots of my Postgres are left in the dev S3 (`launchroom-e2e/team`).

### Addition: a server that is down

- **"postgres is down with its server" offers what keeps the data.** On network storage that another online server reports ready: "Start it on another server", with the confirmation. On a disk: "Move the disk to another server". The backup comes last. `App\Queries\Storage\DataRescues` decides, the placement issue has it as `rescue`, and every liveness tick asks again. Also on the server's page and in the notification that a server is offline. The banner says so when a move already runs.
- The failed deploy "The server with this service's data is offline" names the other ways too, as a sentence without a button.
- The texts for several servers say replica now, like the scaling page.

Tried for real with small-1g and server-3 (the launchroomd build they had), dark at 390 px and light at 1440 px:

- server-3 killed (container), its disk with Postgres and an app taken over on small-1g: 300,000 rows with the same checksum, and the app's file. When server-3 started again with the old disk still in it, Docker started Postgres there on that disk for a few seconds before launchroomd stopped it. That is why the panel says to keep the server off until the disk is detached.
- A move from small-1g to server-3 cancelled while the disk was detached, the disk attached to small-1g again: both services back with the same data. The backup before the move failed first (dev S3 off), then went through with "Try again", once per service.
- launchroomd on small-1g frozen with an app on `e2e-share`: the offer and its dialog. Not confirmed, because the only other server was server-1.
- Notification: tests only.

Found there and fixed: the panel said "safe to detach" for a server nobody could ask; after a cancel it said that everything stayed, but not to attach the disk again; the button was wider than its row at 390 px.

The projects, the disk and the user of this are gone. server-3 has its old roles and is stopped again. Two more backup snapshots are in the dev S3.
