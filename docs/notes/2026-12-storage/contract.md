# Storage (D170): contract

Written 2026-12-26 for the two builders: **Go** (`protocol/`, `daemon/`, `deploy/`) and **dashboard** (`dashboard/`, `site/`). `s0.md` and `brief.md` are binding, `s0.md` wins. This file says how. The types already exist: `daemon/internal/state/storage.go`, the schemas, the fixtures, and the PHP Data and enums. Where this file and the Go types differ, the types win and this file gets fixed.

S1, S2 and S4 are specified in full. S2b, S3, S5, S6 and S7 only as far as nothing has to be redone.

## 1. Decisions the rest depends on

1. **One Docker volume per service volume, on every storage.** A volume on a storage is a Docker volume `lr-v_<16 hex>` with the storage's driver options and today's labels plus `launchroom.storage=<sto_…>`. Containers mount it with the subpath `launchroom/<its own name>`. So the guard's rule is one line: the subpath equals `launchroom/` + the mount's source. Everything that finds a volume by name, label or user keeps working. Rejected: one Docker volume per storage with a folder per service, because "who uses this volume", labels and deletion would all need a second address.
2. **A second kind of Docker volume, `lr-st_<16 hex>`**, stands for the whole storage (`substr(sha256(storage id), 0, 16)`). Only the probe, setup and speed helpers mount it, never a service.
3. **No `storage` means Docker's own disk**, in the protocol, in the tables and in the code. It has no row and no id. The interface calls it "Server's own disk".
4. **The NodeState decides which name is current.** After a move two Docker volumes carry the same volume id label: the current one and the old copy. launchroomd resolves id to name from `volumes[]`. A label lookup alone is a bug (section 4).
5. **Existing volumes are untouched**: no options, no subpath, same name, same spec hash (`daemon/internal/docker/hash_storage_test.go` holds the hashes of the unchanged code).
6. **The old copy is never deleted by the system.** Only a person deletes it, or the deletion of its service (section 9).
7. **A server with data on a storage that stops announcing the feature gets no new NodeState.** Its running services stay as they are (section 3.4).

### Words

| Interface | Code | Protocol |
|---|---|---|
| Storage | `App\Models\Storage\Storage` | `storages[]`, `sto_` |
| Old copy | `App\Models\Storage\VolumeCopy` | `deleteVolumes[].copy` |
| Moving data | `App\Models\Storage\StorageMove` | `volume_copy` |

"Storage" is taken in two places. `App\Enums\StorageEngine` and `ServiceInstancePolicy::manageStorage` are about Bucket services, and `AuditAction::ServiceStorageMoved` (`service.storage_moved`) is a Bucket's files moving to a provider (D150). Don't reuse them. New code lives in a `Storage` sub-namespace per layer.

## 2. Tables, enums, policies, audit

### 2.1 Tables

One migration, after `2027_06_23_100000_add_system_components.php`.

**`storages`**

| Column | Type | Notes |
|---|---|---|
| `public_id` | string 40 unique | `sto_` |
| `team_id` | FK cascade | |
| `name` | string 64 | display only, unique per team among rows without `removed_at` |
| `kind` | string 16 | `StorageKind`: disk, mount (S3 adds one) |
| `status` | string 16 | `StorageStatus`, 2.2 |
| `filesystem` | string 32 | |
| `uuid` | string 36 null | set for disk. For a disk launchroom formats, the dashboard generates it before the task |
| `source` | string 512 null | a share's address, display only |
| `sharing` | string 16 | `StorageSharing` as reported |
| `shared_confirmed_at`, `shared_confirmed_by` | null | only with `sharing = unknown` |
| `owner_server_id` | FK servers null, restrict | set unless the storage counts as shared (2.4) |
| `model`, `serial` | string 128 null | display |
| `temporary_ack_at` | timestamp null | the user confirmed the disk isn't a temporary one |
| `speed` | json null | `ServerTestDisk` of the last test, plus the server it ran on |
| `speed_tested_at` | timestamp null | |
| `failure`, `failure_message` | string 32, text null | `StorageSetupRefusal` or `failed` |
| `removed_at` | timestamp null | |

Partial unique index on `uuid` where `removed_at is null and uuid is not null`: one filesystem is one storage per installation.

**`storage_servers`**: which servers see a storage and what each one sees.

| Column | Type | Notes |
|---|---|---|
| `storage_id`, `server_id` | FKs, unique together | storage cascade, server cascade |
| `mount_point` | string 255 null | per server, required for kind mount |
| `state` | string 16 null | `StorageState`; null until the first report |
| `state_since`, `message` | | |
| `total_mb`, `free_mb` | bigint null | |
| `in_use` | bool | |
| `folders` | json null | the report's `folders` |
| `folders_measured_at`, `reported_at` | timestamp null | |
| `marker` | json null | set for mismatch |

