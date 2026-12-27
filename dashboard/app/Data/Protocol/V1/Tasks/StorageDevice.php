<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/** The whole disk a storage_setup formats; all three have to match what the server sees (D170). */
final class StorageDevice extends Data
{
    public function __construct(
        public string $device,
        public int $sizeBytes,
        public ?string $serial = null,
    ) {}
}
