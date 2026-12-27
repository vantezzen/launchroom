---
title: Attach storage at OVHcloud
description: Add a Block Storage volume to a Public Cloud instance or an additional disk to a VPS, format it, and make it larger later.
---

What you can add depends on the kind of server you have at OVHcloud:

| Server | Storage | Can move to another server |
|---|---|---|
| **Public Cloud instance** | Block Storage volumes, up to 25 | Yes |
| **Public Cloud Metal instance** | No volumes | |
| **VPS** | One additional disk | Not documented |
| **Dedicated server** | Extra built-in disks on some ranges | No |

Prices are on the [Public Cloud price page](https://www.ovhcloud.com/en/public-cloud/prices/). The VPS and dedicated server options show their price when you order.

## Public Cloud instance

The volume and the instance must be in the same region. A volume in the wrong region has to be deleted and created again.

### Create and attach a volume

1. In the OVHcloud Console, open **Public Cloud**, select your project and choose **Storage → Block Storage**.
2. Choose **Create volume**.
3. Select the region of your instance and the volume type. See [For databases](#for-databases).
4. Enter the name and size. Don't make it bootable.
5. Choose **Create your volume**.
6. In the list, open the **...** menu of the volume and choose **Attach to instance**. Select the instance and choose **Confirm**. This can take a few minutes.

If you choose an encrypted type (`-luks`), don't delete its key later. Without the key, the data and its snapshots are lost.

### Format and mount it

A new volume isn't formatted or mounted, and the OVHcloud Console steps don't do either for you. Connect to the instance with SSH.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty volume before step 3.**

1. Find the volume:

   ```bash
   lsblk
   ```

   The main disk is usually `vda` and the first volume `vdb`. The new one has the size you chose, no partitions below it and no mount point.

2. Check that it is empty. Replace `vdb` with your volume:

   ```bash
   lsblk -f /dev/vdb
   ```

   On an empty volume, `FSTYPE` and `MOUNTPOINTS` are blank. If a filesystem or a partition is shown, stop: the volume has data on it.

3. Create a partition. For volumes under 2 TB:

   ```bash
   sudo fdisk /dev/vdb
   ```

   Enter `n`, accept the suggested values, then enter `w` to save. For larger volumes, follow the `parted` steps in [OVHcloud's guide](https://docs.ovhcloud.com/en/guides/public-cloud/compute/create-and-configure-an-additional-disk-on-an-instance).

4. Create the filesystem:

   ```bash
   sudo mkfs.ext4 /dev/vdb1
   ```

5. Create the mount point and find the UUID of the partition:

   ```bash
   sudo mkdir /mnt/disk
   sudo blkid /dev/vdb1
   ```

6. Add this line to `/etc/fstab` with your UUID. Without it, the volume isn't mounted after a reboot.

   ```text
   UUID=<your UUID> /mnt/disk ext4 nofail 0 0
   ```

7. Mount it:

   ```bash
   sudo mount -a
   ```

[launchroom steps: added when the Storage page exists]

### Make it larger

A volume can grow. It can't shrink.

1. Take a snapshot of the volume.
2. Stop everything that uses the volume and unmount it.
3. In **Block Storage**, open the **...** menu and choose **Resize capacity**. Enter the new size and choose **Confirm**.
4. Extend the partition and the filesystem. OVHcloud's way deletes the partition entry and creates it again with the same start sector. **A different start sector can destroy the data**, so follow [OVHcloud's guide](https://docs.ovhcloud.com/en/guides/public-cloud/compute/increase-the-size-of-an-additional-disk) step by step.
5. Detach and attach the volume again. The speed limits only follow the new size after that.

### Move it to another instance

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the volume.
2. Unmount it and remove its line from `/etc/fstab`:

   ```bash
   sudo umount /mnt/disk
   ```

3. In **Block Storage**, open the **...** menu, choose **Detach an instance** and **Confirm**.
4. Attach the volume to the other instance, which must be in the same region.
5. On the other instance, repeat the mounting steps 5 to 7. **Don't create a partition or filesystem again: that deletes the data.**

In regions with three availability zones, the type **Classic Multi-Attach** can be attached to up to 16 instances. OVHcloud warns that ext4 and XFS aren't made for this. Never mount them on two servers at once, because it can destroy your data. If you use this type with launchroom, attach it to one instance.

### For databases

| Type | Speed | For |
|---|---|---|
| **High Speed Gen2** | 30 IOPS per GB, up to 20,000. At least 3,000 IOPS from 10 to 100 GB. Up to 512 MB/s | Large and busy databases |
| **Classic** | 500 IOPS, 64 MB/s | Small databases and files |
| **Classic Multi-Attach** (three-zone regions) | 500 IOPS, 64 MB/s | Data that has to survive the loss of a zone |

Not every type exists in every region. Encrypted volumes are about 10% slower.

### Snapshots and backups

- A **volume snapshot** can be taken while the volume is attached. It is stored in the same storage cluster as the volume, so an outage there can affect both.
- A **volume backup** is stored in Object Storage. The volume must be detached while it is created.

Neither replaces launchroom's backups. Keep those on, in storage outside OVHcloud when you can.

## VPS

A VPS can have one additional disk. It is an option of this VPS that you order, and it isn't available in Local Zones.

1. In the OVHcloud Console, open **Bare Metal Cloud → VPS**, select your VPS and open the **Additional disk** tab.
2. Choose **Add a disk**, select the size and choose **Order**. You get an email when the disk is installed.
3. Format and mount it as described [above](#format-and-mount-it), including the check that it is empty. On a VPS the disk is usually `sdb` and its partition `sdb1`.

[launchroom steps: added when the Storage page exists]

To make it larger, back up the data, open the **⋮** menu in the **Additional disk** tab and choose **Increase the disk size**. Then extend the partition with [OVHcloud's VPS guide](https://docs.ovhcloud.com/en/guides/bare-metal-cloud/virtual-private-servers/increase-additional-disk).

The automated backups of a VPS don't include the additional disk. Keep launchroom's backups on.

## Dedicated server

OVHcloud documents Block Storage volumes only for Public Cloud instances. On the ranges Advance (delivered since May 2025), High Grade and Scale you can order extra disks: open the server, and under **Hardware** choose **Increase storage**. OVHcloud installs them by appointment, at least 10 days later. Then follow the [general guide](general.md).

## Network storage

- **File Storage** gives Public Cloud instances an NFS share in a private network. It can grow but not shrink.
- **HA-NAS** (3 to 144 TB) works with Public Cloud instances, VPS and dedicated servers, over NFS or CIFS.

Both suit uploads and other files that several servers share. For a database, use a volume or a built-in disk.

## Sources

Checked on 2026-12-26.

- https://docs.ovhcloud.com/en/guides/public-cloud/compute/create-and-configure-an-additional-disk-on-an-instance
- https://docs.ovhcloud.com/en/guides/public-cloud/compute/increase-the-size-of-an-additional-disk
- https://docs.ovhcloud.com/en/guides/public-cloud/cross-functional/faq-pci
- https://docs.ovhcloud.com/en/guides/storage-and-backup/block-storage/block-storage-the-right-storage-class
- https://docs.ovhcloud.com/en/guides/public-cloud/compute/storage-classic-multi-attach-3az
- https://docs.ovhcloud.com/en/guides/public-cloud/compute/storage-classic-multi-attach-ocfs2
- https://docs.ovhcloud.com/en/guides/public-cloud/compute/storage-create-volume-snapshot
- https://docs.ovhcloud.com/en/guides/public-cloud/compute/volume-backup
- https://docs.ovhcloud.com/en/guides/bare-metal-cloud/virtual-private-servers/config-additional-disk
- https://docs.ovhcloud.com/en/guides/bare-metal-cloud/virtual-private-servers/increase-additional-disk
- https://docs.ovhcloud.com/en/guides/bare-metal-cloud/virtual-private-servers/using-automated-backups-on-a-vps
- https://docs.ovhcloud.com/en/guides/bare-metal-cloud/dedicated-servers/hardware-upgrade-hg-scale
- https://docs.ovhcloud.com/en/guides/storage-and-backup/file-storage/file-storage-service/getting-started
- https://docs.ovhcloud.com/en/guides/storage-and-backup/file-storage/ha-nas/nas-faq
- https://docs.ovhcloud.com/en/guides/storage-and-backup/file-storage/ha-nas/nas-nfs
- https://manpages.ubuntu.com/manpages/noble/en/man8/lsblk.8.html (the check for an empty disk)

## Not confirmed

- **Whether a volume must be detached before it is resized.** The Public Cloud FAQ says yes. The resize guide only asks for it on Windows, and asks to detach and attach afterwards. Check this on a real instance before publishing.
- Whether the additional disk of a VPS can be moved to another VPS. The guide doesn't mention it.
- The sizes available for a VPS disk, whether a VPS disk can shrink, and whether manual VPS snapshots include it.
- Whether dedicated servers can't use Block Storage at all. No page rules it out; the guides only cover instances.
- The multi-attach type has two names in the docs: "Regional Classic Volume" in the comparison and "Classic Multi-Attach" (`classic-multiattach`, or "Classic 3AZ" in the Console) in the guides. We read them as the same type.
- "For a database, use a volume or a built-in disk" is our recommendation. The HA-NAS FAQ mentions databases among possible uses.
