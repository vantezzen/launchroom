<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\Buckets\StorageProvider;
use SensitiveParameter;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * Keep a Bucket service's files at a provider in one environment (D150):
 * where (endpoint, region, path-style), which bucket there holds each
 * bucket of the service (the same name unless given), the keys, and
 * whether the files on the server are copied there first.
 */
final class ExternalStorageInput extends Data
{
    /**
     * @param  list<RemoteBucketInput>  $buckets
     */
    public function __construct(
        public StorageProvider $provider,
        #[Max(512)]
        public string $endpoint,
        #[Min(1), Max(64)]
        public string $region,
        public bool $pathStyle,
        #[Min(1), Max(256), SensitiveParameter]
        public string $accessKeyId,
        #[Min(1), Max(512), SensitiveParameter]
        public string $secretAccessKey,
        #[DataCollectionOf(RemoteBucketInput::class), Max(16)]
        public array $buckets = [],
        public bool $copyFiles = true,
        public bool $allowPrivateNetwork = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['provider' => $this->provider->value, 'endpoint' => $this->endpoint, 'credentials' => '[redacted]'];
    }
}
