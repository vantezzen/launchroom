<?php

declare(strict_types=1);

namespace App\Support\Storage;

use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageProblem;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageUnavailable;
use App\Enums\Storage\VolumeCopyRefusal;
use App\Support\ByteSize;
use App\Support\Protocol\NfsAddress;

/**
 * What a server reports about storage, in the interface's words (D170,
 * contract §11.4).
 */
final class StorageWords
{
    /** Continues "server-1 can’t use its storage right now: …". Null: its launchroom is too old. */
    public static function unavailable(?StorageUnavailable $reason): string
    {
        return match ($reason) {
            null => 'its launchroom doesn’t have Storage yet',
            StorageUnavailable::DockerVersion => 'Docker is older than 26',
            StorageUnavailable::MountTable => 'launchroom on it needs an update',
            StorageUnavailable::UnsupportedHost => 'it runs rootless Docker or isn’t a Linux server',
        };
    }

    /** What to do on the Storage page of a server without Storage. */
    public static function unavailableHint(string $server, ?StorageUnavailable $reason): string
    {
        return match ($reason) {
            null, StorageUnavailable::MountTable => "Update {$server} to use Storage",
            StorageUnavailable::DockerVersion => 'Update Docker to version 26 or newer to use Storage',
            StorageUnavailable::UnsupportedHost => 'Storage isn’t available with rootless Docker or on a Mac',
        };
    }

    /** Why a found disk can't be added. */
    public static function blocked(StorageBlock $reason): string
    {
        return match ($reason) {
            StorageBlock::System => 'Holds the server’s system or Docker’s data',
            StorageBlock::InUse => 'In use: it has partitions, RAID, LVM or swap on it',
            StorageBlock::Filesystem => 'Its filesystem isn’t supported. launchroom uses ext4, xfs, btrfs and network shares',
            StorageBlock::MountPath => 'Mounted in a system folder. Mount it somewhere like /mnt/data',
            StorageBlock::ReadOnly => 'Read-only',
            StorageBlock::Temporary => 'A temporary disk. The provider empties it when the server stops',
            StorageBlock::Unreadable => 'Couldn’t be read',
            StorageBlock::Duplicate => 'Another disk of this server is a copy of it. Detach one of them',
        };
    }

    /** What is wrong with a storage on a server; null while all is well. */
    public static function state(StorageState $state, string $storage, string $server, bool $network = false): ?string
    {
        if ($network && ($state === StorageState::Missing || $state === StorageState::Mismatch)) {
            return $state === StorageState::Missing ? "{$storage} doesn’t answer {$server}" : "Another storage answers in place of {$storage}";
        }

        return match ($state) {
            StorageState::Ready => null,
            StorageState::Missing => "{$storage} isn’t connected to {$server}",
            StorageState::Mismatch => "Another disk is connected in place of {$storage}",
            StorageState::ReadOnly => "{$storage} can’t be written to",
            StorageState::Error => "{$server} couldn’t check {$storage}",
        };
    }

    /**
     * Why something that uses a storage had to stop: the reason, and what its server says about it.
     *
     * @return array{string, string}
     */
    public static function unusable(?StorageState $state, string $storage, ?string $message): array
    {
        return match ($state) {
            null, StorageState::Ready, StorageState::Missing => ["{$storage} isn’t connected any more", ''],
            StorageState::Mismatch => ["Another disk is connected in place of {$storage}", ''],
            StorageState::ReadOnly => ["{$storage} can’t be written to any more", ''],
            StorageState::Error => ["{$storage} can’t be used right now", $message === null || $message === '' ? '' : rtrim($message, '.').'.'],
        };
    }

