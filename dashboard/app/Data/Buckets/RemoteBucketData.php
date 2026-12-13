<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Spatie\LaravelData\Data;

/** A bucket of the service and the bucket at the provider that holds its files (D150). */
final class RemoteBucketData extends Data
{
    public function __construct(
        public string $name,
        public string $remote,
    ) {}
}
