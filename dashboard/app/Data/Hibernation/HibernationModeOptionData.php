<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationMode;
use Spatie\LaravelData\Data;

/**
 * One mode card of Settings → Hibernation: whether it can be chosen, why not
 * (a slow start, docs/24 §3.4) and a note (a start that visitors notice).
 */
final class HibernationModeOptionData extends Data
{
    public function __construct(
        public HibernationMode $mode,
        public bool $available,
        public ?string $reason = null,
        public ?string $note = null,
    ) {}
}
