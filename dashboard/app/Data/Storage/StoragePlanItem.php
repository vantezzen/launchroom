<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StorageSizeSource;

/**
 * One piece of data in a {@see StoragePlanRequest}. A place is the public id
 * of a storage, or {@see StoragePlaceData::OWN} for the server's built-in disk.
 */
final readonly class StoragePlanItem
{
    public function __construct(
        public string $key,
        public string $name,
        public StorageItemKind $kind,
        /** Null when nothing says how big it is. */
        public ?int $bytes = null,
        public StorageSizeSource $source = StorageSizeSource::Unknown,
        /** For an estimate: the size it is based on, at least this much. */
        public ?int $atLeastBytes = null,
        /** Where it was before; suggested again when it is there. */
        public ?string $usedBefore = null,
        /** Where it is now and has to leave (a move), so it can't go there. */
        public ?string $current = null,
        public ?string $chosen = null,
        /** Freed where it was before, because what is there is emptied first. */
        public int $replacesBytes = 0,
        /** Needed twice at the same time (old and new version of a database). */
        public bool $twice = false,
    ) {}
}
