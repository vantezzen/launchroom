<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Spatie\LaravelData\Data;

/** What a finished copy of Bucket service files did (D150). */
final class CopyTotalsData extends Data
{
    public function __construct(
        public int $objects,
        public int $bytes,
        public int $copied,
        public int $present,
    ) {}
}
