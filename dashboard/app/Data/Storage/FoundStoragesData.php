<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Protocol\V1\FoundStorage;
use Spatie\LaravelData\Data;

/**
 * `servers.found_storages`: the disks and mounts of a server that aren't its
 * storages, as last reported (Report `storage.found`, D170).
 */
final class FoundStoragesData extends Data
{
    /**
     * @param  list<FoundStorage>  $items
     */
    public function __construct(
        public string $measuredAt,
        public array $items = [],
    ) {}
}
