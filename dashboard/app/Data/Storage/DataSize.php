<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageSizeSource;

/** How big a service's data is and how that is known (D170, contract §10). */
final readonly class DataSize
{
    public function __construct(
        public ?int $bytes = null,
        public StorageSizeSource $source = StorageSizeSource::Unknown,
        /** For an estimate: the size it is based on. */
        public ?int $atLeastBytes = null,
    ) {}
}
