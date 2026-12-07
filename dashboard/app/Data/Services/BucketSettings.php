<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * One bucket of a Bucket service (D144): an S3 bucket name (3 to 63
 * lowercase letters, digits, dots and hyphens) and whether anyone may read
 * its files by URL. Private by default; public allows reading single
 * files only, never listing, uploading or deleting.
 */
final class BucketSettings extends Data
{
    public function __construct(
        #[Regex(Grammar::BUCKET)]
        public string $name,
        public bool $public = false,
    ) {}
}
