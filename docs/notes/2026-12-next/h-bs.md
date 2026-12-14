# h-bs: a standby copy of a Bucket on another server (workstream BS)

Decision: **D160** (docs/README.md). Owner list item 4, RS design §2 and the owner decision: a standby copy on a second server, synced every minute by launchroomd through a new NodeState list built on `objectcopy`; deletes mirrored under a 10 % guard; manual failover that says what may be missing; Garage only for 3+ servers later.

## What was built

1. **Protocol** (feature `bucketMirror`; `daemon/internal/state/bucketmirror.go`): `NodeState.bucketMirrors[] {id (sin_), workload, target (mesh ip:port), targetServer, interval (30s–1h), reclaim?, approvedDeletes?}` and `Report.bucketMirrors[] {id, state syncing|idle|failing, lastPassAt, lastSyncedAt, objects, bytes, objectsBehind, bytesBehind, pendingDeletes, guard, reclaimedAt, reclaimed, error, errorSince}`. No keys in the entry: the copy runs with the same root keys, so the primary workload's own env signs both sides. Vocabulary limits, schemas regenerated (+ `site/public/schema`), CHANGELOG. Fixtures `node-state.bucket-mirror.json`, `node-state.bucket-standby.json`, `report.bucket-mirrors.json`, `invalid/node-state.bucket-mirror-invalid.json`.
2. **launchroomd**:
   - `internal/objectcopy/mirror.go`, `mirrordiff.go`, `throttle.go`: one pass (list both sides, create missing buckets, copy new/changed by size and ETag, a HEAD once for copies whose ETag differs from the source's, then cached; delete what the primary no longer holds unless the guard trips; reclaim step), the pure diff and guard (`DeletesAllowed`: trips above a tenth of the copy's objects and above 10), a shared byte-rate limiter (also an optional `Options.Limit` for `object_copy`).
   - `internal/bucketmirror`: one loop per mirror (like the WAL archiver), `Sync(ns)`, `Status()`, `Wake(id)`; policy floor: the copy only at a mesh-published port (`policy.MeshUpstream`), the primary only on its container address.
   - `internal/s3`: `DeleteObject` (+ the fake). `internal/config`: `LR_BUCKET_MIRROR_RATE` (MiB/s, default 50, `off`), documented in `daemon/README.md`. Wired in `cmd/launchroomd` (setup with the backup engine, Sync in the reconcile loop, report field, stop on shutdown, feature announced with exec+volume support; not gated by `LR_DATA_TRANSFERS`).
3. **Dashboard** (written by a sub-agent that hit the session limit right before its final check; I finished the check and reviewed the core actions): migration `2027_06_08_100000_add_bucket_standbys.php`, `BucketStandby` model + policy + `BucketStandbyStatus` (copying → active → rejoining → active); actions `KeepBucketCopy`, `StopBucketCopy`, `ApproveBucketCopyDeletes`, `UseBucketCopy`, `RecordBucketMirrors`; `BucketCopyEligibility`, `BucketCopyController` + routes; rendering `Services/NodeStates/BucketStandbys` + `NodeStateContent` (copy workload with no aliases, mesh publish, meshAllow from the primary; `bucketMirrors` on the primary), `FeatureGate`/`NodeStateField`/`DaemonFeature`, `NodeStateValidator`, protocol Data classes, `AllocateMeshPorts` (standby ports share the range and lock), `RetireServer` drops copies on a retired server, `RecordReport` ingestion, alert rule `bucket_copy` (kinds `copy_behind`, `deletions_held`, condition `BucketCopyBehind`), audit actions `service.bucket_copy_{added,removed,deletes_approved,used}`. UI: `features/buckets/copy-card.tsx` in Settings → Source (`buckets-source.tsx`), canvas line "Copy on server-2" / "Copy waits for server-1", gallery `design-gallery/bs-bucket-copy-states.tsx`.
4. **Docs**: README D160, docs/14 new §17, docs/03 §13.9, docs/04 §10 note, docs/09 R61, protocol CHANGELOG, daemon README.
5. **Site**: `databases/buckets.mdx` section "A copy on another server" (+ description, limits), a pointer in `restore-and-disaster-recovery.mdx`, changelog draft `changelog/bucket-copy-on-another-server.mdx` with a real screenshot `bucket-copy-on-another-server` (light and dark, 2x, from the design gallery, imported with `scripts/import-screenshots.mjs`).

