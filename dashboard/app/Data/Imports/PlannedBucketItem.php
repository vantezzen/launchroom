<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceBucketKind;
use Spatie\LaravelData\Data;

/**
 * The files of one bucket (D144, docs/25 §4.5): copied by launchroomd
 * (object_copy) into a bucket of the project's Bucket service, or, for
 * Supabase Storage, into the Supabase template's own storage. Copies only
 * add: nothing at the source or the target is deleted.
 */
final class PlannedBucketItem extends Data
{
    public function __construct(
        public string $key,
        public string $project,
        /** The source bucket's ref ({@see SourceBucket::$ref}). */
        public string $source,
        /** Display: the bucket at the source. */
        public string $name,
        /** The bucket as the source has it: addresses and the vault refs of its keys, never a value. */
        public SourceBucket $from,
        public SourceBucketKind $kind,
        /** Blueprint key of the service that receives the files (the Bucket service, or the template's storage). */
        public string $service,
        /** The bucket there. */
        public string $targetBucket,
        /** bucket_keys question, when the source's keys aren't known. */
        public ?string $question = null,
        /** urls: blueprint key of the database whose copy holds the URLs. */
        public ?string $database = null,
        /** urls: the data item that copies it (the files wait for it). */
        public ?string $dataItem = null,
        public ?int $objects = null,
        public ?int $expectedBytes = null,
        /** How files were addressed publicly at the source, for the URL map. */
        public ?string $publicUrl = null,
        /** The target bucket serves files by URL. */
        public bool $public = false,
        /** Blueprint key of the service whose domain serves the files by URL (the Bucket service, Supabase's gateway). */
        public ?string $publicVia = null,
        /** The files stay at the provider: production's Bucket service uses them from there, previews get a bucket on the server (D150). */
        public bool $atProvider = false,
    ) {}
}
