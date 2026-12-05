<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * Props of `imports/index`: the team's imports and the sources it kept connected.
 */
final class ImportsIndexPageData extends Data
{
    /**
     * @param  list<ImportRunSummaryData>  $runs  newest first
     * @param  list<ImportSourceData>  $sources  sources that still hold a token
     */
    public function __construct(
        public string $teamId,
        public array $runs,
        public array $sources,
    ) {}
}
