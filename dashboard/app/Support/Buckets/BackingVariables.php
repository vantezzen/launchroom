<?php

declare(strict_types=1);

namespace App\Support\Buckets;

/**
 * The variables of a Bucket service that say where its files are (D150):
 * per environment, written by launchroom when the files move to a provider
 * or back, and never promoted between environments (a promotion would
 * point production at a preview's bucket, or the other way round).
 * `S3_BUCKET` is a system variable and follows the backing by itself.
 */
final class BackingVariables
{
    /** @var list<string> */
    public const array KEYS = ['S3_ENDPOINT', 'S3_REGION', 'S3_ACCESS_KEY_ID', 'S3_SECRET_ACCESS_KEY', 'S3_FORCE_PATH_STYLE'];

    public static function managed(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }
}
