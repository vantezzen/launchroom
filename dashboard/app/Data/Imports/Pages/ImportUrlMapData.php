<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * One copied bucket on the done screen (D144, docs/25 §4.5): the URL
 * prefixes its files had at the source and have here, and the columns of
 * the imported database whose values still start with an old one (the
 * read-only scan). launchroom never rewrites them.
 */
final class ImportUrlMapData extends Data
{
    /**
     * @param  list<string>  $from  old prefixes
     * @param  list<ImportUrlColumnData>  $columns  most rows first
     */
    public function __construct(
        public string $bucket,
        public array $from,
        /** The new prefix, or null while the files have no public address. */
        public ?string $to,
        /** What makes them reachable when `to` is null. */
        public ?string $hint,
        public array $columns,
        /** The scan ran (false: no database to read, or it failed). */
        public bool $scanned,
    ) {}
}
