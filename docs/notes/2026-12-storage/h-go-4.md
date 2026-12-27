# Storage, server side: disks from another server (S6), one volume on several servers (S7)

Contract: [contract-2.md](contract-2.md) sections 3 and 4. Protocol: [docs/03](../../03-daemon-protocol.md) §14. Nothing is committed.

## Open

- **`NodeStateValidator` (PHP) has no rule for shared claims** on `buckets`, `walArchive`, `meilisearch` or `stop.noInit`. launchroomd refuses such a document. The contract tests don't replay the `enforcedBy: state` fixtures, so they are green without the rule.
- **`StorageStatus` (PHP) had no `moved`** when this was written. `claimedBy` was there.
- **The storage tools image changed** (`identify` tells the disks of one btrfs apart). It has to be pinned again, and loaded on server-1.
- **Lost `storage-claims.json`** together with a restored dashboard and an old claim on the share: accepted, unchanged from [h-go-3.md](h-go-3.md).

## Different from the contract

- `expect.server` is new: `take_over` names the server the disk comes from. A disk that meanwhile went to a third server is refused.
- `take_over` and `fork` are for `kind: disk` only.
- The marker of xfs and btrfs can't be read without mounting. `found[]` has it for ext4 only; the dashboard matches the others by UUID. On an unclean ext4 the marker may be old, so the result of `take_over` is what counts.
- Database and Bucket images are also recognised by name. That stops only the workload (`storage_claimed`), not the whole document. A renamed image without one of the four fields isn't recognised. Accepted; the dashboard warns before shared use is turned on.
- `moved {from, to}` instead of only the old address: while the server waits for the old one, `address` still is the old one, and the new one was in no field.

## "This is a copy" (`fork`): what it writes

Before writing: right installation, known marker version, no copy of the disk here, no claim of any server, and this server doesn't declare the original. Then three writes, each flushed and read back:

| Step | Writes | A crash during it leaves | A crash after it leaves |
|---|---|---|---|
| 1 | old marker to `.storage.previous` | `.storage` is old: still the copy | the same |
| 2 | new marker to `.storage` | `.storage` cut off, `.previous` old: still the copy | the new storage |
| 3 | new marker to `.storage.previous` | `.storage` is new: the new storage | done |

Repeating the task finishes it from every one of these. The new marker has a new storage ID, this server, and no volumes. Every folder stays as a file nobody uses. `take_over` writes in the same order, but keeps the ID and the volumes and only changes the server. Neither copies, formats or repairs. The filesystem UUID stays the same, so a copy can still not be attached beside its original.

## Refusals

| Reason | When |
|---|---|
| `other_installation` | marker of another launchroom |
| `marker_version` | marker of a newer version; the older one beside it doesn't count |
| `duplicate` | two disks with one UUID on this server |
| `other_server` | marker names a server that isn't this one, the expected one or gone |
| `claimed` | claim, or unreadable file, of a server that isn't gone; `fork`: any claim |
| `in_use` | `fork` while this server declares the original |

A storage in use with a copy beside it is `mismatch`: running services go on, nothing new starts.

## Shared volumes

While another server has a claim on a volume, or its file can't be read, these are refused: deleting, emptying, restoring, importing, point-in-time recovery, the final copy, streaming to another server, and paused backups and exports. Live backups go on.

## Seen working

Docker 29.9.1 in an own test server, through dockerd-guard. The second server is a container of its own with its own Docker and launchroomd, without the guard. The first four tests also pass with both servers on Docker 26.1.4.

| Test | Shows |
|---|---|
| `TestStorageDiskMovesToAnotherServer` | Planned: 300,000 rows, same checksum on the other server. Then that server's disk is taken as it was under write load: every one of the 415,000 confirmed rows is there. The old server gets the disk back with its old state: `mismatch`, nothing starts |
| `TestStoragePulledDiskMounts` | ext4, xfs and btrfs taken while Postgres writes mount again without a repair, no confirmed row is missing |
| `TestStorageCopiedDisk` | all three filesystems: the copy is reported, the running service isn't touched, a new one waits; `fork` on the other server, and a service runs there |
| `TestNFSVolumeOnTwoServers` | second instance waits for the first server's claim, turning it on restarts nothing, final copy and deletion are refused until the other server is off |
| `TestNFSAddressChanges` | `moved` appears after 36 s and goes away with the old address back |

`TestStorageCopiedDisk` found a mistake: the kernel doesn't mount an xfs beside its copy, and launchroomd said "the disk isn't connected". It names the copy now.

On Docker 26 the second server couldn't write the marker at first. launchroomd asked Docker to give the files to the container's user, and Docker 26 can't look that up in the tools image, which has no `/etc/passwd`. Real servers never had this, because dockerd-guard leaves that request out. launchroomd doesn't ask for it any more (`Engine.CopyAsRoot`).

The first server "dies" by a copy of its disk at one moment and stopping its launchroomd and containers, not by cutting power.

All other `TestStorage*` and `TestNFS*` pass again on 29.9.1. Unit tests with `-race` and lint pass for `state`, `storage`, `storagevol`, `storagetools`, `reconcile` and `backup`, `make lint-deploy` too, and the dashboard's contract tests (230).

## Not verified

- A real block storage volume of a provider, amd64, two servers with separate kernels.
- Docker 26 for `TestNFSOtherPortReconnects`, `TestNFSAddressChanges`, `TestNFSFirewallOpenConnection` and `TestNFSTwoServers`.
- dockerd-guard on the second test server.
- Two paths to one disk without multipathd count as copies.
- Full suites, as agreed. Integration tests are vetted, not linted.
