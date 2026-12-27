---
title: Attach storage at Google Cloud
description: Create a Hyperdisk or Persistent Disk, attach it to your VM, format it, and make it larger or move it later.
---

Compute Engine has two kinds of block storage, **Hyperdisk** and **Persistent Disk**. Both are network disks for a VM. The machine series of your VM decides which one you can use.

## Before you start

- **Same zone.** The disk and the VM must be in the same zone, for example both in `europe-west3-a`. The same region isn't enough.
- **Machine series.** Newer series such as C4 and N4 only take Hyperdisk. E2 and most N1, N2 and N2D VMs use Persistent Disk. Check the tables for [Hyperdisk](https://docs.cloud.google.com/compute/docs/disks/hyperdisks) and [Persistent Disk](https://docs.cloud.google.com/compute/docs/disks/persistent-disks).
- Bare metal instances of Compute Engine support Hyperdisk. The separate product **Bare Metal Solution** has its own storage, so this guide doesn't apply to it.
- Most VMs can have up to 128 Persistent Disks including the boot disk. Shared-core VMs can have 16.

Prices are on the [disk pricing page](https://cloud.google.com/compute/disks-image-pricing).

## Create and attach a disk

1. In the Google Cloud console, open **VM instances** and choose your VM.
2. Choose **Edit**.
3. Under **Storage → Additional disks**, choose **Add new disk**.
4. Enter a name, for example `launchroom-data`.
5. Set **Disk source type** to **Blank disk**.
6. Choose the disk type and size. See [For databases](#for-databases).
7. Open **Show advanced configurations** and set the **Deletion rule** to **Keep disk**, so the disk stays when the VM is deleted.
8. Choose **Done**, then **Save**.

The VM can keep running.

## Format and mount it

A blank disk has no filesystem and isn't mounted, and the console steps don't do either for you. Connect to the VM with SSH.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty disk before step 3.**

1. Find the disk by its name. The arrow shows the device, here `sdb`:

   ```bash
   ls -l /dev/disk/by-id/google-*
   ```

   ```text
   google-launchroom-data -> ../../sdb
   ```

2. Check that it is empty. Replace `sdb` with your device:

   ```bash
   lsblk -f /dev/sdb
   ```

   On an empty disk, `FSTYPE` and `MOUNTPOINTS` are blank and there are no partitions below it. If a filesystem is shown, stop: the disk has data on it.

3. Create the filesystem on the whole disk, without a partition:

   ```bash
   sudo mkfs.ext4 -m 0 -E lazy_itable_init=0,lazy_journal_init=0,discard /dev/sdb
   ```

4. Create the mount point and find the filesystem's UUID:

   ```bash
   sudo mkdir -p /mnt/disks/data
   sudo blkid /dev/sdb
   ```

5. Back up `/etc/fstab`:

   ```bash
   sudo cp /etc/fstab /etc/fstab.backup
   ```

6. Add this line to `/etc/fstab` with your UUID. Without it, the disk isn't mounted after a reboot. Use the UUID because device names can change.

   ```text
   UUID=<your UUID> /mnt/disks/data ext4 discard,nofail 0 2
   ```

7. Mount it:

   ```bash
   sudo mount -a
   ```

[launchroom steps: added when the Storage page exists]

## Make it larger

A disk can grow while the VM runs. It can't shrink. To get a smaller one, create a new disk and copy the data.

1. Open **Disks** in the console, choose the disk, then **Edit**.
2. Enter the new size and choose **Save**.
3. Grow the filesystem. This doesn't format anything. For ext4, use the device:

   ```bash
   sudo resize2fs /dev/sdb
   ```

   For XFS, use the mount point:

   ```bash
   sudo xfs_growfs /mnt/disks/data
   ```

Hyperdisk limits how often the size can change: twice in 4 hours for Hyperdisk Balanced, once in 4 or 6 hours for the others.

## Move it to another VM

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the disk.
2. Unmount it:

   ```bash
   sudo umount /mnt/disks/data
   ```

3. Remove its line from `/etc/fstab`. If it stays, the VM may fail to boot later, even with `nofail`.
4. Open the VM in the console, choose **Edit**, then **Remove disk** next to the disk under **Additional disks**, and **Save**.
5. Open the other VM and choose **Edit → Attach existing disk**. Select the disk, keep **Read/write**, and choose **Done** and **Save**. The disk is only listed when the VM is in the same zone.
6. On the other VM, repeat the mounting steps 4 to 7. **Don't format it again: formatting deletes the data.**

Some types can be attached to several VMs: Hyperdisk Balanced to 8 and Hyperdisk Extreme to 16 in multi-writer mode, others read-only. Google warns that ext4 and XFS aren't made for this. Never mount them on two servers at once, because it can destroy your data.

## Network storage

**Filestore** is Google Cloud's managed NFS service (NFSv3, and NFSv4.1 in some tiers), from 100 GiB. VMs in the same VPC network can use one share together. It suits uploads and other files that several servers share. For a database, use a disk.

## For databases

| Type | For |
|---|---|
| **Hyperdisk Balanced** | Most workloads, including Postgres and MySQL. IOPS and throughput are set separately from the size |
| **Hyperdisk Extreme** | The most demanding databases, on large VMs |
| **SSD Persistent Disk** (`pd-ssd`) | High-performance databases on series without Hyperdisk |
| **Balanced Persistent Disk** (`pd-balanced`) | General use and smaller databases, at a lower cost |
| **Standard Persistent Disk** (`pd-standard`), **Hyperdisk Throughput** | Large files read in sequence. Not for databases |

A Persistent Disk gets faster with its size. A small one can be too slow for a busy database.

## Snapshots and backups

**Standard snapshots** are incremental, stored apart from the disk, and stay when the disk is deleted. They can run on a schedule. **Instant snapshots** stay in the disk's own zone or region and are deleted with it.

Snapshots don't replace launchroom's backups. Keep those on, in storage outside this project when you can.

## Sources

Checked on 2026-12-26.

- https://docs.cloud.google.com/compute/docs/disks
- https://docs.cloud.google.com/compute/docs/disks/add-persistent-disk
- https://docs.cloud.google.com/compute/docs/disks/add-hyperdisk
- https://docs.cloud.google.com/compute/docs/disks/attach-disks
- https://docs.cloud.google.com/compute/docs/disks/format-mount-disk-linux
- https://docs.cloud.google.com/compute/docs/disks/disk-symlinks
- https://docs.cloud.google.com/compute/docs/disks/resize-persistent-disk
- https://docs.cloud.google.com/compute/docs/disks/modify-hyperdisks
- https://docs.cloud.google.com/compute/docs/disks/detach-reattach-boot-disk
- https://docs.cloud.google.com/compute/docs/disks/sharing-disks-between-vms
- https://docs.cloud.google.com/compute/docs/disks/hyperdisks
- https://docs.cloud.google.com/compute/docs/disks/persistent-disks
- https://docs.cloud.google.com/compute/docs/disks/snapshots
- https://docs.cloud.google.com/compute/docs/instances/bare-metal-instances
- https://docs.cloud.google.com/bare-metal/docs/bms-planning
- https://docs.cloud.google.com/filestore/docs/overview
- https://docs.cloud.google.com/filestore/docs/service-tiers
- https://manpages.ubuntu.com/manpages/noble/en/man8/lsblk.8.html (the check for an empty disk)

## Not confirmed

- How many Hyperdisks a VM can have. It depends on the machine type, and the pages read don't list the numbers.
- Whether bare metal instances accept Persistent Disk. Their page only lists Hyperdisk.
- How consistent a standard snapshot of a running database is. The docs only say that it depends on how well the application recovers.
- "For a database, use a disk" and the "not for databases" note on `pd-standard` and Hyperdisk Throughput are our reading of the use cases Google lists.
