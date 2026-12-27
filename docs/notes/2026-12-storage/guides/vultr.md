---
title: Attach storage at Vultr
description: Create a Vultr Block Storage volume, attach it to your instance, format it, and make it larger or move it later.
---

Vultr's block storage is called **Vultr Block Storage**. A volume is a network disk for a Cloud Compute instance, from 10 GB.

## Before you start

- **Cloud Compute only.** Vultr Bare Metal can't use Block Storage. For a Bare Metal server, see the [general guide](general.md).
- **Same location.** The volume and the instance must be in the same location.
- **Choose the tier with care.** The tier sets the speed and can't be changed later. Not every location has every tier.
- An instance can have up to 16 volumes. A volume can be attached to one instance at a time.

Prices are on Vultr's [pricing page](https://www.vultr.com/pricing/).

## Create and attach a volume

1. In the Vultr Console, open **Storage → Block Storage** and choose **Create Block Storage**.
2. Choose the tier. The Console suggests **Accelerated**. See [For databases](#for-databases).
3. Enter a name and keep **Bootable** at **No**.
4. Enter the size and select the location of your instance.
5. Choose **Create Block Storage** and wait until its status is **Active**.
6. Open the volume. Under **Attached Instance**, choose the **Attach** icon.
7. Select your instance and choose **Attach Instance**.

## Format and mount it

A new volume isn't formatted or mounted, and the Console steps don't do either for you. Connect to the instance with SSH.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty volume before step 3.**

1. Find the volume:

   ```bash
   lsblk
   ```

   The first volume is usually `vdb`, the next `vdc`. The new one has the size you chose, no partitions below it and no mount point.

2. Check that it is empty. Replace `vdb` with your volume:

   ```bash
   lsblk -f /dev/vdb
   ```

   On an empty volume, `FSTYPE` and `MOUNTPOINTS` are blank. If a filesystem or a partition is shown, stop: the volume has data on it.

3. Create a partition and the filesystem:

   ```bash
   sudo parted -s /dev/vdb mklabel gpt
   sudo parted -s /dev/vdb unit mib mkpart primary 0% 100%
   sudo mkfs.ext4 /dev/vdb1
   ```

4. Create the mount point and find the UUID of the partition:

   ```bash
   sudo mkdir /mnt/blockstorage
   sudo blkid /dev/vdb1
   ```

5. Add this line to `/etc/fstab` with your UUID. Without it, the volume isn't mounted after a reboot.

   ```text
   UUID=<your UUID> /mnt/blockstorage ext4 defaults,noatime,nofail 0 0
   ```

6. Mount it:

   ```bash
   sudo systemctl daemon-reload
   sudo mount /mnt/blockstorage
   ```

[launchroom steps: added when the Storage page exists]

## Make it larger

A volume can grow. It can't shrink. To get a smaller one, create a new volume and copy the data.

1. Make sure you have a current backup. Vultr warns that a mistake while growing the filesystem can lose data.
2. Open the volume in the Console and choose the **Edit** icon under **Basics**. Enter the new size and choose **Save Changes**.
3. Grow the partition, then the filesystem. This doesn't format anything. Note the space before the partition number:

   ```bash
   sudo growpart /dev/vdb 1
   sudo resize2fs /dev/vdb1
   ```

   For XFS, use `sudo xfs_growfs /mnt/blockstorage` instead of `resize2fs`.

4. Check the new size with `df -h`.

## Move it to another instance

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the volume.
2. Unmount it and remove its line from `/etc/fstab`:

   ```bash
   sudo umount /mnt/blockstorage
   ```

3. Open the volume in the Console and choose the **Detach** icon under **Attached Instance**, then **Detach**.
4. Attach it to the other instance, which must be in the same location.
5. On the other instance, repeat the mounting steps 4 to 6. **Don't create a partition or filesystem again: that deletes the data.**

Vultr doesn't attach a volume to two instances at once. This also protects your data: ext4 and XFS are made for one server at a time.

## Network storage

**Vultr File System** is storage that several Cloud Compute instances in the same location use together. It isn't NFS on your server: it is mounted as `virtiofs`, with a mount tag from the Console. It suits uploads and other files that several servers share. For a database, use Block Storage.

## For databases

| Tier | Drives | IOPS | Throughput |
|---|---|---|---|
| **Accelerated** | NVMe | 10,000 | 400 MB/s |
| **Performance** | NVMe | 3,200 | 200 MB/s |
| **Premium** | HDD with flash acceleration | 1,500 | 150 MB/s |
| **Standard** | HDD with flash acceleration | 500 | 100 MB/s |

Choose Accelerated or Performance for a database. Volumes from before the tiers existed were renamed: HDD volumes are now Standard, NVMe volumes are Accelerated.

## Snapshots and backups

Vultr's automatic backups leave Block Storage volumes out. Snapshots of volumes are only documented for bootable volumes, through the API. Don't rely on them for a data volume: keep launchroom's backups on.

## Sources

Checked on 2026-12-26.

- https://docs.vultr.com/products/storage/block-storage/provisioning
- https://docs.vultr.com/products/storage/block-storage/faq
- https://docs.vultr.com/products/storage/block-storage/management/attach-instances
- https://docs.vultr.com/products/storage/block-storage/management/resize-block-storage
- https://docs.vultr.com/products/storage/block-storage/management/shrink-block-storage
- https://docs.vultr.com/products/storage/block-storage/mount/linux
- https://docs.vultr.com/products/storage/block-storage/storage-performance-block-storage
- https://docs.vultr.com/products/storage/block-storage/block-storage-snapshot/create
- https://docs.vultr.com/products/storage/file-system/provisioning
- https://docs.vultr.com/products/storage/file-system/faq
- https://docs.vultr.com/products/storage/file-system/mount/linux
- https://manpages.ubuntu.com/manpages/noble/en/man8/lsblk.8.html (the check for an empty disk)

## Not confirmed

- Whether attaching or detaching in the Console restarts the instance. The API has a `live` option to avoid a restart; the Console steps don't mention it.
- The largest size of a volume.
- Whether a volume can be resized while it is mounted, and whether a restart is needed. The docs don't mention either.
- Whether snapshots work for volumes that aren't bootable.
- The device name of a volume on VX1 instances. The mount guide only shows `vdb`.
- The pricing page refused an automated request (HTTP 403), so only the link was taken from Vultr's docs.
- "For a database, use Block Storage" is our recommendation.
