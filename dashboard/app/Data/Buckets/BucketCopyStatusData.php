<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\Buckets\BucketStandbyStatus;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * A Bucket service's standby copy as the settings page shows it (D160):
 * where it is, how far behind, what holds it back.
 */
final class BucketCopyStatusData extends Data
{
    public function __construct(
        public string $server,
        public bool $serverOnline,
        public BucketStandbyStatus $status,
        /** Start of the last complete pass: the copy holds everything from before. */
        public ?CarbonInterface $lastSyncedAt,
        public ?CarbonInterface $lastPassAt,
        public int $objects,
        public int $bytes,
        public int $objectsBehind,
        public int $bytesBehind,
        public int $pendingDeletes,
        public ?CarbonInterface $guardSince,
        /** Deletions confirmed past the guard, waiting for the next pass. */
        public ?int $approvedDeletes,
        public ?string $error,
        public ?CarbonInterface $errorSince,
        public ?CarbonInterface $failedOverAt,
        public ?string $failedOverFrom,
        public CarbonInterface $createdAt,
    ) {}
}
