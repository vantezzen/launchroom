<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use Carbon\CarbonInterface;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * Settings → Source → "Copy on another server" of a Bucket service in a
 * lasting environment (D160): the copy, or why there is none and where one
 * could live.
 */
final class BucketCopySettingsData extends Data
{
    /**
     * @param  list<BucketCopyServerData>  $servers
     */
    public function __construct(
        public ?BucketCopyStatusData $copy,
        /** Why no copy can be set up here (files at a provider, nothing deployed, no private network …); null: pick a server. */
        public ?string $unavailable,
        #[DataCollectionOf(BucketCopyServerData::class)]
        public array $servers,
        /** The bucket's server (where it runs now). */
        public ?string $primary,
        public bool $primaryOnline,
        public ?CarbonInterface $primaryLastSeenAt,
        /** The bucket's size on its server, in MB; null while unknown. */
        public ?int $sizeMb,
        public bool $canManage,
    ) {}
}
