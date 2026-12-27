---
title: Attach storage at DigitalOcean
description: Create a DigitalOcean Volume, attach it to your Droplet, and make it larger or move it later.
---

DigitalOcean's block storage is called **Volumes Block Storage**. A Volume is a network disk for a Droplet, between 1 GiB and 16 TiB.

## Before you start

- **Same datacenter and project.** The Volume and the Droplet must be in the same datacenter, for example both in `FRA1`, and in the same project.
- A Droplet can have up to 15 Volumes. A Volume can be attached to one Droplet at a time.
- A Volume can't be renamed, so choose the name with care.

Prices are on DigitalOcean's [Volume pricing page](https://docs.digitalocean.com/products/volumes/details/pricing/).

## Create and attach a Volume

1. Open the **Volumes** page in the control panel and choose **Create a Volume**.
2. Keep the type **Standard**. **High Performance** is a private preview and only shown to accounts with access.
3. Enter the size.
4. Under **Choose Configuration**, keep **Automatically Format & Mount** and choose **Ext4** or **XFS**.
5. Select your Droplet.
6. Keep the generated name or enter your own.
7. Choose **Create Volume**.

DigitalOcean formats the Volume, mounts it at `/mnt/<volume name>` and mounts it again after a reboot. Hyphens in the name become underscores: `volume-fra1-01` is mounted at `/mnt/volume_fra1_01`. No command on the Droplet is needed.

Automatic setup needs an operating system that DigitalOcean supports for it. Droplets made from a 1-Click App don't support it.

With **Manually Format & Mount**, the Volume is attached without a filesystem, and you format and mount it yourself.

[launchroom steps: added when the Storage page exists]

## Make it larger

A Volume can grow at any time, by at least 1 GB. It can't shrink. To get a smaller one, create a new Volume and copy the data.

DigitalOcean recommends taking a snapshot and unmounting the Volume before you resize it.

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the Volume and unmount it:

   ```bash
   sudo umount /mnt/volume_fra1_01
   ```

2. On the **Volumes** page, open the **…** menu of the Volume and choose **Increase size**. Enter the new size and choose **Resize volume**.
3. Grow the filesystem. This doesn't format anything.

   For Ext4, use the Volume's ID path. `ls /dev/disk/by-id/` lists it:

   ```bash
   sudo resize2fs /dev/disk/by-id/scsi-0DO_Volume_volume-fra1-01
   ```

   For XFS, mount the Volume first, then use the mount point:

   ```bash
   sudo xfs_growfs /mnt/volume_fra1_01
   ```

4. Mount the Volume again if it isn't mounted, and check the size with `df -h`. Restart the Droplet if it still shows the old size.

If you partitioned the Volume yourself, [expand the partition](https://docs.digitalocean.com/products/volumes/how-to/expand-partitions/) before the filesystem.

## Move it to another Droplet

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the Volume. This command lists what still has files open on it:

   ```bash
   sudo lsof +f -- /mnt/volume_fra1_01
   ```

2. Unmount it:

   ```bash
   sudo umount /mnt/volume_fra1_01
   ```

3. On the **Volumes** page, open the **…** menu and choose **Detach from Droplet**. Enter the Volume's name to confirm.
4. On the old Droplet, delete the Volume's mount file (`/etc/systemd/system/mnt-volume_*.mount`, check the name first) and run `sudo systemctl daemon-reload`. If you mounted the Volume yourself, remove its line from `/etc/fstab` instead.
5. Open the **…** menu again, choose **Attach to Droplet**, select the new Droplet and choose **Attach Volume**. It must be in the same datacenter.
6. Mount it on the new Droplet. DigitalOcean only mounts a Volume automatically when it is created, so this step needs commands. **Don't format it again: formatting deletes the data.**

   ```bash
   sudo mkdir /mnt/volume_fra1_01
   ```

   Add this line to `/etc/fstab` so that the Volume is mounted after every reboot. Replace the name, and `ext4` if you chose XFS:

   ```text
   /dev/disk/by-id/scsi-0DO_Volume_volume-fra1-01 /mnt/volume_fra1_01 ext4 defaults,nofail,discard,noatime 0 2
   ```

   Check the file, then mount:

   ```bash
   findmnt --verify --verbose
   sudo mount -a
   ```

A Volume can't be attached to two Droplets at once. This also protects your data: Ext4 and XFS are made for one server at a time.

## Network storage

**Network File Storage** is DigitalOcean's managed NFS service (NFSv4.1), available in some datacenters. Several Droplets in the same region mount one share through their VPC network, up to 32 at a time by default. It suits uploads and other files that several servers share. Use a Volume for a database.

## For databases

The speed of a Standard Volume depends on the Droplet's CPU type:

| Droplet | IOPS | Throughput |
|---|---|---|
| Shared CPU | 7,500 (burst 10,000) | 300 MB/s (burst 450 MB/s) |
| Dedicated CPU | 10,000 (burst 15,000) | 450 MB/s (burst 525 MB/s) |

A burst lasts up to 60 seconds. High Performance Volumes (private preview, from 128 GiB) reach up to 60,000 IOPS and 1,200 MB/s on any Droplet.

## Snapshots and backups

You can take a snapshot of a Volume from its **…** menu with **Take Snapshot**. A snapshot holds what was on the disk at that moment, as after a power cut, and misses data that was still in memory. Droplet backups don't include Volumes.

Snapshots don't replace launchroom's backups. Keep those on, in storage outside this account when you can.

## Sources

Checked on 2026-12-26.

- https://docs.digitalocean.com/products/volumes/
- https://docs.digitalocean.com/products/volumes/getting-started/quickstart/
- https://docs.digitalocean.com/products/volumes/how-to/create/
- https://docs.digitalocean.com/products/volumes/how-to/mount-unmount/
- https://docs.digitalocean.com/products/volumes/how-to/increase-size/
- https://docs.digitalocean.com/products/volumes/how-to/delete-detach/
- https://docs.digitalocean.com/products/volumes/how-to/move-between-droplets/
- https://docs.digitalocean.com/products/volumes/how-to/partition/ (the ID path)
- https://docs.digitalocean.com/products/volumes/details/features/
- https://docs.digitalocean.com/products/volumes/details/limits/
- https://docs.digitalocean.com/products/volumes/details/availability/
- https://docs.digitalocean.com/products/snapshots/how-to/snapshot-volumes/
- https://docs.digitalocean.com/products/nfs/
- https://docs.digitalocean.com/products/nfs/details/features/
- https://docs.digitalocean.com/products/nfs/details/limits/
- https://docs.digitalocean.com/products/nfs/details/availability/

## Not confirmed

- Whether Bare Metal GPU servers can use Volumes. Their page only lists built-in NVMe drives.
- Which operating systems support automatic setup. The Volumes docs link to the image list without naming them.
- "Use a Volume for a database" is our recommendation. The Network File Storage pages read don't mention databases.
