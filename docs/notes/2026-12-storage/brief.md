# Storage (D170): brief

Written 2026-12-26 by the lead. Starts after workstream DI (D169, `h-di.md`) hands off: both touch the protocol, the server page and `daemon/internal/state`.

## Why

A managed Postgres grew past 180 GB and filled the owner's production server. They want to attach block storage and move the database onto it, from the interface.

## Owner decisions

1. **Everything happens in the interface.** Adding an attached disk needs no command on the server.
2. **Databases on network storage: warn, don't block.**
3. The concept is called **Storage**, never "volume" (that word is taken by service volumes). Sidebar item "Storage", with an image per type like the server devices.
4. Types: **attached** (cloud block storage, second disk, USB) and **network**.
5. A service's storage can be changed later. launchroom moves the data in the background and checks first that it fits.
6. A speed check places each storage on a slow-to-fast scale with colour and MB/s, warns before a database moves to slow storage, and recommends a better one when there is one.
7. Data lives in a `launchroom` folder on the storage.

8. **Formatting a blank disk from the interface: yes** (2026-12-26), only for disks without partitions, a filesystem signature or a mount, after typing the disk's name.
9. **Restores and server moves know about storage** (2026-12-26): data that lived on a large external disk must not be put back on a small main disk without asking, and a transfer lets you choose the storage per service.

10. **Network storage launchroom mounts: yes, and flexible** (2026-12-26). "The fact everything must be in a launchroom folder significantly reduces the risk for anything here. Let's also really try to be flexible here! I'd say IPv6, host names and public addresses and a different port should also be ok." The exact rule, NFS 4.1 next to 4.2, and one file per server on a shared storage are in `contract-2.md`. Public addresses warn and need a confirmation. Still refused: addresses that lead to the server itself, reserved ranges, and the networks of Docker and launchroom.
11. **A database that was taken over is stopped on its old server** (2026-12-26): "Yes in that case its ok." Only a managed database on shared storage, only after a person confirmed that the old server is off, once that server reaches the dashboard or the storage again (`contract-2.md` 3.8). In every other case a running service is never stopped because of its storage.
12. **Kept as designed in `contract-2.md`** (2026-12-26): a database too large for a dump is copied as its stopped data folder between servers with the same CPU type and image; a service is stopped for the whole of a large copy; everything on a disk moves together; whoever may change a service's volumes may turn on use by several servers, after a warning. SMB stays out of this version.

## Security model (the hard part; to be proven in S0)

> **Superseded by `s0.md` (2026-12-26), approved by the owner the same day.** The bind shape below is unsafe on shared storage. The new rule: Docker mounts a local disk by its UUID, a container gets only the subpath `launchroom/<generated name>` (Docker Engine 26 or newer), and the guard reads the host's mount table. The compose change reaches existing servers with the signed release bundle, which carries `daemon/compose.yml` (read in `daemon/internal/update/release.go`, not tested). Where this section and `s0.md` differ, `s0.md` wins. Approved: the guard's read-only mount list, a short-lived container that formats one blank disk, and Docker Engine 26 for Storage. Anything that needs more than this goes back to the owner.

Today dockerd-guard refuses every host path and every volume driver option (docs/09, `guard/objects.go` `createVolume`, `guard/container.go` `checkMounts`). Decision 1 rules out approval by a command on the server, so the guard itself has to tell a safe disk from a dangerous path. A compromised dashboard or launchroomd must gain at most a `launchroom` folder on an extra disk.

The guard accepts a volume with driver options only in one of these exact shapes, and checks the facts itself instead of trusting the caller:

- **Mounted on the server** (however it got there): `type=none, o=bind, device=<mount point>/launchroom/<generated volume name>`. The mount point must be the root of its own mount in the host's mount table, not on the filesystem that holds `/`, `/boot`, `/usr`, `/var`, `/home`, `/etc` or Docker's data root, with a filesystem type from an allow-list. That list covers local filesystems (ext4, xfs, btrfs, ...) **and network filesystems the server or the cloud already mounted** (nfs, nfs4, cifs, ceph, ...). No symlinks in the path. Mount points under system folders are refused.
- **Network storage launchroom mounts itself**: `type=nfs` with fixed options, a literal IPv4 or IPv6 address, a port and an export path, each checked. launchroomd resolves host names. dockerd does the mounting. SMB comes later because it needs credentials.

