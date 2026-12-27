# Hand-off: Storage, server side (D170)

Built in `daemon/`, `deploy/`, `protocol/` and the release workflow. Nothing is committed. The feature `storage` is **on** (`storage.Enabled` in `daemon/internal/storage/watch.go`).

## Not verified

- **Engines and platforms.** Everything ran on Docker 29.9.1, arm64, with loop disks (ext4, xfs, btrfs). Not run: a real NFS or SMB share, a real cloud disk, Engine 26 to 28, amd64.
- **The release workflow** (jobs `storage-tools` and `storage-tools-public`) has only been linted. The check's script ran in a test server with a public image, a package that can't be reached and a digest that doesn't exist. **The first release will stop at `storage-tools-public` until the package `launchroom-storage-tools` is set to public**; the message says where, then "Re-run failed jobs".
- **An update on servers other than the control plane.** The update test covers the control plane. Joined servers get `compose.yml` from the same signed bundle (`internal/update/supervisor.go`); I read that but didn't run it. The test's 1.0.0 is built from today's code with the mount line taken out, so the real 0.1.8 supervisor wasn't used.
- **A reboot.** Simulated by detaching the disk with the container stopped and starting a new launchroomd.
- The full suites weren't run, as agreed. `test/integration` isn't covered by `make lint-daemon`.

## Seen working against real Docker

`make test-daemon-integration ITEST=<name> ARGS='-test.run TestStorage'`, through dockerd-guard, about two minutes. It needs `make storage-tools-image` first and skips without the image.

| Test | Shows |
|---|---|
| `TestStorageSetup` | a blank disk is formatted, a repeated task recognises its own work, a disk that isn't blank or changed is refused |
| `TestStorageNotBlankIsKept` | a disk with files, unmounted: refused, file unchanged. One byte in the last MiB: refused, and reported `blocked: filesystem` |
| `TestStorageIdentifyUnmounted` | type, UUID and marker of a disk that isn't mounted |
| `TestStorageServiceDiskMissingAndDelete` | Postgres on the disk; waits without it; comes back on another device number; doesn't start on another disk with the same UUID; deleting frees the space |
| `TestStorageMountPoint` | a mounted folder: launchroomd restarts the container itself, nothing is written below the mount point once the mount is gone |
| `TestStorageMovePostgresUnderLoad` | Postgres moved under write load, row counts equal; launchroomd killed in the live copy, the final copy, the start on the new disk and the deletion; the old copy still usable |
| `TestStorageCopyCancelledAndDeleted` | a copy cancelled with its target deleted at once: nothing is left, and a late copy doesn't make the target again |
| `TestStorageSetupKilled` | launchroomd killed while formatting, then finished |
| `TestStorageVolumeBackup` | backup and restore with an old copy present |

In the last move, the final pass took about 4 s for 1.2 GB and copied nearly all of it again: Postgres keeps one table in files of up to 1 GB, and a changed file is copied whole. **The downtime of a move follows the size of the files that changed, not the size of the change.**

Existing tests that still pass after the change: `TestVolumeBackupAndRestoreThroughRestic`, `TestVolumeAccessSFTP`, `TestSameHostVolumeCopy`, `TestDataTransferVolumeRoundTrip`, `TestDataTransferPostgres`, `TestVerifyRedisMySQLAndVolume`. The ones not run in part one are in "Second part".

## Only tested with fakes

The guard's table of refusals, doctor per storage, the status file, task handlers, the choice `unavailable`, read errors on a disk, the clock and fence cases of the copy, disks held by RAID or LVM.

## Bugs the real tests found

- The guard refused every helper at start, and Docker refuses uploads to `/` with a read-only root. The setup upload now extracts at `/storage`.
- Copies were killed for memory: unwritten data counts against the helper's limit. The copy now flushes every 32 MiB.
- A measurement or a leftover helper made a deletion `refused`. Deletions now end measurements and wait for helpers.

## The lead's three review points

1. The look at a disk and the format use the same `blank()` check. Anything else is `blocked`: `in_use` (partitions, RAID, LVM, ZFS, Ceph, bcache, swap) or `filesystem`.
2. A place inside the disk that can't be read refuses the format and makes the look `unreadable`. A place outside it is no match.
3. A deletion waits up to 2 minutes for the copy's helper, then answers `refused` and is tried again. A name whose deletion was requested is never a copy's target again until launchroomd restarts; after that the NodeState decides.

## For the dashboard

- **New field `FoundStorage.label`** (optional, up to 128 characters): the filesystem's own label. `make gen-protocol` and `make gen-types` ran, so `site/public/schema` and `vocabulary.generated.ts` changed.
- `found[]` without `filesystem` and without `blocked` means: checked and blank, can be formatted.
- `VolumeUsage.name` is set for old copies on Docker's own disk too.
- A deletion on a storage can take minutes. Until then `volumeDeletions` has no entry for it.
- The speed test answers `low_space` on small disks.

## Please review

- `daemon/internal/guard/storage.go` and `internal/storagevol/helper.go`: the guard builds the expected helper itself and compares every field. At start it ignores what Docker and the image add (`storagevol.Requested`: environment, foreign labels, `launchroom.dev`).
- `daemon/internal/storagetools/disk.go`: a disk with data only in the middle and no known signature counts as blank. Reading a whole disk would take hours.
- `daemon/internal/storage/{copy,volumes}.go`: who may write into a volume when.
- The guard refuses more than the contract asks: also a partition next to one in use.
- docs/09 §6.7 is new; R35, docs/03 §14, docs/11 and contract §6.3 are corrected.

