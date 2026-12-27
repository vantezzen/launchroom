<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Storage\StorageUnavailable;
use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Report `storage` (D170): the server's storages and its other disks and
 * mounts, a full snapshot. Left out of a report when nothing changed.
 */
final class StorageReport extends Data
{
    /**
     * @param  list<StorageStatus>|null  $storages
     * @param  list<FoundStorage>|null  $found
     */
    public function __construct(
        #[Regex(Report::TIME_PATTERN)]
        public string $measuredAt,
        public ?StorageUnavailable $unavailable = null,
        #[Max(Limits::STORAGES)]
        public ?array $storages = null,
        #[Max(Limits::FOUND_STORAGES)]
        public ?array $found = null,
    ) {}
}
