<?php

declare(strict_types=1);

namespace App\Data\Previews;

use App\Enums\Hibernation\HibernationState;
use Spatie\LaravelData\Data;

/**
 * A preview's hibernation on the previews list (docs/24 §13.2): its state,
 * the memory it frees, and Wake now.
 */
final class PreviewHibernationData extends Data
{
    public function __construct(
        public HibernationState $state,
        public string $since,
        public int $freedMb,
        /** The last wake was refused for memory: "Wake anyway". */
        public bool $refused,
        public string $wakeUrl,
    ) {}
}
