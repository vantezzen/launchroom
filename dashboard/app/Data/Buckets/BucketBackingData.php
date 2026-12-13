<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\Buckets\StorageProvider;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A Bucket service's files at a provider in the environment on view
 * (D150). Never a key: only the access key's last four characters.
 */
final class BucketBackingData extends Data
{
    /**
     * @param  list<RemoteBucketData>  $buckets
     */
    public function __construct(
        public StorageProvider $provider,
        public string $label,
        public string $logo,
        public string $endpoint,
        public string $region,
        public bool $pathStyle,
        #[DataCollectionOf(RemoteBucketData::class)]
        public array $buckets,
        public BucketBackingStatus $status,
        public ?string $accessKeyHint,
        public ?CarbonInterface $checkedAt,
        public bool $previewsInherit,
        public bool $copyFiles,
        /** Copy tasks finished of the current copy (null: none yet). */
        public ?int $copiesDone,
        public ?int $copiesTotal,
        /** The newest progress line of a running copy ("1.2 GiB of 4 GiB"). */
        public ?string $progress,
        /** Objects and bytes the last finished copy moved or found there already. */
        public ?CopyTotalsData $copied,
        public ?string $error,
    ) {}
}