## Second part

### What failed on the way

- **First move through the dashboard failed.** I had pinned a new tools image while launchroomd still used the old digest, so it tried to download it and GHCR refused. The message was wrong ("isn't connected any more"). launchroomd now reports the real reason (`TestCopySaysWhyAStorageIsntUsable`). The dashboard still has the wrong sentence, see below.
- **btrfs was broken**, found by the new test. btrfs has a device number per mount, so setup could fail with "the storage's mount changed", launchroom's own btrfs disk showed up as a foreign disk in use, and on a server that runs from btrfs another partition of the system disk could be offered. launchroomd and the guard now read `/sys/fs/btrfs` (docs/09 §6.7).
- **A new volume's size appeared only after up to 30 minutes.** Now within about 2.
- **Attributes were lost, as reported.** With a real versitygw, content type, cache control, own metadata and ETag were gone after a restore and after a move.

### Results

| Point | Result |
|---|---|
| 1. Dev disks | works, `storage-tools-image-pin` too |
| 2. Through the dashboard's path | detection, format, a new Postgres on the disk, and a move all worked. Move: 26 s, stopped for about 15 s, 1,500,000 rows with the same checksum, old copy kept |
| 3. Release check | written, see "Not verified" |
| 4. `make test-update` | passes. New checks: 1.0.0 has no mount line and no feature `storage`; after the update the guard has the mount and the server reports `storage` |
| 5. Not run before | all pass: `TestTemporaryAccess`, `TestDataTransferMySQL`, `TestDataTransferMongo` (7.0), `TestPointInTimeRecoveryRoundTrip`, `TestSameHostRelay` |
| 6. xfs and btrfs | the kernel has both. `TestStorageOnXFSAndBtrfs` passes: found, set up without formatting, Postgres moved there, deleted. launchroom itself only formats ext4 |
| Attributes | `TestBucketKeepsMetadata` passes: backup and restore, and export and import (the path of a server move), through the guard |

All `TestStorage*` tests pass on the final code; unit tests with `-race` and lint pass for the changed packages.

**When the tools image can't be downloaded** only Storage is affected. Storages show `error` with the reason, services on them keep running (seen live), new starts on them wait, disks can't be added, and volume backups continue without file details. Updates and services on the server's own disk don't use the image. launchroom's cleanup never removes it.

### Attributes ("file details")

How it works is in docs/14 §9.12. What to know for a review:

- The helper has fewer rights than approved: reading `DAC_OVERRIDE`, writing `DAC_OVERRIDE` and `FOWNER`.
- **The guard allows one new API route**, `POST /containers/{id}/attach`, only for these two helper commands (`internal/guard/storage.go`, `route.go`, `exec.go`). The list goes through it so that it never lands in a container log.
- 1,000,000 files: 25 MiB of memory, 6 MiB on disk. 200,000 files without attributes: 0.65 s more, where the archive takes 11 s.
- Old backups restore as before and the log says the details aren't in them. An older launchroomd restores the files and ignores the attributes; that follows from its code, I didn't run an old version.
- **Limits**: a copy from another platform's volume on the same server carries no attributes, because the helper would have to open a volume that isn't launchroom's (**owner decision**). With `live`, a file rewritten in the same second with the same size can get the attributes from before.

### For the dashboard builder

- `fileDetails {files, skipped?, missing?}` on `BackupResult`, `RestoreResult`, `VerifyResult`, `DataExportResult` and `DataImportResult`. "Without file details" is `missing`: `unavailable` (the helper couldn't run) or `not_in_backup` (an older backup). `skipped` counts files that changed or whose details weren't usable. `generated.d.ts` doesn't have it until the PHP data classes do.
- `AdvanceStorageMoves::gone()` treats every storage that isn't ready as "isn't connected any more". For the state `error` it should show the storage's own message.
- I ran the pending migration `2027_06_24_110000_add_storage_to_data_flows` on the dev database with `php artisan migrate --force`, because the dashboard failed without it. If that file changes, the dev database needs the difference by hand.

## Trying it

server-1 runs the final build with three disks. Open http://localhost:8000:

- `/storage`: the storage `e2e-disk` (disk 1, ext4) with both databases
- the server's Disk section: disk 2 (xfs, can be used as it is) and disk 3 (blank, can be formatted)
- project `e2e-storage-new`: a Postgres created on the disk; project `e2e-storage-move`: the moved one, with its old copy. Service → Settings → Volumes moves them.

```
make dev-disks                                      # list
make dev-disk SERVER=server-1 SIZE=3 FS=blank       # blank, ext4, xfs or btrfs; 2 to 5 GB
make dev-disk-detach SERVER=server-1 DISK=2         # pull it out
make dev-disk-attach SERVER=server-1 DISK=2         # put it back
make dev-disk-delete SERVER=server-1 DISK=2         # with its data
make storage-tools-image storage-tools-image-pin && make up    # after a change to the tools image
```

If a page looks stale, the queue workers may run older code: `make restart-workers`. "volume … belongs to another service" in server-1's log is about dev volumes from October without a label.

## Left over

server-1's disks and the two `e2e-storage-*` projects stay for the interface test. Remove the projects first, then `make down-dev-extras` deletes the disks. My test server and the update test's containers and images are gone.