Every other option stays refused. The new docs/09 rule states what a compromised dashboard gains by this, including writing to an NFS export it can reach. The owner approved the rule on 2026-12-26 (decision 10).

## Behaviour that must hold

- **Missing disk**: when the storage isn't mounted, the service must not start, and nothing may be written to the folder underneath on the main disk. Use the marker file `launchroom/.storage`, checked before every start. The service and the Storage page say which disk is missing.
- **Reboot**: Docker may start containers before a disk is mounted. Test this case.
- **Move**: free-space check with headroom, copy while the service runs, stop, copy the changes, verify, switch, start. A failure or cancel before the switch returns to the untouched old copy. The old copy stays until the user deletes it, and the interface shows the space it still takes, because freeing the full disk is usually the reason for the move. For a database, only the copy made after the stop counts as consistent.
- A move must work when the source disk is nearly full: nothing temporary is written there.
- Backups, SFTP, transfers, retirement and server moves (D56) keep working for volumes on any storage. See the next section for where the data lands.
- Docker volumes can't change their options, so a moved volume gets a new generated name. Don't derive the name from the public id alone any more, and leave existing volumes untouched.

## Restores, replacing a server, and moves

Where this stands today (read in the code and docs/14, not tested):

- **A restore checks no free space** beforehand. Only uploads and imports do (`transfer.Fetch`, `MovePlanner`).
- **Replace server** and recovery mode re-pin every volume of the dead server to the replacement, so everything lands on its main disk.
- **A server move** compares the sum of all data with one disk's free space, and every stateful copy passes through the dashboard's own disk. A 1 TB volume needs 1 TB free there.
- `expected_bytes` comes from the latest backup's size. For databases that is the dump, which can be much smaller than the live database, so the check can pass and the disk still fill up.

One rule for every flow that writes data to a server: **decide the storage per service volume first, check that it fits, then write.** One shared planner (working name `StoragePlan`) answers for a set of volumes and a target server: how much each needs, which storage each goes to, what doesn't fit and why. Used by restore into a service, restore as a new service, point-in-time restore, verification, Replace server, recovery mode, server moves, control-plane moves, environment copies, major upgrades and imports into a service.

- **Size**: record the live size on disk with every backup run, next to the snapshot size, so a restore knows what it needs after the original is gone. For older backups say that the size is an estimate.
- **Suggestion**: the storage it used before when that exists on the target, otherwise the fastest one with room for databases and the one with the most room for files. Always shown, never applied silently.
- **Nothing fits**: refuse before anything is stopped or deleted, with the numbers and the way out: add a disk, pick another server, or leave this service out for now.
- **The disk is missing** (restored dashboard, new server): the storage row exists but its disk doesn't. The Replace server wizard and the recovery checklist get a "Storage" step before data is restored: map each old storage to a disk of the new server, add one, or choose per service.
- **Restore as a new service** needs room for a second copy; the dialog offers a storage and shows both sizes.
- **Moves through the dashboard's disk**: let the transfer folder live on a chosen storage, or stream without staging the whole file. S5 decides with measurements; until then the plan names the limit.
- **Bring the disk along**: when a disk is detached from the old server and attached to the new one, recognise it by its marker and offer to use the data in place, so a dead server doesn't mean a restore from last night's backup. The marker therefore carries the storage id and the volume ids from S1 on, and is checked against the dashboard's records before anything is adopted. Database files need the same engine major and CPU architecture. Data is never adopted while another server may still be using it.

## One storage, several servers

**The filesystem decides, not how the storage was added.** The mount table names the type (`nfs4`, `cifs`, `ceph`, `ext4`), so a network share mounted to `/mnt/data` by the user or the cloud is recognised as shared:

- **Shared** (nfs, nfs4, cifs, smb3, ceph, glusterfs, gfs2, ocfs2): several servers are fine; no alert, no owner.
- **One server** (ext4, xfs, btrfs, zfs, ...): the owner and alert rules below. No override: mounting these twice is what destroys data.
- **Can't tell** (virtiofs, 9p, unknown or other fuse types): treated as one server. The user may confirm that it is made for several servers; the confirmation is audited. Adapters such as sshfs, s3fs or rclone are named as unsuitable for databases.

The Storage page shows the detected kind ("Network storage, mounted by this server"). S0 checks detection with an NFS export the host mounted itself, and that its path holds the marker for both servers.

Owner request (2026-12-26): recognise when two servers use the same storage, move services without copying, and scale a service with a volume over several servers. What is possible depends on the kind of storage:

