<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/**
 * Where an object copy writes (protocol ObjectTarget, D144): a workload of
 * the server's verified desired state, reached on its container address at
 * `port` (and `path`, `/s3` for Supabase's storage), signed with the keys in
 * its own environment under `accessKeyEnv` and `secretKeyEnv`.
 * `createBucket` creates the bucket when it is missing (Bucket services;
 * Supabase's buckets come with its database).
 */
final class ObjectTarget extends Data
{
    public function __construct(
        public string $workload,
        public int $port,
        public string $region,
        public string $accessKeyEnv,
        public string $secretKeyEnv,
        public string $bucket,
        public ?string $path = null,
        public ?string $prefix = null,
        public ?bool $createBucket = null,
    ) {}
}
