---
title: Attach storage at AWS
description: Create an Amazon EBS volume, attach it to your EC2 instance, format it, and make it larger or move it later.
---

The block storage of AWS is called **Amazon Elastic Block Store (EBS)**. An EBS volume is a network disk for an EC2 instance. If your server runs on Lightsail, see [Lightsail](#lightsail).

## Before you start

- **Same Availability Zone.** The volume and the instance must be in the same zone, for example both in `eu-central-1a`. The same region isn't enough. The instance's details in the EC2 console show its zone.
- Bare metal EC2 instances run on the same Nitro System as current virtual ones and see storage volumes as NVMe disks.
- How many volumes fit depends on the instance type. Many Nitro types allow 28 attachments, shared by volumes, network interfaces and built-in NVMe disks.

Prices are on the [EBS pricing page](https://aws.amazon.com/ebs/pricing/).

## Create and attach a volume

1. Open the [EC2 console](https://console.aws.amazon.com/ec2/) and choose **Volumes**, then **Create volume**.
2. Choose the **Volume type**. The console suggests `gp3`. See [For databases](#for-databases).
3. Enter the size in GiB.
4. For **Availability Zone**, choose the zone of your instance.
5. Keep **Snapshot ID** at **Don't create volume from a snapshot**.
6. Choose **Create volume** and wait until its state is `available`.
7. Select the volume and choose **Actions → Attach volume**.
8. Select your instance, choose a name under **Recommended for data volumes**, and choose **Attach volume**.

A volume attached this way is kept when you terminate the instance. You keep paying for it until you delete it.

## Format and mount it

A new volume is empty: it has no filesystem and isn't mounted, and the EC2 console can't do either for you. Connect to the instance with SSH.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty volume before step 3.**

1. Find the volume:

   ```bash
   lsblk -o +SERIAL
   ```

   The name can differ from the one you chose in the console. Current instances show volumes as `nvme1n1`, `nvme2n1` and so on, older ones as `xvdf`. On NVMe instances, `SERIAL` is the volume ID from the EC2 console. The new disk has the size you chose, no partitions below it and no mount point.

2. Check that it is empty. Replace `nvme1n1` with your disk:

   ```bash
   sudo file -s /dev/nvme1n1
   ```

   An empty volume shows only `data`. If the output names a filesystem, stop: the disk has data on it.

3. Create the filesystem:

   ```bash
   sudo mkfs -t xfs /dev/nvme1n1
   ```

4. Create the mount point and find the filesystem's UUID:

   ```bash
   sudo mkdir /data
   sudo blkid /dev/nvme1n1
   ```

5. Back up `/etc/fstab`, because a mistake in it can stop the instance from booting:

   ```bash
   sudo cp /etc/fstab /etc/fstab.orig
   ```

6. Add this line to `/etc/fstab` with your UUID. Without it, the volume isn't mounted after a reboot. Use the UUID because device names can change when the instance starts.

   ```text
   UUID=aebf131c-6957-451e-8d34-ec978d9581ae  /data  xfs  defaults,nofail  0  2
   ```

7. Mount it. If the command shows an error, correct the file before you restart the instance.

   ```bash
   sudo mount -a
   ```

[launchroom steps: added when the Storage page exists]

## Make it larger

A volume can grow while it is in use. It can't shrink. To get a smaller one, create a new volume and copy the data.

1. Take a snapshot of the volume first.
2. In **Volumes**, select the volume and choose **Actions → Modify volume**. Enter the new size and choose **Modify**.
3. Wait until the modification state is `optimizing` or `completed`.
4. Grow the filesystem. This doesn't format anything. For XFS, use the mount point:

   ```bash
   sudo xfs_growfs -d /data
   ```

   For ext4, use the disk:

   ```bash
   sudo resize2fs /dev/nvme1n1
   ```

If the volume has a partition, [extend it first](https://docs.aws.amazon.com/ebs/latest/userguide/recognize-expanded-volume-linux.html). You can modify a volume up to four times in 24 hours, and each change must be completed before the next.

## Move it to another instance

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the volume.
2. Unmount it and remove its line from `/etc/fstab`:

   ```bash
   sudo umount /data
   ```

3. In **Volumes**, select the volume and choose **Actions → Detach volume**, then **Detach**. Avoid **Force detach**: it can damage the filesystem.
4. Attach it to the other instance, which must be in the same Availability Zone. To reach another zone, take a snapshot and create a new volume from it there.
5. On the other instance, repeat the mounting steps 4 to 7. **Don't format it again: formatting deletes the data.**

The volume types `io1`, `io2` and `io2a` can be attached to up to 16 Nitro instances with **Multi-Attach**. XFS and ext4 aren't made for that: never mount them on two servers at once, because it can destroy your data. Leave Multi-Attach off for launchroom.

## Network storage

**Amazon EFS** is AWS's managed NFS service (NFSv4.0 and 4.1). It grows and shrinks with your files, and instances in several Availability Zones can use it together. It suits uploads and other files that several servers share. For a database, use an EBS volume.

## For databases

| Type | For | Maximum |
|---|---|---|
| `gp3` (General Purpose SSD) | Most workloads. Includes 3,000 IOPS and 125 MiB/s at any size; more can be added | 80,000 IOPS, 2,000 MiB/s |
| `gp3a` (General Purpose Adaptive SSD) | Medium-sized databases. You pay for the space in use. IOPS and throughput are billed separately | 80,000 IOPS, 2,000 MiB/s |
| `io2`, `io2a` (Provisioned IOPS SSD) | Databases that need latency below a millisecond | 256,000 IOPS, 4,000 MiB/s |
| `st1`, `sc1` (HDD) | Large files read in sequence. Too few IOPS for a database | 500 or 250 IOPS |

The instance type has its own limits, which can be lower than the volume's.

## Snapshots and backups

**EBS snapshots** are incremental copies stored in the same region, across its Availability Zones. AWS doesn't create them unless you set up a schedule. A snapshot misses data that the application or the system still held in memory.

Snapshots don't replace launchroom's backups. Keep those on, in storage outside this account when you can.

## Lightsail

Lightsail has its own **block storage disks**, separate from EBS in the EC2 console.

- Create one under **Storage → Create disk**, in the region and Availability Zone of your instance. Then select the instance and choose **Attach**.
- A disk can have 8 GB to 16 TB. An instance can have up to 15 disks, and a disk belongs to one instance at a time.
- It arrives unformatted. The formatting and mounting steps above apply.
- A disk can't grow in place. Take a snapshot and create a larger disk from it.

## Sources

Checked on 2026-12-26.

- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-creating-volume.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-attaching-volume.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-using-volumes.html
- https://docs.aws.amazon.com/ebs/latest/userguide/identify-nvme-ebs-device.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-modify-volume.html
- https://docs.aws.amazon.com/ebs/latest/userguide/requesting-ebs-volume-modifications.html
- https://docs.aws.amazon.com/ebs/latest/userguide/recognize-expanded-volume-linux.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-detaching-volume.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-volumes-multi.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-volume-types.html
- https://docs.aws.amazon.com/ebs/latest/userguide/general-purpose.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-snapshots.html
- https://docs.aws.amazon.com/ebs/latest/userguide/ebs-creating-snapshot.html
- https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/volume_limits.html
- https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/preserving-volumes-on-termination.html
- https://docs.aws.amazon.com/ec2/latest/instancetypes/ec2-nitro-instances.html
- https://docs.aws.amazon.com/efs/latest/ug/whatisefs.html
- https://docs.aws.amazon.com/lightsail/latest/userguide/create-and-attach-additional-block-storage-disks-linux-unix.html
- https://docs.aws.amazon.com/lightsail/latest/userguide/elastic-block-storage-and-ssd-disks-in-amazon-lightsail.html
- https://docs.aws.amazon.com/lightsail/latest/userguide/amazon-lightsail-faq-block-storage.html

## Not confirmed

- Whether every bare metal instance type accepts EBS volumes. The Nitro page describes storage volumes for the whole system; the limits per type weren't checked one by one.
- How to detach a Lightsail disk in the console. The page tried returned an error.
- "For a database, use an EBS volume" is our recommendation. The EFS pages read don't advise for or against databases.