| | Attached (block device, ext4/xfs/btrfs) | Network (NFS) |
|---|---|---|
| Mounted on two servers at once | Never. These filesystems assume one machine; a second mount can destroy the data, even a read-only one can read garbage | Made for it |
| Move a service without copying | Stop, detach, attach to the other server, start. The user does the detaching at the provider; a provider API can come later | Stop, start on the other server |
| Service with files on several servers | No | Yes, when the app copes with it |
| Database on several servers | No | **Never**: two database servers on one data folder corrupt it |

- **Marker**: `launchroom/.storage` holds the storage id, the installation id, a format version and the volume ids. Named `.storage` because "volume" is taken. It identifies a storage; it is **not** a lock.
- **Who uses it** is decided by the dashboard, not by the file. On a block device mounted twice, each machine caches its own view and may never see the other's write. Every server reports the storages it sees (marker id plus filesystem UUID); the dashboard records one owner per attached storage and hands it to another server only after the old one reported it gone.
- **Two servers report the same one-server storage**: critical alert naming both servers, and no new service starts on it. **Running services are never stopped** (owner decision, 2026-12-26; decision 11 is about shared storage only). A disk cloned from a snapshot has the same ids: offer "this is a copy" and give it new ones.
- **The old server is unreachable**: launchroom can't know whether it still writes. Taking over needs the user to confirm that the disk is detached there or the server is off.
- **An exclusive claim for databases on network storage**: one server at a time, enforced by the dashboard's placement as today, plus a claim that launchroomd checks before starting. The claim is in a file per server next to the marker, with a number that rises at every change of server and no expiry (`contract-2.md` 1.6). A missing server is not proof that it stopped, so it asks as above.
- **Scaling over servers**: app volumes on network storage may be marked "shared by several servers". Only then does the volume stop pinning the service to one server. Off by default, never offered for managed databases, with a plain warning that the app has to cope with several copies writing the same files. SQLite files don't belong there. This revises D73's rejection of volumes across servers, so S7 updates D73 and docs/02. For uploads, a Bucket (D144) stays the recommendation.

## Buckets

A Bucket service keeps its files in a volume, so choosing, moving and restoring its storage works like for any service, and it gains the most from a large, slower disk. Its storage picker recommends capacity over speed. A network storage lets it change servers without a copy. The standby copy on another server (D160) must sit on a different storage: on the same share it is no second copy, so refuse that. Several gateways on one share are S7 at the earliest, after a test. S0 checks that the gateway's object metadata survives on NFS.

## Suggestions

Owner request (2026-12-26): say that a database is getting large, name the storage to move it to, or explain how to get one.

- **When**: a service's volume takes a large share of a disk that is filling up. Reuse D169's growth forecast and largest-consumer query. Size alone is no reason: 200 GB on a 2 TB disk is fine. Thresholds go on the class, with reasons.
- **What it says**, the first that applies:
  1. Much of the database is reusable space: offer maintenance first (D169), since moving would carry the waste along.
  2. A storage on the same server passes `StoragePlan` (room for the data plus its growth) and is fast enough: "Move postgres to fast-disk", with the free space left after the move and the expected downtime. For Buckets and files, prefer room over speed.
  3. Only a slow storage fits: name it with its rating, and don't recommend it for a database.
  4. Nothing fits: "Attach more storage", with the size to get (current data plus forecast growth, rounded up) and the provider's guide.
- **Where**: on the service, the server's disk section, the Storage page, and as one line in the D169 alert. One suggestion per service, dismissible; it returns only when the situation gets clearly worse. Never moves anything by itself.
- **Checked twice**: when shown and again when the move starts.

**Provider guides.** `HostingProvider` (from DMI facts, through `DeviceClassifier`) already names Hetzner, DigitalOcean, AWS, Google Cloud, Azure, Linode, Vultr, OVH, Scaleway, Oracle, UpCloud and Exoscale. It stays display only: it picks a link, never a limit or a decision. The owner's production server is at netcup, which isn't in the list; no guide for it (owner, 2026-12-26).
- Our own user docs, one page per provider under `site/content/docs/servers/storage/`: create a volume there, attach it, what launchroom shows next, detach it to move, prices only as a link. A general page for every other provider and for home servers.
- Write from the provider's current documentation, not from memory, with the date checked. First set (owner, 2026-12-26): Hetzner, DigitalOcean, AWS, Google Cloud, Azure, Vultr and OVH, plus the general page. Drafts of the provider half are in `guides/`; they move to the site with the launchroom steps once the feature exists.
- Name what a provider doesn't offer. A dedicated server may not support its cloud's volumes, so tell the two apart (`isVirtual` facts) and link the general page when unsure.

