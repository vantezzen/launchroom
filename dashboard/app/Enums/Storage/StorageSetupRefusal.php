<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Why a storage wasn't set up (TaskCompletion.storageSetup.refusal, D170).
 */
enum StorageSetupRefusal: string
{
    case Missing = 'missing';
    /** Another disk than the one the user picked. */
    case Changed = 'changed';
    case NotBlank = 'not_blank';
    /** Mounted, partitioned, swap, or part of RAID, LVM or similar. */
    case InUse = 'in_use';
    case ReadOnly = 'read_only';
    /** A cloud's temporary disk. */
    case Temporary = 'temporary';
    /** The filesystem also holds a system folder. */
    case System = 'system';
    case Filesystem = 'filesystem';
    case MarkerExists = 'marker_exists';
    case MarkerMismatch = 'marker_mismatch';
    /** A launchroom folder with files but without a marker. */
    case FolderExists = 'folder_exists';
    /** An earlier format of this disk didn't finish. */
    case Interrupted = 'interrupted';
    /** Nothing that speaks NFS answers there, whatever the reason. */
    case Unreachable = 'unreachable';
    /** The NFS server refuses this server. */
    case Denied = 'denied';
    /** No NFS 4.1 or 4.2. */
    case Version = 'version';
    /** The address leads to this server or a reserved network. */
    case Address = 'address';
    /** A public address nobody confirmed. */
    case Public = 'public';
    case NotWritable = 'not_writable';
    /** File owners can't be set (root_squash). */
    case Owner = 'owner';
    /** A write wasn't confirmed or read back differently. */
    case Sync = 'sync';
    /** Another launchroom set the disk up. */
    case OtherInstallation = 'other_installation';
    /** A newer launchroom wrote the marker. */
    case MarkerVersion = 'marker_version';
    /** Two disks of the server are copies of each other. */
    case Duplicate = 'duplicate';
    /** The marker names a server that isn't gone. */
    case OtherServer = 'other_server';
    /** A server that isn't gone says it uses data on it, or its file can't be read. */
    case Claimed = 'claimed';
}
