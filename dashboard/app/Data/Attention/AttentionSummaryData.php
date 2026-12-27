<?php

declare(strict_types=1);

namespace App\Data\Attention;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * "Needs attention" on the projects page (U26): the most urgent rows and how many
 * more need the user (one summary row linking to Activity).
 */
final class AttentionSummaryData extends Data
{
    /**
     * @param  list<AttentionItemData>  $items
     */
    public function __construct(
        #[DataCollectionOf(AttentionItemData::class)]
        public array $items,
        public int $more,
    ) {}
}
