<?php

declare(strict_types=1);

namespace App\Support\Storage;

use App\Data\Servers\DiskForecastData;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StorageSituation;
use App\Data\Storage\StorageSuggestionData;
use App\Enums\Storage\StorageSpeedRating;
use App\Enums\Storage\StorageSuggestionKind;
use App\Enums\Storage\StorageType;
use App\Support\Servers\DiskSize;

/** The sentences of a storage suggestion (D170), the same in the interface and in alerts. */
final class SuggestionWords
{
    private const int MIB = 1024 * 1024;

    /** "It takes 180 GB of server-1’s built-in disk, which will be full in about 3 days." */
    public static function reason(StorageSituation $situation): string
    {
        $disk = $situation->storage->name ?? "{$situation->server->name}’s built-in disk";
        $used = (int) floor(100 * ($situation->totalBytes - $situation->freeBytes) / $situation->totalBytes);

        return 'It takes '.self::size($situation->dataBytes)." of {$disk}, which ".($situation->forecast instanceof DiskForecastData ? "will be full {$situation->forecast->when()}." : "is {$used}% full.");
    }

    public static function cleanUp(int $reclaimable): string
    {
        return 'About '.self::size($reclaimable).' of that is unused space in its tables. Cleaning up gives it back to the disk, while a move would copy it along.';
    }

    public static function move(string $service, StoragePlaceData $place, int $freeAfter, ?int $downtime, ?int $longest): string
    {
        $free = "{$place->name} has ".self::size($freeAfter).' free after the move.';

        if ($downtime === null) {
            return $free;
        }

        return "{$free} {$service} is down for ".StorageWords::aboutRange($downtime, $longest ?? $downtime).' while it moves.';
    }

    public static function unsuitable(StoragePlaceData $place, int $size): string
    {
        $disk = 'an attached disk with '.self::size($size).' or more';

        return $place->type !== StorageType::Network && $place->locks && ! $place->speed instanceof StorageSpeedRating
            ? "{$place->name} has room, but its speed hasn’t been tested. Test it first, or get {$disk}."
            : "{$place->name} has room, but ".match (true) {
                $place->type === StorageType::Network => 'databases are slower on network storage and stop while the network is away',
                $place->speed === StorageSpeedRating::Slow => 'it is slow for databases',
                default => 'it isn’t made for databases',
            }.". Better get {$disk}.";
    }

    public static function addStorage(string $server, int $size): string
    {
        return "Nothing else on {$server} has enough room. A disk with ".self::size($size).' or more does.';
    }

    /** For a Postgres nobody measured lately. */
    public static function checkFirst(): string
    {
        return 'Check for unused space first: a cleanup may be enough.';
    }

    public static function line(StorageSuggestionData $suggestion): string
    {
        return match ($suggestion->kind) {
            StorageSuggestionKind::CleanUp => "Cleaning up {$suggestion->service} would give back about ".self::size($suggestion->reclaimableBytes ?? 0).'.',
            StorageSuggestionKind::Move => "You can move {$suggestion->service} to {$suggestion->targetName}, which then still has ".self::size($suggestion->freeAfterBytes ?? 0).' free.',
            StorageSuggestionKind::Unsuitable, StorageSuggestionKind::AddStorage => 'You can add a disk with '.self::size($suggestion->sizeBytes ?? 0)." or more and move {$suggestion->service} there.",
        };
    }

    private static function size(int $bytes): string
    {
        $mb = intdiv($bytes, self::MIB);
        $tb = $mb / 1024 / 1024;

        return $tb < 1 ? DiskSize::text($mb) : (float) number_format($tb, 1, '.', '').' TB';
    }
}