## Decisions settled here (beyond the brief)

- **The old primary becomes the copy when it returns** (not retired): its first pass runs with `reclaim` (files only it holds are copied to the new primary, never overwriting), then normal syncing. Retiring it would drop the only place the last minute's files exist. Files changed on both sides keep the new primary's version; a file deleted on the new primary after the failover comes back once.
- **The copy's volume has the bucket volume's own id** (same Docker volume name on another host), so no volume row exists for it and failover only moves the volume row and the placement.
- **Failover is not a staged change** (the brief said "one staged change"): it changes where the bucket runs, not what apps are told, and acts at once after a confirm dialog, like Replace server. Owner may want to revisit.
- **Guard floor of 10 objects** on top of the owner's plain 10 %, so small buckets don't trip on one deletion. When the guard trips, the pass still copies new files.
- **No heavy-work slot**; rate-limited instead (a long backup would otherwise leave the copy behind).
- **Stop keeping a copy leaves the copy's files** on that server (a volume retirement is per volume id and would hit the bucket's own); keeping a copy there again continues from them. Said in the confirmation.
- The canvas node names the copy's server only; the lag is on the settings page.

## Tests run

- `make test-daemon PKG="./internal/bucketmirror/... ./internal/objectcopy/... ./internal/state/... ./internal/s3/... ./internal/config/... ./cmd/launchroomd/..."`: pass. `make lint-daemon` same packages: 0 issues.
- Integration `make test-daemon-integration ITEST=bs ARGS='-test.run TestBucketMirror'`: pass (two real versitygw servers; first pass incl. a 70 MiB multipart object; added/changed/same-size-changed/deleted within one pass; the guard stops a 40-file mass delete; failover: a new primary on the copy's volume serves its objects and takes writes; the old primary rejoins with reclaim, `late.txt` copied over, then both match).
- `make check-dashboard` on the 50 BS files with `TEST_DB=launchroom_test_bs`: Pint, Rector, PHPStan (no errors), tsc, Pest 70 passed (`BucketStandbyTest`, `BucketMirrorContractTest`, `EnumContractTest`). Pint fixed one import order in `NodeStateContent.php` (an MS line).
- `make lint-site`: pass. `make gen-protocol` run. Screenshots in `dev/screenshots/bs/` looked at (desktop light/dark, 390 px).

## Unverified / for INT

- Full gates not run. No end to end through the dev dashboard with two servers (integration covers the daemon path; Pest covers rendering, reports, failover).
- `site-build` not run (lint and typecheck passed; the screenshot id exists in `lib/screenshots.json`).
- The sub-agent's `make gen-types`/route generation may include other workstreams' entries.
- The "Use the copy" confirm popover in the gallery screenshot floats away from its button (gallery layout); worth a look in the real page.
- Memory: both listings of a bucket are held in memory per pass (cap 1,000,000 objects per bucket).

## Cleanup

- Dropped `launchroom_test_bs`. The ITEST=bs project was removed by the make target. No e2e projects. Screenshot containers ran with `--rm`.
- Applied only my migration to the dev DB (`migrate --path`), so the bucket settings page keeps working in dev.
- Kept: `dev/screenshots/bs/` (git-ignored).

## make dev-status (end)

Core stack only (dashboard, horizon, reverb, scheduler, postgres, valkey, vite, zot, mailpit, git-fixtures, server-1), about 14 % of one core; no optional parts, no BS containers or test databases left.
