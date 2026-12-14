<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Spatie\LaravelData\Data;

/**
 * A server a Bucket service's copy could live on (D160): whether it can,
 * why not, and the disk line ("Needs about 2.1 GB on server-2, 40 GB free.").
 */
final class BucketCopyServerData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $eligible,
        public ?string $reason,
        /** What the copy needs on its disk (the bucket's size + 10 % + 1 GiB); null while the size is unknown. */
        public ?int $needMb,
        public ?int $freeMb,
    ) {}
}
