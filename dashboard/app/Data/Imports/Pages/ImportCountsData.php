<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * What discovery found, for the count sentence ("Found 6 projects with 11
 * apps, 4 databases and 9 domains").
 */
final class ImportCountsData extends Data
{
    public function __construct(
        public int $projects,
        public int $apps,
        public int $databases,
        public int $domains,
        public int $environments,
    ) {}
}
