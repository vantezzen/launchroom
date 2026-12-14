<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * What switching a Bucket service to its copy may have missed (D160): the
 * copy holds everything from before `lastSyncedAt`; `objectsBehind` new or
 * changed files were still waiting at the last report.
 */
final class BucketCopyUsedData extends Data
{
    public function __construct(
        public string $from,
        public string $to,
        public ?CarbonInterface $lastSyncedAt,
        public ?CarbonInterface $offlineSince,
        public int $objectsBehind,
        public int $bytesBehind,
    ) {}
}
