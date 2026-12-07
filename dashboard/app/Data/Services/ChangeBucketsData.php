<?php

declare(strict_types=1);

namespace App\Data\Services;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * A Bucket service's new bucket list (D144), from its settings.
 */
final class ChangeBucketsData extends Data
{
    /**
     * @param  list<BucketSettings>  $buckets
     */
    public function __construct(
        #[DataCollectionOf(BucketSettings::class), Min(1), Max(BucketSource::MAX_BUCKETS)]
        public array $buckets,
    ) {}
}
