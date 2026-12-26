<?php

declare(strict_types=1);

namespace App\Data\Systems;

use App\Data\Attention\AttentionItemData;
use App\Enums\Systems\SystemState;
use Spatie\LaravelData\Data;

/**
 * "Is anything waiting for a person?" (D167): the systems badge and the top
 * of the Handled for you view. `count` is the number of `items`; the badge
 * says "1 thing needs you" from it, never ok while it is above 0.
 */
final class SystemStatusData extends Data
{
    /**
     * @param  list<AttentionItemData>  $items  most urgent first
     */
    public function __construct(
        public SystemState $state,
        public int $count,
        public array $items,
    ) {}
}
