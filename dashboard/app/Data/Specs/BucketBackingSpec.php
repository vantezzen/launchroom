<?php

declare(strict_types=1);

namespace App\Data\Specs;

use App\Data\Protocol\MapTransformer;
use App\Enums\Buckets\StorageProvider;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/**
 * A Bucket service's files at a provider in this environment (D150): what
 * apps reach instead of the bucket on the server. No keys: those are in the
 * environment's variables. `returning` is set while the bucket on the
 * server runs again to receive the files back; apps keep the provider
 * until the copy is done.
 */
final class BucketBackingSpec extends Data
{
    /**
     * @param  array<string, string>  $buckets  bucket of the service => bucket at the provider
     */
    public function __construct(
        public StorageProvider $provider,
        public string $endpoint,
        public string $region,
        public bool $pathStyle,
        #[WithTransformer(MapTransformer::class)]
        public array $buckets = [],
        public bool $returning = false,
    ) {}

    /** Nothing of the service runs on a server. */
    public function runsNothing(): bool
    {
        return ! $this->returning;
    }

    public function remoteBucket(string $name): string
    {
        return $this->buckets[$name] ?? $name;
    }
}
