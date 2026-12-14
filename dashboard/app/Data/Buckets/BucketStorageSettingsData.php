<?php

declare(strict_types=1);

namespace App\Data\Buckets;

use App\Enums\EnvironmentKind;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * Settings → Source → "Where the files live" of a Bucket service (D150):
 * this environment's backing, the others in one line, and what the viewer
 * may do.
 */
final class BucketStorageSettingsData extends Data
{
    /**
     * @param  list<string>  $buckets  the service's buckets
     * @param  list<EnvironmentStorageData>  $others
     */
    public function __construct(
        public EnvironmentKind $environmentKind,
        public string $environmentName,
        public BucketStorageData $storage,
        public ?BucketBackingData $backing,
        public array $buckets,
        #[DataCollectionOf(EnvironmentStorageData::class)]
        public array $others,
        /** The bucket on the server ran here before: its files can be copied. */
        public bool $hasFilesHere,
        /** The custom domain that serves its files keeps it on the server. */
        public ?string $domain,
        public bool $canManage,
        public bool $canAllowPrivateNetwork,
        /** "Production secrets must differ from preview" is on: previews can't share the keys. */
        public bool $previewsLocked,
        /** A standby copy on another server (D160); null in previews. */
        public ?BucketCopySettingsData $copy = null,
    ) {}
}
