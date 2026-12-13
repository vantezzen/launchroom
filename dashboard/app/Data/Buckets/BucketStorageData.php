<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\Buckets\StorageProvider;
use Spatie\LaravelData\Data;

/**
 * Where a Bucket service's files live in the environment on view (D150):
 * the provider (its mark and name) or null for "On this server".
 */
final class BucketStorageData extends Data
{
    public function __construct(
        public ?StorageProvider $provider,
        public string $label,
        public ?string $logo,
    ) {}

    public static function of(?StorageProvider $provider): self
    {
        return $provider instanceof StorageProvider
            ? new self($provider, $provider->label(), $provider->logo())
            : new self(null, 'On this server', null);
    }
}
