<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * How launchroom reads a bucket at the source (D144, docs/25 §4.5).
 */
enum SourceBucketKind: string
{
    /** An S3-compatible bucket (AWS, R2, Railway Storage Buckets, Tigris): object_copy source `s3` with keys. */
    case S3 = 's3';
    /** Supabase Storage through its S3 protocol endpoint, into the Supabase template's own storage. */
    case Supabase = 'supabase';
    /** Public files the imported database links to (Vercel Blob): object_copy source `urls`. */
    case Urls = 'urls';
}
