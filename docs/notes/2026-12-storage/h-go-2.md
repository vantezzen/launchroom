# Hand-off: Storage, server side, part 2 (D170)

Claims (contract-2 §1.6), streams between servers (S5) and the fix for copies that lost data. Built in `daemon/` and `protocol/`, with docs/03 §14.5 and §14.6, docs/09 and `protocol/CHANGELOG.md`. Nothing is committed. Nothing of S3, 3.8 or S7.

## Problems and open points

- **server-1 runs an older build**: without streams, without the fix below for listing containers, and without a fix in the probe. That probe reported "no server files" when the only one was missing at its first look. It needs a rebuild before claims or streams are tried there.
- **Docker blocks inspecting a container while an archive is written to it.** launchroomd inspected every managed container in each pass, so during a long extraction the list failed after 10 s, and with it reconcile and reports. Streams made it visible. Restores and staged imports use the same kind of helper and calls, so they should have had it too; I didn't reproduce it with them. Helpers that are never started now come from Docker's list without an inspect, in launchroomd and in doctor.
- **`storageClaims` is announced now.** S6 has to ship in the same release or get its own flag.
- Two moves in opposite directions can block each other: each server has one slot for heavy tasks.
- The first chunk has to arrive within 15 minutes. That may be short for a Bucket with millions of files.
- A service moved back to its old server later replaces what is still there (`replace: true`).

## Not verified

- Two real servers. The stream ran from one volume into another on one Docker, against a test copy of the dashboard's rules, not against the real endpoints.
- A real NFS or SMB share, and two launchroomd on one. In the real test the other server is only its file. Two servers starting at once are tested with fakes.
- A stream interrupted or restarted on real Docker (fakes only), and a stream of more than 100 MB.
- Engine 26 to 28, amd64. The full suites weren't run, as agreed.

## Seen working against real Docker

Own test server, through dockerd-guard.

| Test | Shows |
|---|---|
| `TestVolumeStreamBetweenServers` | 200 objects with attributes, a 100 MB file with a hole, a hard link and a socket link arrive the same: content, owners, modes, times. Read back before it counts |
| `TestContainersAreListedDuringACopy` | the server's containers are listed within the normal time while an archive is read or written |
| `TestStorageClaimedByAnotherServer` | Postgres waits as `pending` / `storage_claimed`, starts once the other claim is gone, and gives its own claim back when removed. The data stays |
| `TestStorageCopyContent` | the copy fix |
| `TestSameHostVolumeCopy` | another platform's volume: files only, and the result says `not_copied` |

Also passed: all other `TestStorage*`, `TestBucketKeepsMetadata`, `TestDataTransferVolumeRoundTrip`, `TestVolumeBackupAndRestoreThroughRestic`. On server-1, with the build of that time: a chain of four moves with the same checksum after each.

Unit tests with `-race` and lint pass for all touched packages. The dashboard's contract tests pass against the fixtures (226).

## Only tested with fakes

Every pair of claims, takeover with the 150 s wait, unreadable or lost server files, releasing claims, damage on the way, a source that reads something else the second time, a restart of source or target, timeouts, all stream refusals.

## Decisions

- Claims go to the server's own file on every storage, also a local disk. The marker isn't changed on shared storages after the setup.
- A higher epoch alone doesn't win over another claim. Only `takeoverFrom` does, for that one server, or `goneServers`.
- A server file that can't be read stops `exclusive` claims on that storage, not `shared` ones.
- A volume without `claim` behaves as before.
- Room is checked before the target volume is emptied, also on Docker's own disk.
- Order on the target: extract, remove the helper, set attributes, read back, succeed. The read-back shares its code with the copy between disks. It uses the new command `verify` of the data helper, with `DAC_OVERRIDE` and read-only, within the approved rights.
- Holes in a file are filled on the target, so it can need more space there. Named pipes are skipped. A path deeper than 512 folders can't be read back, so the stream fails.
- Restores, imports and data from other platforms aren't read back, and their wording doesn't claim it.

## Dropping the source after a server move

Read in the code, not run: a move never does it. `RetireMovedServer` needs a person's typed confirmation and leaves the Docker volumes. `VolumeRetirements` come only from deleting environments, projects or volumes and from database upgrades. An old place on an extra disk is remembered as an old copy that people delete. Rolling back discards only the target's half copy.

## For the dashboard builder

- An import counts as copied only with `verified: true` **and** when `chunks`, `sha256` and the counts equal the export's result.
- Treat a missing claim as given back only while the storage is `ready`. `claims` has this server's own first, at most 1024.
- `storage_claimed` and `storage_missing` both come with phase `pending`. The fixtures `report.storage.json` and `report.claims.json` now say so too.
- `streamRefusal`: `target_differs` means the target's disk, `stream_differs` the way there or a source that changed.
- `lastChangedAt` exists only for volumes on a storage, not on Docker's own disk.
- Your protocol classes weren't changed.