    public static function stateHint(StorageState $state, string $server, bool $network = false): ?string
    {
        if ($network && $state !== StorageState::Error && $state !== StorageState::Ready) {
            return match ($state) {
                StorageState::Missing => "Check that the storage is on and that {$server} can reach it. Services on it wait and continue automatically once it is back. Until then some may not stop either.",
                StorageState::Mismatch => 'Check the address and the folder. launchroom starts no services on this one.',
                StorageState::ReadOnly => "Allow {$server} to write in the settings of your network storage.",
            };
        }

        return match ($state) {
            StorageState::Ready => null,
            StorageState::Missing => "Connect it to {$server} again. Services waiting for it start automatically once it is back.",
            StorageState::Mismatch => 'Connect the right disk again. launchroom starts no services on this one.',
            StorageState::ReadOnly => 'Disks turn read-only after errors. Check its health at your provider or on the server.',
            StorageState::Error => 'launchroom tries again every few minutes.',
        };
    }

    /** Why a storage wasn't set up. Nothing was written, except when interrupted. */
    public static function setupRefusal(StorageSetupRefusal $refusal): string
    {
        return match ($refusal) {
            StorageSetupRefusal::Missing => 'The disk isn’t there any more.',
            StorageSetupRefusal::Changed => 'Another disk is connected now than the one you picked. Nothing was changed.',
            StorageSetupRefusal::NotBlank => 'The disk isn’t blank, so launchroom didn’t format it. Empty it on the server first if you don’t need what is on it.',
            StorageSetupRefusal::InUse => 'The disk is in use: it is mounted, has partitions or belongs to a RAID or LVM.',
            StorageSetupRefusal::ReadOnly => 'The disk can’t be written to.',
            StorageSetupRefusal::Temporary => 'This is a temporary disk. The provider empties it when the server stops, so it can’t keep data.',
            StorageSetupRefusal::System => 'The disk also holds the server’s system.',
            StorageSetupRefusal::Filesystem => 'The filesystem isn’t the expected one, or launchroom doesn’t use it.',
            StorageSetupRefusal::MarkerExists => 'The disk was already set up by launchroom. Look at the server’s disks again to use it with its data.',
            StorageSetupRefusal::MarkerMismatch => 'This isn’t the storage launchroom expected to find.',
            StorageSetupRefusal::FolderExists => 'The disk has a folder named launchroom with files in it. Rename that folder on the server and try again.',
            StorageSetupRefusal::Interrupted => 'Formatting didn’t finish. Try again to format the disk from the start.',
            StorageSetupRefusal::NotWritable => 'The server may read this storage but not write to it.',
            StorageSetupRefusal::Owner => 'launchroom can’t set file owners there. Turn off user mapping (often called no_root_squash or “no mapping”) in the settings of your network storage.',
            StorageSetupRefusal::Sync => 'This network storage didn’t confirm a write. It isn’t safe for service data.',
            StorageSetupRefusal::OtherInstallation => 'Another launchroom set up this disk.',
            StorageSetupRefusal::MarkerVersion => 'A newer version of launchroom set up this disk. Update this server first.',
            StorageSetupRefusal::Duplicate => 'Two disks of this server are copies of each other. Detach one of them.',
            StorageSetupRefusal::OtherServer => 'The disk belongs to another server that is still in use.',
            StorageSetupRefusal::Claimed => 'Another server still uses data on this storage.',
            StorageSetupRefusal::Unreachable, StorageSetupRefusal::Denied, StorageSetupRefusal::Version, StorageSetupRefusal::Address, StorageSetupRefusal::Public => 'The server can’t use network storage at this address.',
        };
    }

