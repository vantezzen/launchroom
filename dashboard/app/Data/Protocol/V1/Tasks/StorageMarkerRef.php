<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/** The marker a storage_setup expects to find when it adopts, takes over or forks a storage (D170). */
final class StorageMarkerRef extends Data
{
    public function __construct(
        public string $storage,
        public string $installation,
        /** The server a take-over takes the disk from; only with take_over. */
        public ?string $server = null,
    ) {}
}
