<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageSpeedRating;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/**
 * One place for data on a server in a plan (D170): a storage, or the
 * server's built-in disk (`key` "own").
 */
final class StoragePlaceData extends Data
{
    public const string OWN = 'own';

    public function __construct(
        public string $key,
        public string $name,
        public StorageType $type,
        public ?int $totalBytes,
        public ?int $freeBytes,
        /** With everything of the plan that goes there; null when nothing says. */
        public ?int $freeAfterBytes,
        public ?StorageSpeedRating $speed,
        /** Null while its server hasn't said. */
        public ?StorageState $state,
        public bool $conflict = false,
        public ?string $filesystem = null,
        /** Files keep extended attributes, which Buckets need. */
        public bool $attributes = true,
        /** File locks work. */
        public bool $locks = true,
        /** Network storage on a server without launchroom's firewall. */
        public bool $open = false,
    ) {}
}