## What the providers do (from the guide drafts, 2026-12-26)

Read in the providers' docs, not tried on real servers. Details and sources in `guides/`.

- **Temporary disks**: most Azure VMs have a local disk, often mounted at `/mnt`, that can lose its data on a stop or move. Cloud instance-store disks elsewhere can behave the same way. Refuse the ones we can recognise and never suggest them. S0 lists how to tell them apart without a provider API.
- **Identity**: device names change. Store the filesystem UUID next to the marker id; never the device name.
- **Blank or not**: Hetzner and DigitalOcean can deliver a disk formatted and mounted (DigitalOcean only when the volume is created). AWS, Google Cloud, Azure, Vultr, OVH and netcup disks arrive blank.
- **Partitions**: some guides partition the disk, some format it whole. Detection, "is it blank" and growing handle both.
- **Growing**: no provider shrinks a disk. DigitalOcean and OVH want it unmounted first, so growing can mean stopping its services.
- **Boot**: with `nofail` the boot doesn't wait for the mount, so Docker can start first. This makes the missing-disk check the normal case, not a rare one: a service waits for its disk and starts by itself once it is there.
- **virtiofs**: Vultr File System uses it and is shared, while other hypervisors use it for one VM. "Can't tell" stays right; the question names this case.
- **SMB**: Hetzner's network storage is SMB only, so S3 (NFS) doesn't cover it. A share the server mounted itself still works.
- **Azure NFS** requires encryption by default through a helper, so launchroom's own NFS mount may fail there. Say so, and point to mounting it on the server.
- **One disk on several servers** is possible with some AWS, Google Cloud, Azure and OVH disk types, so the alert for ext4/xfs on two servers covers a real case.

## Speed

Reuse `daemon/internal/servertest` (D168) on the storage's folder. The scale for databases uses small random reads and fsync latency; MB/s is shown next to it. Thresholds live next to `ServerTestReference` and are estimates until calibrated on real servers.

## Order of work (2026-12-26)

The owner asked for the full feature, in one commit, uncommitted until everything is ready. Order: contract, S1, S2 with S4, a database move tested end to end, S2b, S3, S5, S6, S7. One owner per area at a time: the Go side (`protocol/`, `daemon/`, `deploy/`) and the dashboard side can run in parallel once the contract is reviewed.

**One release** (owner, 2026-12-26): all steps ship together, and nothing is released early for the production move. The owner's server is stable and runs Docker 29.

**Website, after S7** (S8): a changelog entry, and a feature page of its own for storage management: attached disks and network storage, moving services, speed rating, restores and server moves, suggestions, and launchroom Buckets as a feature. Screenshots come from the finished interface. It states only what was built and tested. The provider guides go live with it.

## Steps

- **S0, spike, first**: prove on a dind server with a loop-device disk, and with an NFS export, that
  (a) the guard and launchroomd can read the host's mount table without new privileges (the guard has no host PID namespace today),
  (b) free space of a storage can be measured,
  (c) both volume shapes work through the guard,
  (d) the missing-disk and reboot cases fail closed.
  Write the results and the final guard rule to `s0.md`. Stop and report when one of them needs a privilege the guard or launchroomd doesn't have.
- **S1**: protocol, guard rule, `storages` table, detection of mounted disks, Storage page, speed check.
- **S2**: choose the storage for a new service, move an existing one, and set up a blank disk (format it) from the interface. The owner's netcup block storage arrives blank, so without formatting they couldn't use S2 without the command line.
- **S2b**: suggestions, and the provider guides (seven providers and the general page).
- **S3**: network storage (NFS) with the warning for databases.
- **S4**: restores, Replace server, recovery mode and moves use `StoragePlan`, with the storage step in their interfaces. **S2 isn't released without S4**: once a service can live on a large disk, its restore has to know that.
- **S5**: large copies in a move without staging on the dashboard's disk.
- **S6**: bring the disk along, and move a service between servers without copying (attached and network).
- **S7**: app volumes on network storage shared by several servers.

Not covered in the first version: rootless Docker and Macs. The page says so there.

## Rules

As in `docs/notes/2026-12-magic/brief.md`: targeted checks, one Docker-heavy step at a time, docs in the same change, screenshots looked at, no git.