    /**
     * Why a network storage launchroom mounts wasn't set up (contract-2 §1.4).
     * What doesn't answer, whatever the reason, gets one text: the form is no
     * way to find out what else runs at an address.
     *
     * @param  string|null  $serverIp  the address the storage sees the server with, when known
     */
    public static function networkRefusal(StorageSetupRefusal $refusal, string $host, int $port, string $server, ?string $address = null, ?string $serverIp = null): string
    {
        return match ($refusal) {
            StorageSetupRefusal::Unreachable => "{$server} didn’t find network storage at {$host}, port {$port}. Check the address and the port, and that NFS is turned on.",
            StorageSetupRefusal::Denied => "{$host} refuses {$server}. Allow ".($serverIp ?? "the address of {$server}").' for this folder in the settings of your network storage.',
            StorageSetupRefusal::Version => 'This network storage doesn’t offer NFS 4.1 or 4.2. Turn on NFS 4 in its settings.',
            StorageSetupRefusal::Address => NfsAddress::mesh($address ?? $host)
                ? "This address belongs to a private network like Tailscale. Use the storage’s address in your local network, or mount the share on {$server} first."
                : "{$host} can’t be used here, because it leads to {$server} itself or to a reserved network. Use the address your network storage has in your local network.",
            StorageSetupRefusal::Public => ($address ?? $host).' is a public address. Confirm that you want to use it.',
            StorageSetupRefusal::NotWritable, StorageSetupRefusal::ReadOnly => "{$server} may read this folder but not write to it. Allow writing in the settings of your network storage.",
            StorageSetupRefusal::Owner => "launchroom can’t set file owners there. Turn off user mapping for {$server} (often called no_root_squash or “no mapping”).",
            StorageSetupRefusal::MarkerExists => 'This folder already holds a launchroom storage.',
            StorageSetupRefusal::MarkerMismatch, StorageSetupRefusal::Changed, StorageSetupRefusal::Missing => 'Another storage answers there, or a folder without this storage’s data. Nothing was changed.',
            StorageSetupRefusal::FolderExists => 'The share has a folder named launchroom with files in it. Rename that folder and try again.',
            default => self::setupRefusal($refusal),
        };
    }

    /**
     * What is wrong with the address of a network storage on a server, and what to do.
     *
     * @return array{string, string}
     */
    public static function addressProblem(StorageProblem $problem, string $storage, string $host, ?string $address, string $server): array
    {
        return match ($problem) {
            StorageProblem::Unresolved => ["{$server} can’t look up {$host} right now", 'It goes on with '.($address ?? 'the last address').'. Check your DNS server.'],
            StorageProblem::RefusedAddress => ["{$host} leads to an address launchroom doesn’t use", "Running services keep running, but nothing new starts on {$storage}. Correct the name in your DNS, or change the address here."],
            StorageProblem::PublicAddress => ["{$host} leads to a public address now", "Running services keep running, but nothing new starts on {$storage} until you confirm it."],
        };
    }

    /**
     * A restart of the service doesn't help here: the server keeps its connection to the old address (contract-2 §1.3).
     *
     * @return array{string, string}
     */
    public static function movedProblem(string $storage, string $server, string $from, string $to): array
    {
        return [
            "{$storage} moved from {$from} to {$to}",
            "{$server} still waits for the old address, and restarting a service doesn’t change that. Give the storage {$from} back, or restart {$server}. Services on it wait until then.",
        ];
    }

    /** The kernel sends a mount at the new address over its connection to the old one, so a dead old address blocks both. */
    public static function holdsOldAddress(string $server): string
    {
        return "If the storage already moved there, {$server} may still wait for the old address. Give the storage its old address back, or restart {$server}.";
    }

    /** What a running service has to live with, next to its status; null when that isn't known. */
    public static function running(StorageState $state, string $storage, bool $network): ?string
    {
        return match ($state) {
            StorageState::Missing => $network ? "{$storage} doesn’t answer" : "{$storage} isn’t connected",
            StorageState::Mismatch => $network ? "another storage answers in place of {$storage}" : "another disk is in place of {$storage}",
            StorageState::ReadOnly => "{$storage} can’t be written to",
            StorageState::Ready, StorageState::Error => null,
        };
    }

    /** What pressing Stop can't promise while the network storage with a service's data doesn't answer. */
    public static function stopWaits(string $storage): string
    {
        return "{$storage} doesn’t answer right now. The service may only stop once it is back.";
    }

