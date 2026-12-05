<?php

declare(strict_types=1);

namespace App\Data\Activity;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The alerts still firing, pinned above the activity feed (U41, D125):
 * how many there are and the most urgent first (security alerts of one
 * scan as one row). `entries` holds at most TeamActivity::OPEN_SHOWN.
 */
final class ActivityOpenAlertsData extends Data
{
    /**
     * @param  list<ActivityEntryData>  $entries
     */
    public function __construct(
        public int $total,
        #[DataCollectionOf(ActivityEntryData::class)]
        public array $entries,
    ) {}
}
