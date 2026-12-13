<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Data\Protocol\V1\Sealed;
use Spatie\LaravelData\Data;

/**
 * Where an object copy writes (protocol ObjectTarget, D144): a workload of
 * the server's verified desired state, reached on its container address at
 * `port` (and `path`, `/s3` for Supabase's storage), signed with the keys in
 * its own environment under `accessKeyEnv` and `secretKeyEnv`.
 * `createBucket` creates the bucket when it is missing (Bucket services;
 * Supabase's buckets come with its database). Kind `s3` (D150, feature
 * objectCopyBackings) is a Bucket service's external provider: an existing
 * bucket at `endpoint`, keys sealed to the server and task as
 * TARGET_ACCESS_KEY_ID and TARGET_SECRET_ACCESS_KEY.
 */
final class ObjectTarget extends Data
{
    /**
     * @param  'workload'|'s3'|null  $kind  null: workload
     */
    public function __construct(
        public ?string $workload,
        public ?int $port,
        public string $region,
        public ?string $accessKeyEnv,
        public ?string $secretKeyEnv,
        public string $bucket,
        public ?string $path = null,
        public ?string $prefix = null,
        public ?bool $createBucket = null,
        public ?string $kind = null,
        public ?string $endpoint = null,
        public ?bool $pathStyle = null,
        public ?Sealed $credentials = null,
    ) {}

    public static function s3(string $endpoint, string $region, string $bucket, ?string $prefix, bool $pathStyle, string $sealedCredentials): self
    {
        return new self(
            workload: null,
            port: null,
            region: $region,
            accessKeyEnv: null,
            secretKeyEnv: null,
            bucket: $bucket,
            prefix: $prefix,
            kind: 's3',
            endpoint: $endpoint,
            pathStyle: $pathStyle ?: null,
            credentials: new Sealed($sealedCredentials),
        );
    }

    public function isS3(): bool
    {
        return $this->kind === 's3';
    }
}
