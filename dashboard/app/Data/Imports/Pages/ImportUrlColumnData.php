<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * A column of the imported database holding links to old files (D144).
 */
final class ImportUrlColumnData extends Data
{
    public function __construct(
        /** `schema.table` (Postgres) or `table`. */
        public string $table,
        public string $column,
        public int $rows,
        /** Counted up to 100,000. */
        public bool $capped,
    ) {}
}
