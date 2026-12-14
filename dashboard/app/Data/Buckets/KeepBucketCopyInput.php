<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Data\Attributes\PublicIdOf;
use Spatie\LaravelData\Data;

/**
 * Keep a Bucket service's standby copy on this server of the team (D160).
 */
final class KeepBucketCopyInput extends Data
{
    public function __construct(
        #[PublicIdOf('srv')]
        public string $server,
    ) {}
}
