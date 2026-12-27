---
title: Attach storage to any other server
description: Add a disk from another cloud provider, a second drive in a dedicated server, or a USB disk at home.
---

This guide covers every server without its own guide: other cloud providers, dedicated servers, and servers at home with a second or USB disk. The commands are for a current Ubuntu or Debian.

## Get the disk

### Another cloud provider

Look for "volumes", "block storage" or "additional disks" in the provider's documentation, and check before you order:

- Can your server use it? Volumes are often limited to virtual servers.
- Must the disk and the server be in the same location or zone?
- Does the provider format and mount the disk for you? If so, choose that option and skip [Format and mount it](#format-and-mount-it).
- Can it grow later, and can it move to another server?
- Do the provider's own backups include it? Several leave attached disks out.

### Dedicated server

Order an additional drive from your provider, or use a drive that is already installed and unused. A second drive may be part of a RAID and only look unused. `lsblk` shows this: a drive in a RAID has `raid` entries below it. Leave such drives alone.

### Server at home

Connect an internal drive while the server is off. A USB disk can be connected at any time.

- Use a disk that stays connected. A service can't run without its storage.
- Give a USB disk a reliable power supply.
- Many consumer drives keep written data in a cache that is lost in a power cut. For a database, use an SSD with power-loss protection, or put the server on a battery backup (UPS).

A disk that was used before, for example on Windows, has a filesystem on it. Copy what you need to another place first, because formatting deletes it.

## Format and mount it

If the disk already has a Linux filesystem such as ext4 or XFS and is mounted, there is nothing to do here.

[launchroom steps: added when the Storage page exists]

**Formatting deletes everything on a disk. Confirm that you have the new, empty disk before step 3.**

1. List the disks before and after you connect the new one, and compare. The one that was added is yours:

   ```bash
   lsblk -o NAME,SIZE,MODEL,SERIAL,FSTYPE,MOUNTPOINTS
   ```

   Check the size, model and serial number. The disk with `/` or `/boot` below it is your system disk. Never format that one.

2. Check that it is empty. Replace `sdX` with your disk:

   ```bash
   sudo wipefs /dev/sdX
   ```

   Without options, this command only lists what it finds and changes nothing. An empty disk gives no output. If it lists a filesystem or partition table, the disk was used before: continue only when you are sure that you don't need its data.

3. Create the filesystem:

   ```bash
   sudo mkfs.ext4 /dev/sdX
   ```

   If the command warns that the disk contains something or is in use, stop and check again.

4. Create the mount point and find the filesystem's UUID:

   ```bash
   sudo mkdir -p /mnt/data
   sudo blkid /dev/sdX
   ```

5. Back up `/etc/fstab`, because a mistake in it can stop the server from booting:

   ```bash
   sudo cp /etc/fstab /etc/fstab.backup
   ```

6. Add this line to `/etc/fstab` with your UUID, so that the disk is mounted after every reboot:

   ```text
   UUID=<your UUID> /mnt/data ext4 defaults,nofail 0 2
   ```

   Use the UUID and not a name such as `sdb`, because names can change when disks are added or removed. `nofail` lets the server start when the disk is missing.

7. Check the file and mount the disk:

   ```bash
   sudo findmnt --verify
   sudo systemctl daemon-reload
   sudo mount -a
   findmnt /mnt/data
   ```

   The last command shows the disk when it is mounted.

[launchroom steps: added when the Storage page exists]

A desktop system may mount USB disks by itself, for example below `/media`. Don't rely on that for a server: use the `/etc/fstab` entry.

## Make it larger

- **Cloud disk:** increase the size at your provider, then grow the filesystem. For ext4 on the whole disk, run `sudo resize2fs /dev/sdX`. For XFS, run `sudo xfs_growfs /mnt/data`. If the disk has a partition, extend that first. Take a backup before you start. Most providers can't make a disk smaller.
- **Physical disk:** add a larger disk and move the data to it.

## Move it to another server

[launchroom steps: added when the Storage page exists]

1. Stop everything that uses the disk.
2. Unmount it:

   ```bash
   sudo umount /mnt/data
   ```

   If the command says that the disk is busy, something still uses it. Find and stop that first. Don't use `umount -l`, which hides the problem.

3. Remove its line from `/etc/fstab`.
4. Detach the disk at your provider, or unplug it.
5. Connect it to the other server and repeat the mounting steps 4 to 7. **Don't format it again: formatting deletes the data.**

Some providers can attach one disk to several servers. ext4 and XFS are made for one server at a time. Never mount them on two servers at once, because it can destroy your data.

## Network storage

A NAS or another server can share a folder over NFS, and several servers can use it together. It suits uploads, media and other files. The share is only as fast and as available as your network and the NAS.

Avoid it for databases. If you do put PostgreSQL on NFS, its documentation requires the mount option `hard` and strongly recommends the export option `sync` on the NFS server. Without `sync`, a crash of the NFS server can damage the database.

## For databases

- Databases read and write many small blocks. Compare the IOPS of an offer, not only the MB/s.
- Prefer NVMe or SSD. Hard disks suit files and backups.
- Cloud disks often have several tiers. Some get faster with their size, so a small disk can be slow.

## Snapshots and backups

Provider snapshots usually stay with the same provider, and a snapshot of a running database can miss data that was still in memory. A RAID protects against a broken drive, not against deleted data. Neither replaces launchroom's backups. Keep those on, and store them somewhere other than this disk.

## Sources

Checked on 2026-12-26.

- https://manpages.ubuntu.com/manpages/noble/en/man8/lsblk.8.html
- https://manpages.ubuntu.com/manpages/noble/en/man8/wipefs.8.html
- https://manpages.ubuntu.com/manpages/noble/en/man8/mke2fs.8.html
- https://manpages.ubuntu.com/manpages/noble/en/man5/fstab.5.html
- https://manpages.ubuntu.com/manpages/noble/en/man5/systemd.mount.5.html
- https://manpages.ubuntu.com/manpages/noble/en/man8/umount.8.html
- https://manpages.ubuntu.com/manpages/noble/en/man8/resize2fs.8.html
- https://manpages.ubuntu.com/manpages/noble/en/man8/xfs_growfs.8.html
- https://ubuntu.com/server/docs/how-to/networking/install-nfs/
- https://www.raspberrypi.com/documentation/computers/configuration.html (external storage)
- https://www.postgresql.org/docs/current/creating-cluster.html (NFS)
- https://www.postgresql.org/docs/current/wal-reliability.html (drive caches)
- The statements about cloud providers in general summarise the seven provider guides next to this file.

## Not confirmed

- What `mkfs.ext4` does by default when a disk already has a filesystem. The manual only describes the refusal for disks that are in use, so step 2 is the check to rely on.
- The advice on power supplies, power-loss protection, UPS, RAID and drive types is general practice. PostgreSQL's page confirms the risk of drive caches, not each piece of hardware advice.
- That `lsblk` marks RAID members with `raid` entries. The manual page doesn't show an example.
