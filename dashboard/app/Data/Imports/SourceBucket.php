<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceBucketKind;
use Spatie\LaravelData\Data;

/**
 * Object storage an imported project uses (D144, docs/25 §4.5): a bucket at
 * an S3-compatible endpoint, a Supabase Storage bucket, or the public
 * files of a blob store. Endpoint, bucket and prefixes are addresses, not
 * secrets; the keys are vault refs (null: unknown, the user pastes them).
 */
final class SourceBucket extends Data
{
    /**
     * @param  list<string>  $urlPrefixes  urls: the public URL prefixes to look for in the database
     * @param  list<string>  $usedBy  refs of the services that use it
     */
    public function __construct(
        public string $ref,
        /** Display: the bucket's name at the source ("shop-uploads", "Vercel Blob"). */
        public string $name,
        public SourceBucketKind $kind,
        /** s3, supabase: https://host[:port]. */
        public ?string $endpoint = null,
        /** The S3 API's path on the endpoint (`/storage/v1/s3`). */
        public ?string $path = null,
        public ?string $region = null,
        public ?string $bucket = null,
        public ?string $prefix = null,
        public bool $pathStyle = false,
        public ?string $accessKey = null,
        public ?string $secretKey = null,
        public ?string $sessionToken = null,
        /** Files are readable by URL at the source. */
        public bool $public = false,
        /** How files were addressed publicly at the source (`https://…/object/public/avatars/`), for the URL map. */
        public ?string $publicUrl = null,
        public array $urlPrefixes = [],
        public ?int $objects = null,
        public ?int $sizeBytes = null,
        public array $usedBy = [],
    ) {}
}
