<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * The Review stat strip and consequence line (docs/25 §6.3): what the
 * import creates and copies.
 */
final class ImportPlanStatsData extends Data
{
    public function __construct(
        public int $projects,
        public int $environments,
        public int $apps,
        public int $databases,
        public int $crons,
        public int $volumes,
        public int $domains,
        /** Data to copy, from the source's sizes (0 when unknown). */
        public int $expectedBytes,
        /** Imported items that map without a note or question ("21 of 24 map without changes"). */
        public int $unchanged,
        public int $imported,
    ) {}
}
