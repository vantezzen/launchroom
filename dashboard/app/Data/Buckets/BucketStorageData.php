<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\Buckets\BucketStandbyStatus;
use App\Enums\Buckets\StorageProvider;
use App\Models\Buckets\BucketStandby;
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

    /**
     * On the canvas, a bucket that keeps a standby copy names it (D160):
     * "Copy on server-2", or "Waiting for server-1" after a failover.
     */
    public function withCopy(?BucketStandby $standby): self
    {
        if (! $standby instanceof BucketStandby || $this->provider instanceof StorageProvider) {
            return $this;
        }

        return new self(null, $standby->status === BucketStandbyStatus::Rejoining
            ? 'Copy waits for '.($standby->failedOverFrom->name ?? $standby->server->name)
            : 'Copy on '.$standby->server->name, null);
    }

    public static function of(?StorageProvider $provider): self
    {
        return $provider instanceof StorageProvider
            ? new self($provider, $provider->label(), $provider->logo())
            : new self(null, 'On this server', null);
    }
}
