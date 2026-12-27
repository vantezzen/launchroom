# Volumes that record no owner

A volume created before its workload (move, hand-over, second server) has no `launchroom.service` and `launchroom.environment` label, and Docker can't add labels later. Its deletion was refused for good with "belongs to another service".

## Rule now

`docker.CheckServiceVolume` decides for mounts, one-off tasks, volume access, copies and deletions alike. `VolumeOwner.Exact` is gone.

| Labels | Result |
|---|---|
| both match | fine |
| both missing | fine, the volume id decides; a deletion logs "the volume to delete records no owner, its id matches" |
| one missing, the other matches | refused: "records only a part of its owner" |
| any other value | refused: "belongs to another service" |

All other conditions of a deletion are unchanged: name, volume id, managed label, server label, storage, not declared, not in use.

## Why the labels aren't filled in at creation

The NodeState has no environment for a volume without a workload, and `volumes[].service` alone would give a volume with half an owner, which is refused. A new field isn't needed: the id is enough.

## Other places checked

| Place | Result |
|---|---|
| Old copies | same check, fixed with it. A copy's target always gets both labels |
| Deletion on a storage | the folder's id in the marker is checked too; no owner needed |
| Backups, restores | check the id only |
| Volume access, one-off tasks, mounts, copies | accepted a volume without an owner before |
| dockerd-guard | looks at the managed and server label, never at the owner |

## Open: a machine enrolled again under a new server id

From reading the code, not tested. launchroomd doesn't see volumes with the old server's label:

- Deleting one on Docker's own disk reports `absent`, and the dashboard takes that as deleted. The data stays.
- Deleting one on a storage that has files fails every time, because Docker still has the old entry under that name.

This has nothing to do with the owner labels, and accepting another server's label would drop a condition of the rule.

## On update

A deletion that was refused for this reason is tried again on every pass, so the new version carries it out at its first pass. `preparedVolumes` is older than storages (D56), so this can happen on any installation that moved services between servers.

## Seen working

Docker 29.9.1, own test server, through dockerd-guard: `TestStorageOwnerlessVolume` (ext4) and `TestNFSOwnerlessVolume`. Volume without a workload, a service writes into it, moved to Docker's disk, old copy deleted while the service runs, second volume deleted, then no service volume is left. Each condition alone: `TestDeleteOwnerlessVolume`, `TestOwnerlessOnStorageRefused`.

## Added 2026-12-27: deletion after a share changed its address

Seen on the dev servers: the NFS server came back with another address. The storage's own entry followed, but a volume without a service is never started again, so its entry kept the old address. dockerd-guard then refused the helper that empties the folder ("isn't on the storage its label names"), on every pass. `Manager.Delete` now calls `renew` first. Test: `TestDeleteAfterTheAddressChanged`.

Known, left out: when a shared volume is deleted, another server that used it before keeps its Docker entry. The entry holds no data; launchroomd logs that it can't measure the folder.
