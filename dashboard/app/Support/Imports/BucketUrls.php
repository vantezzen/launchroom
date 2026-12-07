<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\PlannedBucketItem;
use App\Enums\Imports\SourceBucketKind;

/**
 * Where a copied bucket's files were addressed (D144, docs/25 §4.5), for
 * the URL map and the read-only scan.
 */
final class BucketUrls
{
    /**
     * The URL prefixes old links to this bucket's files start with: its
     * public address at the source, and for an S3 bucket both S3 styles.
     *
     * @return list<string>
     */
    public static function oldPrefixes(PlannedBucketItem $planned): array
    {
        $from = $planned->from;
        $prefixes = [...($from->publicUrl !== null ? [$from->publicUrl] : []), ...$from->urlPrefixes];

        if ($from->kind === SourceBucketKind::S3 && $from->endpoint !== null && $from->bucket !== null && $from->path === null) {
            $host = (string) parse_url($from->endpoint, PHP_URL_HOST);
            $prefix = $from->prefix ?? '';
            $prefixes[] = $from->endpoint.'/'.$from->bucket.'/'.$prefix;

            if (preg_match('/^[a-z0-9-]{3,63}$/', $from->bucket) === 1) {
                $prefixes[] = 'https://'.$from->bucket.'.'.$host.'/'.$prefix;
            }
        }

        return array_slice(array_values(array_unique($prefixes)), 0, 16);
    }
}
