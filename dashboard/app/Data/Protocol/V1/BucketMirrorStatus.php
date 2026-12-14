<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Enums\Buckets\BucketMirrorState;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Report `bucketMirrors[]` (D160): the primary's server's view of one
 * standby copy of its NodeState's bucketMirrors, recorded by
 * App\Actions\Buckets\RecordBucketMirrors. `lastSyncedAt` is when the last
 * complete pass started: the copy holds everything the primary held then.
 */
final class BucketMirrorStatus extends Data
{
    public function __construct(
        #[PublicIdOf('sin')]
        public string $id,
        public BucketMirrorState $state,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $lastPassAt = null,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $lastSyncedAt = null,
        #[Min(0)]
        public int $objects = 0,
        #[Min(0)]
        public int $bytes = 0,
        #[Min(0)]
        public int $objectsBehind = 0,
        #[Min(0)]
        public int $bytesBehind = 0,
        #[Min(0)]
        public int $pendingDeletes = 0,
        public bool $guard = false,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $reclaimedAt = null,
        #[Min(0)]
        public int $reclaimed = 0,
        #[Max(1024)]
        public ?string $error = null,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $errorSince = null,
    ) {}
}
