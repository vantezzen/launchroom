<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * Report `storage.storages[].moved`: a network storage answers at `to`,
 * and the server still waits for `from`, so it can't mount it.
 */
final class StorageAddressMove extends Data
{
    public function __construct(
        #[Max(45)]
        public string $from,
        #[Max(45)]
        public string $to,
    ) {}
}
