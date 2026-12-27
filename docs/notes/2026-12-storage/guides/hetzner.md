---
title: Attach storage at Hetzner
description: Create a Hetzner Cloud Volume, attach it to your server, and make it larger or move it later.
---

Hetzner's block storage is called **Volumes**. A Volume is a network disk for a Hetzner Cloud server, between 10 GB and 10 TB.

## Before you start

- **Cloud servers only.** Hetzner's dedicated servers can't use Volumes. For a dedicated server, order an additional drive through a support request in Robot. Servers from the Server Auction can't be extended. Then follow the [general guide](general.md).
- **Same location.** The Volume and the server must be in the same location, for example both in `fsn1`.
- A server can have up to 16 Volumes. A Volume can be attached to one server at a time.

Prices are on Hetzner's [block storage page](https://www.hetzner.com/cloud/block-storage/).

## Create and attach a Volume

1. Open your project in the [Hetzner Console](https://console.hetzner.com) and choose **Volumes** in the left menu.
2. Choose **Create Volume**.
3. Set the size and enter a name that is unique in the project.
4. Select your server.
5. Set the mount option to **automatic**.
6. Choose the filesystem: **EXT4** or **XFS**.
7. Finish creating the Volume.

With **automatic**, Hetzner formats the Volume and mounts it at `/mnt/HC_Volume_<volume ID>`. No command on the server is needed. Hetzner's mount script also adds the Volume to `/etc/fstab`, so it is mounted again after a reboot.

With **manually**, the Volume arrives without a filesystem and isn't mounted. **Show configuration** displays the commands for it.

If a new Volume doesn't appear on a server that has been running for a long time, power the server off and on once. A soft reboot isn't enough. Servers created before 30 November 2018 also lack the script for automatic mounting.

[launchroom steps: added when the Storage page exists]

## Make it larger

A Volume can grow to 10 TB while it is in use. It can't shrink. To get a smaller one, create a new Volume and copy the data.

1. Increase the size of the Volume in the Hetzner Console.
2. On the server, find the Volume. `MODEL` shows `Volume`, and `SERIAL` is the Volume ID from the Console:

   ```bash
   lsblk -So NAME,MODEL,SERIAL
   ```

3. Grow the filesystem. This doesn't format anything. Replace `sdb` with the name from step 2.

   For EXT4:

   ```bash
   sudo resize2fs /dev/sdb
   ```

   For XFS:

   ```bash
   sudo xfs_growfs /dev/sdb
   ```

## Move it to another server

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the Volume.
2. Unmount it. Replace the path with your Volume's mount point:

   ```bash
   sudo umount /mnt/HC_Volume_12345678
   ```

3. Remove the Volume's line from `/etc/fstab` on the old server.
4. Detach the Volume in the Hetzner Console.
5. Attach it to the other server. It must be in the same location.
6. Mount it there. **Don't format it again: formatting deletes the data.**

Hetzner doesn't attach a Volume to two servers at once. This also protects your data: EXT4 and XFS are made for one server at a time.

## Network storage

Hetzner's documentation lists no managed NFS service. A **Storage Box** can be mounted by several servers over SMB/CIFS. It suits files and archives that several servers read. Don't put a database on it.

## For databases

Volumes have one performance level, based on NVMe SSDs and reached over the network:

| | Sustained | Burst |
|---|---|---|
| IOPS (read and write) | up to 5,000 | up to 7,500 |
| Throughput | up to 200 MB/s | up to 300 MB/s |

## Snapshots and backups

Hetzner has no snapshots or backups for Volumes, and the backups and snapshots of a server leave attached Volumes out. Hetzner keeps every block on three physical servers, which protects against broken hardware but not against deleted data. Keep launchroom's backups on.

## Sources

Checked on 2026-12-26.

- https://docs.hetzner.com/cloud/volumes/overview/
- https://docs.hetzner.com/cloud/volumes/faq/
- https://docs.hetzner.com/cloud/volumes/getting-started/creating-a-volume/
- https://docs.hetzner.cloud/cloud.spec.json (the API reference: same location, device path, no downsizing, automount on attach)
- https://github.com/hetznercloud/hc-utils/blob/master/99-hc-volume-automount.rules (Hetzner's mount script: mount path and `/etc/fstab` entry)
- https://docs.hetzner.com/storage/general/which-storage-is-right-for-me/
- https://docs.hetzner.com/storage/storage-box/general/
- https://docs.hetzner.com/storage/storage-box/access/access-smb-cifs/
- https://docs.hetzner.com/robot/dedicated-server/dedicated-server-hardware/dedicated-server-hardware-overview/
- https://community.hetzner.com/tutorials/howto-linux-mount/ (unmounting)
- https://www.hetzner.com/cloud/block-storage/

## Not confirmed

- The exact Console labels for detaching, attaching an existing Volume and changing its size. The docs describe the actions but not the buttons.
- Whether the Console offers automatic mounting when an existing Volume is attached to another server. The API has an `automount` option for it.
- Whether the filesystem commands work while the Volume is mounted. The FAQ says a Volume can grow while in use, but doesn't say it for this step.
- "Don't put a database on it" (Storage Box) is our recommendation. The Hetzner pages read don't mention databases.