**`servers`** gains `storage_unavailable` (string 32 null, `StorageUnavailable`) and `found_storages` (json null, the report's `found`).

**`volumes`** gains `storage_id` (FK null, restrict) and `docker_name` (string 64 null, unique). `Volume::dockerName()` returns `docker_name ?? <today's derived name>`. New volumes keep the derived name. A volume gets a stored name when it moves or is restored to another storage: `Grammar::VOLUME_PREFIX` + 16 random hex.

**`volume_retirements`** gains `storage_id` (FK null, restrict).

**`volume_copies`**: old copies kept after a switch.

| Column | Type | Notes |
|---|---|---|
| `public_id` | `vcp_` | |
| `team_id`, `server_id` | FK | |
| `storage_id` | FK null, restrict | null: the server's own disk |
| `volume_id` | FK null, nullOnDelete | |
| `volume_public_id`, `service_public_id`, `environment_public_id` | string 40 | for the deletion after the rows are gone |
| `docker_name` | string 64, unique with `server_id` | |
| `label` | string 255 | "postgres in shop / production" |
| `size_bytes` | bigint null | last measured |
| `reason` | string 16 | `moved`, `moved_back`, `restored` |
| `storage_move_id` | FK null | |
| `status` | string 16 | `VolumeCopyStatus`, 2.2 |
| `requested_at`, `requested_by`, `deleted_at`, `message` | | |

**`storage_moves`**: one run moves one service.

| Column | Type | Notes |
|---|---|---|
| `public_id` | `stm_` | |
| `team_id`, `service_instance_id`, `server_id` | FK | |
| `to_storage_id` | FK null | null: the server's own disk |
| `status` | string 16 | `StorageMoveStatus` |
| `cancel_requested_at` | timestamp null | |
| `stopped_at`, `switched_at`, `finished_at` | timestamp null | downtime = stop to healthy |
| `failure`, `message` | string 32, text null | |
| `started_by` | FK users null | |

Partial unique index `storage_moves_one_open` on `service_instance_id` where the status is one of `StorageMoveStatus::open()`.

**`storage_move_volumes`**: one row per moved volume of the run: `storage_move_id`, `volume_id`, `from_storage_id` null, `from_name`, `to_name`, `daemon_task_id` null, `pass`, `passes` (count), `final_attempts`, `source_bytes`, `copied_bytes`, `total_bytes`, `verified_at` null. A service with several volumes stops once.

**`backup_runs`** gains `live_bytes` (bigint null), from `BackupResult.liveBytes`. **`restore_runs`** gains `storage_id` (null) and `storage_chosen` (bool): "own disk" and "not asked" must differ.

### 2.2 Status enums (own their transitions)

`StorageStatus`

| From | To |
|---|---|
| `setting_up` | `ready`, `failed` |
| `failed` | `setting_up` (try again), `removed` |
| `ready` | `detached`, `removed` |
| `detached` | `ready`, `removed` |

`ready` means set up, not present: whether the disk is there now is `storage_servers.state`. `detached` means the user released it (Detach) and it is no longer declared.

`VolumeCopyStatus`: `kept` to `requested`, `requested` to `deleted`, `requested` to `kept` (the user withdrew it while the disk was missing).

`StorageMoveStatus`

| From | To | Phase |
|---|---|---|
| `copying` | `stopping`, `cancelled`, `failed` | the service runs |
| `stopping` | `finishing`, `reverting` | held |
| `finishing` | `switching`, `reverting` | held |
| `reverting` | `cancelled`, `failed` | the old copy starts again |
| `switching` | `succeeded`, `unhealthy` | the new copy is current |
| `unhealthy` | `succeeded`, `going_back` | |
| `going_back` | `rolled_back`, `unhealthy` | |

`open()`: every status except succeeded, cancelled, failed, rolled_back. `cancellable()`: copying, stopping, finishing. `holds()`: stopping, finishing, going_back until the old containers are gone.

### 2.3 Policies

| Ability | Permission | Notes |
|---|---|---|
| `StoragePolicy::viewAny`, `view` | View | |
| `create`, `update`, `format`, `test`, `detach`, `remove`, `confirmShared`, `adopt` | ManageServers | format also needs the disk's name typed |
| `ServiceInstancePolicy::moveData` | ManageServers **and** ManageProjects | downtime and disk use |
| `StorageMovePolicy::view` | View | |
| `StorageMovePolicy::cancel`, `goBack` | as `moveData` | |
| `VolumeCopyPolicy::view` / `delete` | View / ManageServers | |

So owners and admins do everything, developers and viewers look. Choosing a storage for a **new** service needs only what creating the service needs. Policy matrix tests cover each row. All route bindings are scoped to the team (`storages/{storage}`, `services/{instance}/…`).

### 2.4 Shared or one server

`Storage::isShared()`: `sharing = shared`, or `unknown` with `shared_confirmed_at`. Everything else has one owner server. `one_server` has no override.

### 2.5 Audit events

`storage.created`, `storage.formatted`, `storage.adopted`, `storage.renamed`, `storage.tested`, `storage.detached`, `storage.removed`, `storage.shared_confirmed`, `storage.takeover_confirmed`, `storage.copy_deleted`, `service.data_move_started`, `service.data_move_cancelled`, `service.data_move_finished`, `service.data_move_failed`, `service.data_move_reverted`. Format records model, size, serial and server.

### 2.6 Alerts

Two rules: `storage_missing` (critical, a storage with data isn't there or is another disk, resolves itself) and `storage_conflict` (critical, two servers report a one-server storage). `disk_full` and `disk_filling` get the storage as an extra subject, so the forecast runs per disk.

## 3. Protocol use

Fields and limits are in `docs/03` §14 and `storage.go`. This section is the behaviour around them.

### 3.1 `storages[]` in the NodeState

The dashboard declares every storage with `status = ready` that this server owns or, when shared, uses: independent of whether a workload runs. So a stopped or held service keeps its storage checked, and a deletion always finds its storage. A storage stays declared while a volume, retirement or old copy of this server names it.

### 3.2 `volumes[]` during a hold

Today a held or stopped service's volumes leave `volumes[]` (`NodeStateContent.php` l.128). `volume_copy` refuses a source that isn't declared, so **a volume in an open storage move is always declared**, from the move until its end. Use the same path as `MoveHolds::preparedVolumes()` (l.238).

### 3.3 Deletions

`deleteVolumes[]` may name the same volume id twice, or an id that is still declared, when the entry has `copy: true`. The name decides. An entry never names a declared name. Outcomes in `Report.volumeDeletions` are matched by **name**: `VolumeRetirements::recordOutcomes()` keys by id today and must change, and so must `r.deletions` in the reconciler.

### 3.4 The feature `storage`

Announced only when the Engine is 26 or newer and the guard reads the mount table, and decided **before the first report** after a start. Once announced it stays until launchroomd restarts; later trouble is a storage in state `error`, never a missing feature.

For a server without the feature that has a volume, retirement or old copy on a storage, the dashboard publishes no new version and sets `servers.render_error` ("server-2 can't use its storage right now: Docker is older than 26"). Leaving the workload out would stop it, and leaving `storage` out would start it on an empty volume. In-flight deployments on it fail with that sentence. Creating or moving anything onto a storage of such a server is refused up front.

### 3.5 Report handling

`RecordReport` stores `Report.storage` whole into `storage_servers` and `servers.found_storages`. A report without the field changes nothing. Rules for one report, in this order:

1. `unavailable`: keep the rows, set state to null, show the reason.
2. State changes emit events for the alert and for a move waiting on the storage.
3. A one-server storage reported present (`ready`, or found with its marker) by a server that isn't its owner: open `storage_conflict` naming both servers. Refuse every new start, move and restore onto it. Stop nothing.
4. A found entry with a marker of this installation whose storage row is `removed` or unknown: offer "Use this storage again" (adopt).

## 4. Every place that addresses a volume by Docker name

Paths below `daemon/internal/`. "Declared name" is the lookup rule: id to name through the current NodeState. Add one function for it, `state.NodeState.Volume(id) (VolumeSpec, bool)`, and one that builds a mount, `docker.VolumeMount(name, storage, target, readOnly)`, and use nothing else.

### 4.1 Go

| Where | Today | Has to |
|---|---|---|
| `reconcile/diff.go` 180-192, `reconciler.go` 535 | creates a volume with labels | add the storage's driver options and label; on a storage create the folder through the setup helper first; inspect the options after creating |
| `reconcile/diff.go` 344-370 `volumeIndex` | index by name and label | declared names only; an old copy is known, never "unmanaged" |
| `reconcile/diff.go` 379-401 `volumeMountError` | labels match | also options and storage label match the declared storage |
| `reconcile/diff.go` 417 `needsStart` | restart policy | add the storage gate (section 7) |
| `reconcile/reconciler.go` 586, 646 | `mount_failed` | `storage_missing` or `storage_mismatch` when the gate or Docker says so |
| `reconcile/reconciler.go` 753, `initowner.go` 28-49, `docker/volumeowner.go` 30, 44 | reads and sets the owner of a fresh volume by name | mount with subpath |
| `reconcile/volumes.go` 23, 84-115 | deletes by name, results by id | section 9; results by name; the "still declared" check uses the name only for copies |
| `reconcile/observe.go` 107, 126 | volume state by name | declared names |
| `docker/container.go` 33-35, 148-160 | `map[VolumeID]HostName` to mounts | value becomes name plus storage; subpath in the mount; Docker restart policy `no` for kind mount |
| `docker/hash.go` | spec hash | hash the storage id and subpath only when set |
| `docker/client.go` 107, 167-173, `engine.go` 222, 475, 494 | name and labels | options in create and list |
| `docker/identity.go` 121, 142 | checks labels, users by name | unchanged, plus the storage label |
| `docker/foreign.go` 267, `docker/system.go` 85 | sizes from Docker | leaves storage volumes out; sizes come from section 8 |
| `docker/failures.go` 41 | maps mount errors | recognise `cannot access path` and a missing `/dev/disk/by-uuid` as `storage_missing` |
| `guard/objects.go` 172-193, `guard/container.go` 30-180, 555-685, 791-828, `guard/exec.go` 379-397, `guard/handle.go` 53-110 | refuses options and subpaths | section 6 |
| `policy/policy.go` 93-108, 191, 460-476 | digests, names, refuses subpath | digest key `storage`; subpath equal to `launchroom/` + source |
| `names/names.go` | prefixes and labels | the new ones of section 6 |
| `tasks/mounts.go` 34-146, `tasks/runonce.go` 174 | mounts by name for one-off commands | declared name, subpath, storage gate |
| `access/volume.go` 57-143, `access/handler.go` 172-219 | SFTP finds exactly one volume by label | declared name; an old copy isn't reachable |
| `backup/volume.go` 44-65 `findVolume` | by label, error when more than one | declared name |
| `backup/volume.go` 94-120, 126-169 | helper mounts the volume | subpath; also returns `liveBytes` |
| `backup/volume.go` 266-341 (303-307) | remove and create to empty | **empty the folder** on a storage |
| `backup/importvolume.go` 27, 131-135, `backup/pitr.go` 103-107, `backup/samehostvolume.go` 104-133, 258-317 | same | same |
| `backup/pitr.go` 112, `backup/parallelpg.go` 78-108, `backup/meilisearch.go` 407-549, `backup/upgradecopy.go` 124 | throwaway volumes on Docker's disk | a throwaway lives **where the target volume lives** |
| `backup/verify.go` 171-181, `backup/throwaway.go` 156-192 | throwaway volume | `VerifyRestoreSpec.storage` when set; the sweep also removes folders |
| `backup/export.go` 136-200 | `findVolume` | declared name |
| `backup/backup.go` 45-79, `backup/handler.go` | free space of Docker's disk | free space of the storage that is written to |
| `hostinfo/disk.go` 41, `hostinfo/observe.go` 188 | Docker's sizes | add storage folders; set `VolumeUsage.name` for old copies |
| `doctor/disk.go`, `doctor/engine.go`, `cleanup/cleanup.go` 18 | one disk per server | one block per storage; `freed` never counts storage volumes |
| `session/*`, `dbmaint` | through the container | nothing: they work in the running container |
| `bucketmirror`, `objectcopy` | through the S3 port | nothing |

### 4.2 PHP

| Where | Has to |
|---|---|
| `Models/Volume.php` 57 | stored name first (2.1) |
| `NodeStateContent.php` 194-249 | one factory `VolumeSpec::of(Volume)` with storage; section 3.2 |
| `VolumeRetirements.php` 86, 166-191, 200-250 | keep `storage_id`; entries for old copies; outcomes by name |
| `ServiceSettings.php` 356, `RetiredVolumeData.php` 38 | show the storage |
| `Placer.php` 99-119, 467-503 | unchanged: the volume's server pins. Refuse a placement whose storage isn't ready on that server |
| `ServiceProvisioner.php` 107, `AddServiceVolume.php` 64, `AttachServiceVolume.php` 55, `EnvironmentIntentCopier.php` 66 | take a storage choice; the server follows from it |
| `AdvanceServerMoves.php` 353, 531, 684, `ReplaceServer.php` 102 | set the target server's storage from the plan, new Docker name, never carry the old `storage_id` over |
| `StartDatabaseUpgrade.php` 99, `UpgradeSwitch.php` 83, `DatabaseUpgrades.php` 201 | the new volume goes to the plan's storage, by default the old one's |
| `UseBucketCopy.php` 101, `BucketStandbys.php` 221 | the copy has its own storage; refuse the same shared storage for both |
| `DiscardChanges.php` 339, `CommandPlacement.php` 107, `ReleaseRunner.php` 171, `OpenRemoteAccess.php` 194, `RemoteAccessTargets.php` 59, 86, `ClearResolvedPlacementIssues.php` 32 | by server today; add "storage ready" where they start something |
| `LiveVolumeSizes.php`, `ServerDisk.php` 107-124 | sizes by id **and name**; an old copy never counts as the volume |
| `ServerDisk::cause()`, `DiskForecast(s)`, `ServerHealth` | per disk: own disk plus each storage |
| `HostStatusData.php` 159, `MovePlanner.php` 83-240, `MoveServerData.php` 46, `ImportServers.php` 53, `ImportPlan.php` 114, `StartServerMove.php` 121 | free space through `StoragePlanner` (section 10) |
| `CanvasGraph.php` 476, `BackupsPage.php` 334, `ServiceBackupsView.php` 164 | show the storage name |

## 5. Moving a service to another storage

Actions: `StartStorageMove`, `CancelStorageMove`, `GoBackStorageMove`, and `AdvanceStorageMoves`, which does one step under a row lock and is idempotent. It runs on `launchroom:storage-moves:tick` every minute and after every finished task, report of the server, and cancel. New `HoldKind::StorageMove` with `StorageMoveHolds` as `HoldSource`; `blocksDeployments()` is true.

`StartStorageMove` refuses when the plan refuses (section 10), when `StagedVolumes::busy()` says something (it learns about storage moves, and backups, restores, imports, upgrades and server moves refuse while one is open), when a deployment of the service runs, or when the server is offline. The volumes to move are all volumes of the service that aren't on the target; the dialog lets the user leave some out.

Services that mount the volume too (D73, `MountedVolumes::borrowersOf`) are held with it. Apps that use a database keep running and see it stop: the dialog says so.

### 5.1 Steps

| Status | What happens | Ends when |
|---|---|---|
| `copying` | per volume a `volume_copy` with `pass: live`. Repeated while a pass copied more than 1 GiB **and** more than 5 % of the data, at most 5 passes | the last pass is small enough |
| `stopping` | the hold starts, launchroomd stops the containers with their normal stop timeout | the server reports no running container of the held services |
| `finishing` | per volume a `volume_copy` with `pass: final` | every volume has `verified: true` from a pass created after `stopped_at` |
| `switching` | one transaction: volumes get `docker_name` and `storage_id`, a `volume_copies` row (`kept`) per old name, the hold ends, the server re-renders | healthy: `succeeded`. Not within the start timeout plus 5 minutes: `unhealthy` |
| `reverting` | the hold ends. The declared volume never changed, so the old containers' spec is unchanged | healthy again |

For a database only the final pass counts. The interface never calls a live copy a copy or a backup.

### 5.2 launchroomd's side of `volume_copy`

Order of checks, each a refusal before anything is written: both storages `ready`, source is the declared name, target isn't declared, for `final` no container has the source mounted (running or not started yet), space (needed = source bytes minus what the target already holds, plus the reserve of `dbmaint.reserve()`). While copying, stop below half the reserve (`space_ran_out`).

The task creates the target Docker volume and its folder. One copy runs per server at a time, outside the heavy-work slot of backups.

**Copy, both passes**: flush the source filesystem, note the start time, then copy every entry whose size, mtime, owner, mode or link target differs, **or whose ctime is at or after the fence minus 2 s**. ctime can't be set by an app, so it also catches a file changed without a new size or mtime. A file is written under a temporary name and gets its times and its real name last, so an interrupted one is copied again. Files that vanish or change while being read are fine in a live pass.

**The fence** is the start time of the last pass that **completed**; an interrupted pass sets none. So a file changed after it was copied always has a ctime past the fence, also when a pass in between was interrupted. It is kept in launchroomd's data folder per source and target. The content of every file is compared instead when there is no fence, when the server's clock was set by more than 1 s since (wall clock against monotonic, or a reboot in between), and always for a source on a network filesystem, whose clock isn't ours.

**Final pass**, after the copy: delete what the source doesn't have, flush the target, compare every entry (type, size, mtime, owner, mode, link target, attributes), and check that the source didn't change meanwhile (`source_changed`). Only then `verified`.

Kept: hard links, holes in files, ACLs, user attributes. Sockets are skipped. Device nodes and file capabilities stop the copy with `unsupported_files` and a list in the task log: they can't be restored without more rights, and launchroom's own restores drop them as well.

**Reading back** (both passes, since 2026-12-26): every file a pass writes is flushed to the disk, dropped from the cache, read back from the target and compared with a hash of what was read from the source. It gets its real name only after that. Holes count as zeros. The final pass only reads back what it copied again, so the stop grows with the changed files, not with the whole volume. A file that differs is copied once more, then the pass fails (`target_differs`, and the task log names the file). `verified` means that the content of every file was read back and compared, in this pass or in a completed earlier one the fence covers.

Reason: on btrfs, `sync_file_range` together with `FADV_DONTNEED` on a file still being written lost the end of a 98 MB Postgres table, without an error. Sizes, times and attributes all matched, so the copy counted as verified and the database started with 163,680 rows missing. The copy uses neither call on a file it is still writing.

Progress goes into `TaskHeartbeat.copy`.

### 5.3 What happens when something breaks

"Source" is the old location. In every row before `switching` the source is untouched and declared.

| Step | launchroomd restarts | Dashboard restarts | Task fails or is refused | Cancel | Storage disappears |
|---|---|---|---|---|---|
| `copying` | the task ends `released`, `CompleteTask::runsOnce` fails it, the run starts the pass again (3 times, then `failed`). What was copied stays and is reused | the tick continues; the task's result is recorded when it arrives | `no_space`, `unsupported_files`: `failed` with the numbers. Others: again, 3 times | cancel the task, `cancelled` | target: `failed`. Source: `failed`, the service has its own trouble (section 7) |
| `stopping` | the reconciler stops the containers after the restart | same | not within the stop timeout plus 5 minutes: `reverting` | `reverting` | `reverting` |
| `finishing` | as copying; the fence survives in the data folder | the service stays stopped until the dashboard is back, then the tick continues. **Longer downtime, no data risk** | 3 times, then `reverting`. `source_in_use`: back to waiting for the stop, 3 times | cancel the task, wait for its end, `reverting` | `reverting` |
| `switching` | reconciles the new state after the restart | the transaction happened or didn't; both are complete states | the container doesn't start: `unhealthy` | not offered | the service waits for its disk (section 7), the run stays `unhealthy` |
| `unhealthy` | no effect | no effect | | not offered | |
| `reverting` | the old containers start after the restart | same | the service has a problem of its own; the run ends, the service shows it | | |

After `cancelled` or `failed` the unfinished target is deleted: a `volume_copies` row with status `requested`, because it holds nothing anyone needs. It is never a `kept` row and the interface doesn't list it.

**Late tasks.** A copy that starts or continues after its run ended can't harm: launchroomd refuses a declared target and an undeclared source at the start, and checks both again before it writes the first file of a final pass. A pass is stopped when a new NodeState declares its target.

**Orphans.** At the start and before each copy, launchroomd removes copy helpers without a running task.

### 5.4 After the switch

- `succeeded`: "postgres runs on fast-disk. The old copy still takes 182 GB on server-1's own disk", with **Delete old copy**.
- `unhealthy`: two choices, never automatic. **Keep trying** sets succeeded once healthy. **Use the old copy again** stops the service, switches names back, keeps the new location as a `kept` copy with reason `moved_back`, and says that everything written since the move is only in that copy.
- Going back later from `succeeded` is a normal move in the other direction. The old copy isn't reused, because it is out of date. Moving back needs room next to the old copy, so the plan offers to delete it first.

### 5.5 Restored dashboard

A dashboard restored from an older backup may still name the old copy as current. Starting it would run the service on old data. In recovery mode (docs/14 §9.15) and after a control-plane restore, compare for each server the storage folders and `VolumeUsage` entries with the records: if a volume id exists under a name the records don't know, the service stays held and the checklist asks which one is current, with size and last change of both.

## 6. Helpers and the guard

One small image, `launchroom-storage-tools`, pinned by digest under the key `storage` in `policy.SystemImageDigests`: a static Go binary `/storage-tools` (`daemon/cmd/storage-tools`) and `mkfs.ext4`. No shell. All helpers: that image, that entrypoint, the image's user (root), no environment, no network, read-only root, `no-new-privileges`, cap-drop ALL, no ports, pids and memory limits, `no` restart policy, label `launchroom.helper=<kind>`, no exec.

| Helper | Name | Mounts | Command | Extra |
|---|---|---|---|---|
| Probe | `lr-stp-<12 hex>` | one `lr-st_` volume, whole, read-only at `/storage` | `probe` | |
| Setup | `lr-sts-<12 hex>` | one `lr-st_` volume, whole, read-write at `/storage` | none, **never started** | upload only |
| Format | `lr-stf-<12 hex>` | none | `format --device=<maj:min> --size=<bytes> --serial=<serial> --uuid=<uuid>` | one device |
| Data | `lr-std-<12 hex>` | one or two `lr-v_` volumes at `/source` (read-only for copy and measure) and `/target` | `copy live`, `copy final --fence=<time>`, `empty`, `measure`, `speed` | capabilities, 6.5 |

The dashboard never names a helper, image or command. launchroomd builds them and the guard compares them.

### 6.1 Volumes

`createVolume` accepts driver options only with a valid `launchroom.storage` label, on a name starting `lr-v_` or `lr-st_`, and in one of the exact shapes of `s0.md` (disk by UUID, mount). It then inspects the volume and refuses when its options differ from the request, because Docker returns an existing volume of that name. No mount table: every request with options is refused.

### 6.2 Mounts

For every mount of a `lr-v_` or `lr-st_` volume, at create **and at start**, the guard inspects the volume:

- no options: no subpath allowed, as today;
- options on a `lr-v_` volume: the subpath must be `launchroom/` + the volume's name;
- a `lr-st_` volume: only in the probe and setup classes, without a subpath;
- shape 2 (and 3 later): Docker's restart policy must be `no`;
- the guard's own probe passed for that storage: it compares the device number of the mount as the probe's own `/proc/self/mountinfo` shows it (not `stat`, which differs on btrfs) with the host's table, and refuses a filesystem that is also mounted at `/`, a system folder or Docker's data root. The result is kept until the host's table changes, at most 60 s.

### 6.3 Setup upload

Archive uploads into the setup helper are re-encoded like those of the volume helper (docs/09 R35). The upload extracts at `/storage`, because Docker refuses `/` for a container with a read-only root. Allowed names: `launchroom/`, `launchroom/.storage`, `launchroom/.storage.previous`, `launchroom/lr-v_<16 hex>/`. Directories and those two regular files only, at most 512 KiB, no links, root-owned, `0755` and `0644`. Archive downloads and starts are refused.

**Marker writes.** An upload isn't atomic. launchroomd writes the current content to `.storage.previous` first, then `.storage`. A reader takes `.storage` and falls back to `.storage.previous` when the first can't be parsed. The marker is rewritten when a folder is created or deleted. After writing, probe again and compare the mount (s0).

### 6.4 Format

The guard checks at create and again at start: the device number is a whole disk in `/sys/block`, size and serial match the command, not read-only, no partitions, no holders, not in the host's mount table, not swap, not a known temporary disk. It derives the host path itself (`/dev/<name>` from `/sys/dev/block/<maj:min>`) and requires exactly that one device, with `rw` and no `m`, at `/dev/target`.

Inside, right before writing: open the device exclusively (the kernel refuses a mounted or held one), compare number and size again, no known signature, first and last MiB zero. Then `mkfs.ext4 -q -U <uuid> -L launchroom -m 1 /dev/target` as an argument list, then flush. A disk that already carries the given UUID and a clean ext4 is reported as done. launchroomd's journal turns a leftover of its own unfinished format into `interrupted`.

### 6.5 The data helper

It reads and writes files of any owner, so it needs `CHOWN`, `DAC_OVERRIDE`, `FOWNER` and `SETGID`. All four are in the floor any service may already have (`policy.DefaultCapabilities`), and it reaches only service folders through the same subpath rule. `measure` gets `DAC_OVERRIDE` only, `speed` none. `s0.md` doesn't list this helper, so it is the first point for the lead and the owner (section 14).

The guard allows two volumes only for `copy`, only when both carry the same `launchroom.volume` label, and only when no container has the target mounted.

## 7. Missing disk

launchroomd watches `/proc/1/mountinfo` and `/sys/block` (5 s poll) and probes a declared storage at the start, on a change, before the first start of a service on it, and every 5 minutes. A probe that takes longer than 20 s gives `error`.

| State | When | Services on it |
|---|---|---|
| `ready` | right filesystem, marker with both ids, writable | start |
| `missing` | no device with that UUID, or nothing mounted at the mount point | wait, `storage_missing` |
| `mismatch` | another filesystem, installation or storage id, or no marker | wait, `storage_mismatch` |
| `read_only` | mounted read-only or remounted after errors | wait, `storage_missing` with the message |
| `error` | couldn't be checked | wait, `storage_missing` with the message |

- **Gate**: create and start of a container with a mount on a storage need `ready`. A gated workload is `pending` with its failure code, not a failed deployment: the deployment waits like for a firewall (`docker.ErrNotIsolated`), and fails at its start timeout.
- **Never stop a running container** because of a state. A container that exits meanwhile isn't restarted until `ready`.
- **Coming back**: `ready` triggers a reconcile, which starts the waiting services. Docker doesn't retry by itself (s0).
- **Kind disk** keeps its restart policy: Docker mounts by UUID, so nothing can be written underneath.
- **Kind mount** runs with Docker's policy `no`. launchroomd applies the desired `restart` itself: `always` and `unless-stopped` start again after an exit, with backoff 1 s doubling to 60 s, reset after 10 minutes of running; `on-failure` only after a non-zero exit. The spec's `restart` stays as sent, so `needsStart` keeps reading it.
- **Folder gone** on a `ready` storage: never create it again for a volume launchroomd has seen before (known from the marker). The workload fails with `storage_mismatch` ("the folder of this volume isn't on the disk"). An empty database in place of a lost one is worse than a stopped one.
- **Detach** (interface): refused while a service, old copy or retirement uses the storage. Then it leaves the NodeState, launchroomd removes its `lr-st_` volume, and "Safe to detach" needs `inUse: false`.

Interface: the service says "Waiting for its disk: fast-disk isn't connected to server-1" with a link to the Storage page. That page shows the last known numbers and what to do.

## 8. Sizes

Free and total space come from the probe. Sizes per folder come from `measure`: at the first sight, then every 30 minutes together with the disk breakdown, but spaced so that measuring takes at most 2 % of the time. Hard links count once, holes don't count. `VolumeUsage` in the breakdown carries volumes on storages too, so existing readers work; old copies have `name` set.

`BackupResult.liveBytes` is the volume's size when the backup ran: for file volumes from the same walk, for databases from `measure`. A failure to measure never fails the backup.

## 9. Deleting data

`deleteVolumes[]` entry on a storage, in this order: refuse unless the storage is `ready` (outcome `refused`, "fast-disk isn't connected", retried); refuse a declared name; refuse with a user container; check labels and options; run `empty` in the data helper; remove the folder from the marker; remove the Docker volume. The empty folder itself stays until the next setup upload and holds nothing; the report leaves out empty folders that no volume or marker names. `absent` needs both: no Docker volume and no folder with content.

A copy on the server's own disk is a plain `docker volume rm`, as today.

Deleting a service: its old copies are requested together with the volume's own retirement, after the same retention and final backup. The delete dialog names them. Removing a storage in the interface never deletes files: it needs a storage without data, and "Remove" says that the empty `launchroom` folder stays.

## 10. StoragePlan

`App\Services\Storage\StoragePlanner`, pure reads, no writes. Data in `App\Data\Storage`.

**Input** `StoragePlanRequest`: target server, purpose, and per item: a key, name, kind (`database`, `bucket`, `files`), size and how it is known, the storage it used before (with its server), the chosen storage or none, `replaces` (bytes freed on a storage because the target volume is emptied first), and whether a second copy is needed at the same time.

**Output** `StoragePlanData`: per item the suggested storage, the chosen one, needed bytes, `estimate` bool, warnings, refusal; per storage of the server (own disk included) free now, free after, speed rating, state; and `ok`.

**Size, first that exists**: the live measurement; `backup_runs.live_bytes` of the snapshot being restored; else the snapshot's size, as an estimate. For databases the estimate is three times the dump, because a dump leaves out indexes and dead rows. The factor is a constant on the class with its reason.

**Needed** = size + 5 %, on top of a reserve that stays free: 1 % of the disk, between 512 MB and 2 GB, the rule of `dbmaint.reserve()`. Items on the same storage add up. Several open runs count too: each open move, restore and import reserves what it hasn't written yet.

**Suggestion**: the storage it used before when it is ready on the target server; for databases the fastest rated one with room; for buckets and files the one with the most room. A storage without a speed test ranks after rated ones, a slow one last for databases. Always shown.

**Refusals** (`StoragePlanRefusal`)

| Reason | When |
|---|---|
| `no_space` | doesn't fit. Carries needed, free, and the ways out: add a disk, another server, leave it out |
| `storage_missing` | the chosen storage isn't ready |
| `wrong_server` | the server doesn't see it |
| `conflict` | two servers report it |
| `unsupported_server` | the server has no `storage` feature |
| `same_storage` | source and target are the same; also a standby copy on its primary's shared storage |
| `unsuitable` | sshfs, s3fs, rclone and similar for a database; a Bucket where extended attributes don't work |
| `size_unknown` | nothing known: a warning in a restore as new, a refusal where something would be stopped or emptied |

When only the estimate doesn't fit but the raw size does, it is a warning that needs a confirmation. When a database restore in place fits only after counting `replaces`, it is a warning as well.

**Warnings**: `estimate`, `slow`, `network_database`, `unknown_speed`, `tight` (less than 10 % free afterwards), `temporary`.

**Callers, each twice: when shown and again under the lock when it starts.**

| Caller | Item size | Notes |
|---|---|---|
| New service, new volume | none | only state and warnings |
| `StartStorageMove` | live | |
| `StartRestore` in place | snapshot | another storage than today's: new name, the old location becomes a `kept` copy (`restored`), then restore |
| `StartRestore` as new, point in time | snapshot | the dialog shows both sizes |
| `StartVerification` | snapshot | `VerifyRestoreSpec.storage` = most room; nothing fits: skipped with the reason, no failure |
| `ReplaceServer`, recovery mode | last backup's `live_bytes` | the "Storage" step, below |
| `MovePlanner` (server and control-plane moves) | live | per service; replaces the single free-space sum. The dashboard's transfer disk stays a second check until S5 |
| Environment copies | live | target volume's storage |
| `StartDatabaseUpgrade` | live | old and new exist together |
| `StartImportRun`, `ImportServers` | `expected_bytes` | |

**"Storage" step** in Replace server, Move to another server and the recovery checklist, before data is written: one row per old storage of the affected services with its size and services, and a target: a storage of the new server, "Set up a disk" (opens the add dialog and returns), the server's own disk, or per service, including "Leave out for now". Preselected with the suggestion. Continue stays off while an item is refused. Hidden when neither server has a storage.

`TransferStore::freeBytes()` and the 20 MB/s estimate stay as they are.

## 11. Dashboard

### 11.1 Routes

| Route | Name | Controller |
|---|---|---|
| GET `storage` | `storage.index` | `StorageController@index` |
| GET `storage/{storage}` | `storage.show` | `@show` |
| PATCH `storage/{storage}` | `storage.update` | `@update` (name) |
| POST `servers/{server}/storage` | `servers.storage.store` | `@store`: create, adopt or format |
| POST `storage/{storage}/retry` | `storage.retry` | `@retry` |
| POST `storage/{storage}/test` | `storage.test` | `StorageTestController@store` |
| POST `storage/{storage}/confirm-shared` | `storage.confirm-shared` | |
| POST `storage/{storage}/detach`, `/attach` | `storage.detach`, `storage.attach` | |
| DELETE `storage/{storage}` | `storage.destroy` | |
| DELETE `storage/copies/{copy}` | `storage.copies.destroy` | |
| GET `services/{instance}/storage-plan` | `services.storage-plan` | JSON for the dialogs, `?storage=` |
| POST `services/{instance}/storage-move` | `services.storage-move.store` | |
| POST `services/{instance}/storage-move/{move}/cancel`, `/go-back` | `services.storage-move.cancel`, `.go-back` | |

Place the static `storage/copies` route before `storage/{storage}`. Follow the prefix the neighbouring service routes have in `routes/web.php`. Throttle: 6 per minute for store, test and storage-move, 20 for the rest.

`store` takes `{action, name, found: {kind, device?, uuid?, mountPoint?}, confirmName?}`. Everything else (size, serial, filesystem, source) is read from the server's last report, never from the request. `format` needs `confirmName` equal to the disk's kernel name as shown ("sdb") and `temporaryAck` when the provider is a cloud and `temporary` isn't known.

### 11.2 Pages

Sidebar item **Storage** after Servers (`features/app-shell/nav-items.ts`, `placement: 'main'`), for everyone with View. Its count: storages missing or in conflict.

**`pages/storage/index`**, props `StorageIndexPageData`:
- `storages[]`: id, name, type (`disk`, `network`), image, server(s), state, total, free, used by launchroom, services (first few, count), speed `{rating, seqWriteMbps, readIops, fsyncMs}` or null, old copies' bytes, conflict.
- `servers[]`: id, name, unavailable reason or null, own disk (total, free, services), `found[]` with what can be done (`create`, `adopt`, `format`, or a blocked reason in words).
- `can`: add, move.

Cards with an image per type like the server devices, no table. "Add storage" picks a server and shows its found disks. A server without the feature says why: "Update Docker to use Storage", "Update server-2 to use Storage", "Storage isn't available with rootless Docker" or "on a Mac".

**`pages/storage/show`**, props `StorageShowPageData`: the same item plus services with sizes, old copies with Delete, folders of unknown origin (named, no action), speed with the scale, where the data is on the server, attached since, open moves, and `can`.

**Service** settings: the Volumes section shows each volume's storage, size and **Move to another storage**. The dialog: target cards from the plan (speed, free after), size, expected time and downtime, warnings, the old copy's note. While a move runs, a panel on the service shows phase, progress and Cancel.

**New service and Add database**: a storage picker when the chosen server has more than the own disk. **Server page**: the disk section lists the storages below the own disk. **Restore dialogs, Replace server, Move**: section 10.

Realtime: `StorageUpdated` and `StorageMoveUpdated` on the team channel carry ids only, the page reloads its props. Move progress is polled with the page's existing partial reload.

### 11.3 Speed

`server_test` with `storage` runs the disk part in the data helper (`speed`) on a throwaway folder. Ratings in `App\Support\Storage\StorageSpeed`, next to `ServerTestReference`: `slow`, `fine`, `fast` for databases from read IOPS and fsync latency, the worse of the two; MB/s is shown and doesn't rate. Thresholds are estimates until calibrated and say so on the class. A new storage is tested once after its setup. A test never runs while a move uses the storage.

### 11.4 Copy

The interface says Storage, disk, network storage, old copy, and "its data". Never "volume" for this concept, never "agent" or "daemon".

## 12. Later steps: what is already fixed

- **S2b suggestions**: `StorageSuggestions` query on `StoragePlanner`, `ServerDisk::cause()` and the forecast. Dismissals in a small table with the size at dismissal.
- **S3 NFS**: new `StorageKind` `nfs` with `address` and `exportPath`, behind a **new** feature `networkStorage`, so servers with `storage` only never see it. Guard shape 3, restart policy `no` as for mount. Extended attributes test in `probe`-like setup, result on the storage. `StorageBlock` and the plan's `unsuitable` already exist.
- **S5 large copies**: only `TransferStore` and the plan's second check change.
- **S6 bring the disk along**: the marker has the volume ids and names since S1. Adopt with the same installation: the storage row gets a new owner after the old server reported it gone, or after "The disk is detached there or the server is off" (`storage.takeover_confirmed`). Then volumes switch `server_id` and keep name and `storage_id`. "This is a copy" adopts with new ids.
- **S7 shared app volumes**: one flag on `volumes`, off by default, only on a shared storage, never for managed databases. Then `Placer` stops pinning. `NodeState` needs nothing: two servers declare the same volume name. Exclusive claim for databases on network storage: a file in the volume's folder, written by launchroomd, a protocol addition of its own.

## 13. Who builds what, and tests

No file belongs to both. The protocol types are done; a needed change goes to the lead first, since both sides build on it.

**Go builder**: `daemon/`, `deploy/` (compose line `/proc/1/mountinfo:/host/mountinfo:ro`, tools image and pin, release and CI build of it), `protocol/` fixtures if needed, docs/09 §6 and R35, docs/03 §14 corrections, docs/11 for the compose line. Order: names and policy, guard, tools binary, storage watcher and report, reconciler, tasks, backup paths, sizes and doctor.

**Dashboard builder**: `dashboard/`, `site/content/docs`, docs/07, docs/08, docs/14, docs/05 §1.1. Order: migration, models, policies, report handling, NodeState, planner, setup and page, move, S4 callers, dialogs.

**Go tests**
- Guard: a table of refusals for every option, subpath, name, label, restart policy, device and upload name; an existing volume with other options; no mount table; both fuzz targets extended.
- The unchanged spec hashes stay green, and a volume on a storage has a different one.
- Reconciler with `dockerfake`: gate per state, start after `ready`, no stop of a running container, folder missing, restart backoff for kind mount, id to name with an old copy present, deletion by name with the id still declared.
- Copy: a table of trees (hard links, holes, ACLs, attributes, links, odd names, changed file with same size and mtime), fence and no fence, `source_changed`, space, interrupted and repeated pass.
- Every backup path of 4.1 with an old copy present: the declared volume is read and written, the copy isn't.
- Integration in dind with a loop disk: setup, format, wrong or not blank disk refused, service on the disk, reboot order, disk missing and back, deletion frees space, a Postgres under write load moved with row counts compared, launchroomd killed in each step of 5.3.

**Dashboard tests**
- Transition tables, policy matrix, scoped bindings, audit events.
- `StoragePlanner`: a table per refusal, warning, size source and suggestion.
- `AdvanceStorageMoves`: every cell of 5.3 as one case with faked task results; the switch is one transaction; a second tick changes nothing.
- NodeState: byte-equal output for a server without storages (golden), declared volumes during a move, no new version without the feature, old copies in `deleteVolumes`.
- Outcomes by name; a copy's outcome never touches the volume or its retirement.
- Report handling: conflict, unavailable, mismatch, marker of a removed storage.
- Each caller of section 10 refuses before anything is stopped or deleted.
- Every enum case has words in the interface.

**Together, at the end (lead)**: a database moved end to end on fake servers, one cancel in `finishing`, one restore after the original storage is gone.

## 14. Open questions

**Both approved by the owner on 2026-12-26**, within these limits:
- The data helper: no network, only the folders of the volume it works on, the four listed capabilities and no others.
- The look at an unmounted disk: read-only, one whole disk or partition at a time, no network, no capabilities, fixed code from the tools image. It reports only the filesystem type, its UUID, its label and launchroom's marker, never file contents or names. Anything beyond this goes back to the owner.

The lead accepts point 4 as designed: no new version for a server that loses the feature. Point 3 was accepted first and reversed on 2026-12-26: the content is read back (5.2).

For the owner, because they go past what `s0.md` lists:

1. **The data helper's rights** (6.5): `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID` in a container without network that sees only the folders of the volume it copies or deletes. Any service can have the same today. Without it launchroom can't copy, measure or delete data on a storage, so S2 waits for a yes.
2. **Looking at an attached disk that isn't mounted.** launchroomd sees its size and model, not whether it has a filesystem, its UUID or a marker. That needs read-only access to the device, and `s0.md` allows device access only for formatting. Designed without it: such a disk is offered as "Set up", and the format helper refuses when it isn't blank. The cost: a disk that already has a filesystem but isn't mounted can't be used from the interface, and S6 finds a moved disk only through the dashboard's records. Recommended: allow the probe read-only access to one unmounted whole disk or partition.

For the lead:

3. Reading the content back from the new disk: done, see 5.2.
4. A server that loses the feature gets no new version at all (3.4). The alternative stops its services.

## 15. Not proven

Seen on Engine 29.4: copy of image content into an empty subpath folder, start refused without the folder, archive upload through a subpath mount, owner kept. Not tried: Engine 26 itself, the guard's probe comparison, ctime and fence on xfs and btrfs, UUID through the filesystem's ioctl on older kernels (fallback: such a mount is offered as kind mount), and everything in `s0.md` "Not tested".