    /** Why a copy stopped; $target and $source are the storages' names. The old location is unchanged each time. */
    public static function copyRefusal(VolumeCopyRefusal $refusal, string $source, string $target): string
    {
        return match ($refusal) {
            VolumeCopyRefusal::NoSpace => "The data doesn’t fit on {$target}.",
            VolumeCopyRefusal::SpaceRanOut => "{$target} ran out of space while the data was copied.",
            VolumeCopyRefusal::StorageMissing => "{$source} or {$target} isn’t connected any more.",
            VolumeCopyRefusal::SourceNotDeclared => 'The server didn’t find the data where launchroom expected it.',
            VolumeCopyRefusal::TargetDeclared => 'The new location is already in use.',
            VolumeCopyRefusal::SourceInUse => 'The service was still running, so its last changes couldn’t be copied.',
            VolumeCopyRefusal::SourceChanged => 'The data changed while its last changes were copied.',
            VolumeCopyRefusal::TargetDiffers => "{$target} didn’t keep the data as it was written, so nothing was switched. Check {$target} for errors before you use it again.",
            VolumeCopyRefusal::UnsupportedFiles => 'Some files can’t be copied without losing something, such as device files or special file rights.',
        };
    }

    /** Why data can't go to $place, with the way out. */
    public static function planRefusal(StoragePlanRefusal $refusal, string $place, string $server, int $needed, ?int $free, bool $bucket = false): string
    {
        return match ($refusal) {
            StoragePlanRefusal::NoSpace => 'Needs '.ByteSize::format($needed).($free === null ? '' : ', '.ByteSize::format($free).' free').'. Free up space or add a disk.',
            StoragePlanRefusal::StorageMissing => "{$place} isn’t connected to {$server}.",
            StoragePlanRefusal::WrongServer => "{$place} belongs to another server.",
            StoragePlanRefusal::Conflict => "{$place} is connected to two servers. Disconnect it from one first.",
            StoragePlanRefusal::UnsupportedServer => "{$server} can’t use storage right now.",
            StoragePlanRefusal::SameStorage => "The data is already on {$place}.",
            StoragePlanRefusal::Unsuitable => $bucket ? 'Buckets need NFS 4.2 with extended attributes, and this network storage doesn’t offer them.' : "{$place} can’t keep databases safe. It shows remote files as a disk.",
            StoragePlanRefusal::SizeUnknown => "{$server} hasn’t measured the data yet. Try again in a few minutes.",
        };
    }

    /** "about 6 minutes", the words of resources/js/features/storage/format.ts. */
    public static function about(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        $hours = round($minutes / 30) / 2;

        return match (true) {
            $seconds < 60 => 'less than a minute',
            $minutes < 60 => "about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes'),
            $hours < 48 => "about {$hours} ".($hours === 1.0 ? 'hour' : 'hours'),
            default => 'about '.(int) round($hours / 24).' days',
        };
    }

    /** "about 1 to 6 minutes", like aboutRange() in resources/js/features/storage/format.ts. */
    public static function aboutRange(int $least, int $most): string
    {
        $from = self::about($least);
        $to = self::about($most);

        if ($from === $to) {
            return $from;
        }

        $to = str_replace('about ', '', $to);
        $unit = static fn (string $words): string => rtrim((string) strrchr($words, ' '), 's');

        // "about 1 minute" and "6 minutes" name the unit once.
        return ($least >= 60 && $unit($from) === $unit($to) ? substr($from, 0, (int) strrpos($from, ' ')) : $from)." to {$to}";
    }

    public static function planWarning(StoragePlanWarning $warning): string
    {
        return match ($warning) {
            StoragePlanWarning::Estimate => 'The size is an estimate from the backup.',
            StoragePlanWarning::EstimateTooBig => 'It may not fit. The backup is small enough, but restored data is often bigger.',
            StoragePlanWarning::FitsAfterEmptying => 'It fits only because the current data is deleted first.',
            StoragePlanWarning::Slow => 'Slow for databases. Queries that read or write a lot will take longer.',
            StoragePlanWarning::NetworkDatabase => 'Databases on network storage are slower, and they stop working while the network is away. An attached disk is the better place.',
            StoragePlanWarning::UnknownSpeed => 'Its speed hasn’t been tested yet.',
            StoragePlanWarning::Tight => 'Less than 10% of the space stays free.',
            StoragePlanWarning::NoLock => 'This network storage doesn’t support file locks, which databases use to protect their data.',
            StoragePlanWarning::FirewallOff => 'The firewall on this server is off, so every app there can reach the files.',
            StoragePlanWarning::SizeUnknown => 'The size of the data isn’t known, so check that there is enough room.',
        };
    }
}
