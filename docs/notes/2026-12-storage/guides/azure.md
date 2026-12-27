---
title: Attach storage at Azure
description: Create an Azure managed disk, attach it to your VM as a data disk, format it, and make it larger or move it later.
---

Azure's block storage is called **managed disks**. A disk that you add to a VM for your data is a **data disk**.

## Before you start

- **Same region.** The disk and the VM must be in the same region.
- **Same availability zone.** If the disk was created in an availability zone, it only attaches to VMs in that zone. Zone-redundant disks (ZRS) can be used from any zone of the region.
- **VM size.** The size of the VM decides how many data disks it can have and which types. Premium SSD needs a VM size that supports it.
- **Don't use the temporary disk.** Most VMs have a second disk that is already there, often mounted at `/mnt`. Its data can be lost when the VM is stopped or moved. Use a data disk, and don't mount it at `/mnt`.

Prices are on the [managed disks pricing page](https://azure.microsoft.com/pricing/details/managed-disks/).

## Create and attach a disk

1. In the [Azure portal](https://portal.azure.com), open **Virtual machines** and select your VM.
2. Under **Settings**, choose **Disks**.
3. Under **Data disks**, choose **Create and attach a new disk**.
4. Enter a name, and set the **Storage type** and **Size (GiB)**. See [For databases](#for-databases).
5. Note the **LUN**, the number of the disk on this VM. You need it to find the disk on the server.
6. Choose **Save**.

## Format and mount it

A new disk has no partition and no filesystem, and it isn't mounted. The portal can't do this for you. Connect to the VM with SSH.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty disk before step 3.**

1. Find the disk by its LUN. VMs connect disks through SCSI or NVMe, depending on their size.

   On a VM with SCSI disks:

   ```bash
   sudo ls -l /dev/disk/azure/scsi1/
   ```

   ```text
   lun0 -> ../../../sdc
   ```

   On a VM with NVMe disks:

   ```bash
   sudo azure-nvme-id
   ```

   ```text
   /dev/nvme0n1: type=os
   /dev/nvme0n2: type=data, lun=0
   ```

   `azure-nvme-id` is part of Azure's images for Ubuntu 22.04 and later and Debian 13. Never pick a disk with `type=os` or `type=local`.

2. Check that it is empty. Replace `sdc` with your disk:

   ```bash
   lsblk -f /dev/sdc
   ```

   On an empty disk, `FSTYPE` and `MOUNTPOINTS` are blank and there are no partitions below it. If a filesystem is shown, stop: the disk has data on it.

3. Create a partition and the filesystem:

   ```bash
   sudo parted /dev/sdc --script mklabel gpt mkpart xfspart xfs 0% 100%
   sudo partprobe /dev/sdc
   sudo mkfs.xfs /dev/sdc1
   ```

   On NVMe, the partition of `/dev/nvme0n2` is `/dev/nvme0n2p1`.

4. Create the mount point and find the UUID of the partition:

   ```bash
   sudo mkdir /datadrive
   sudo blkid /dev/sdc1
   ```

5. Back up `/etc/fstab`, because a mistake in it can stop the VM from booting:

   ```bash
   sudo cp /etc/fstab /etc/fstab.backup
   ```

6. Add this line to `/etc/fstab` with your UUID. Without it, the disk isn't mounted after a reboot. Use the UUID because device names can change after a restart.

   ```text
   UUID=33333333-3b3b-3c3c-3d3d-3e3e3e3e3e3e   /datadrive   xfs   defaults,nofail   1   2
   ```

7. Mount it:

   ```bash
   sudo mount -a
   ```

[launchroom steps: added when the Storage page exists]

## Make it larger

A data disk can grow. It can't shrink. To get a smaller one, create a new disk and copy the data.

Most data disks can grow while the VM runs. One case needs more: to take a Standard HDD, Standard SSD or Premium SSD from 4 TiB or less to more than 4 TiB, deallocate the VM and detach the disk first.

1. Back up the data. Azure recommends this before every change of size.
2. Increase the size of the disk in the Azure portal.
3. Let the running server see the new size, or restart the VM. For a SCSI disk:

   ```bash
   echo 1 | sudo tee /sys/class/block/sdc/device/rescan
   ```

4. Grow the partition, then the filesystem. This doesn't format anything. Note the space before the partition number:

   ```bash
   sudo growpart /dev/sdc 1
   sudo xfs_growfs /datadrive
   ```

   For ext4, use `sudo resize2fs /dev/sdc1` instead of `xfs_growfs`.

## Move it to another VM

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the disk.
2. Remove its line from `/etc/fstab`, then unmount it:

   ```bash
   sudo umount /datadrive
   ```

3. In the portal, open the VM's **Disks**, choose the detach button at the end of the disk's row, then **Save**. The disk is kept, and you keep paying for it until you delete it.
4. Open **Disks** on the other VM, choose **Attach existing disks**, select the disk and choose **Save**.
5. On the other VM, find the disk again and repeat the mounting steps 4 to 7. **Don't format it again: formatting deletes the data.**

Premium SSD, Premium SSD v2, Standard SSD and Ultra Disk can be attached to several VMs as **shared disks**. That needs a cluster manager and a cluster filesystem. Never mount ext4 or XFS on two servers at once, because it can destroy your data. Leave sharing off for launchroom.

## Network storage

**Azure Files** has NFS file shares (NFSv4.1) that many VMs can use together through your virtual network. They require encrypted connections by default, set up with Azure's own mount helper (AZNFS). They suit uploads and other files that several servers share. For a database, use a managed disk.

## For databases

| Type | For | Maximum |
|---|---|---|
| **Premium SSD v2** | Databases that need low latency. Starts at 3,000 IOPS and 125 MB/s at any size | 80,000 IOPS, 2,000 MB/s |
| **Premium SSD** | Production workloads. Speed grows with the size: 128 GiB has 500 IOPS, 1 TiB has 5,000, plus bursts | 20,000 IOPS, 900 MB/s |
| **Ultra Disk** | The most demanding databases | 400,000 IOPS, 10,000 MB/s |
| **Standard SSD** | Light use and test systems. Most sizes have up to 500 IOPS | 6,000 IOPS, 750 MB/s |
| **Standard HDD** | Backups and rarely used files. Azure advises against it for transactional databases | 2,000 IOPS, 500 MB/s (more with performance plus) |

Premium SSD v2 and Ultra Disk aren't available in every region, and in most regions with zones Premium SSD v2 needs a VM that was created in a zone. The VM size has its own limits, which can be lower than the disk's.

## Snapshots and backups

A **snapshot** is a read-only copy of a managed disk that stays when the disk is deleted. It holds what was on the disk at that moment, as after a power cut.

Snapshots don't replace launchroom's backups. Keep those on, in storage outside this subscription when you can.

## Sources

Checked on 2026-12-26.

- https://learn.microsoft.com/en-us/azure/virtual-machines/managed-disks-overview
- https://learn.microsoft.com/en-us/azure/virtual-machines/linux/attach-disk-portal
- https://learn.microsoft.com/en-us/azure/virtual-machines/linux/expand-disks
- https://learn.microsoft.com/en-us/azure/virtual-machines/linux/detach-disk
- https://learn.microsoft.com/en-us/azure/virtual-machines/disks-types
- https://learn.microsoft.com/en-us/azure/virtual-machines/disks-shared
- https://learn.microsoft.com/en-us/azure/virtual-machines/faq-for-disks
- https://learn.microsoft.com/en-us/azure/virtual-machines/snapshot-copy-managed-disk
- https://learn.microsoft.com/en-us/azure/virtual-machines/nvme-linux
- https://learn.microsoft.com/en-us/azure/virtual-machines/linux/azure-virtual-machine-utilities
- https://learn.microsoft.com/en-us/azure/reliability/reliability-storage-disk
- https://learn.microsoft.com/en-us/azure/storage/files/files-nfs-protocol
- https://learn.microsoft.com/en-us/troubleshoot/azure/virtual-machines/linux/troubleshoot-device-names-problems
- https://manpages.ubuntu.com/manpages/noble/en/man8/lsblk.8.html (the check for an empty disk)

## Not confirmed

- Whether Azure Large Instances (BareMetal) can use managed disks. The pages opened don't say.
- The portal labels for changing the size of a disk. The Linux article only shows the command line.
- How an NVMe VM detects a larger disk without a restart. The article shows the rescan for SCSI and asks for one on NVMe without giving the command.
- How many data disks each VM size takes. It is listed per size.
- "For a database, use a managed disk" is our recommendation. The NFS page doesn't list live databases among its uses, and doesn't exclude them.
