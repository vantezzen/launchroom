<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Spatie\LaravelData\Data;

/**
 * Bring a Bucket service's files back to its server (D150), copying them
 * from the provider first or starting with what the server still holds.
 */
final class MoveStorageHereInput extends Data
{
    public function __construct(
        public bool $copyFiles = true,
    ) {}
}
