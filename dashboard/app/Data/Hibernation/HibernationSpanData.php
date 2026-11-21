<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use Spatie\LaravelData\Data;

/**
 * One span of the hibernation strip (docs/24 §13.4).
 */
final class HibernationSpanData extends Data
{
    public function __construct(
        public string $from,
        public string $to,
        public bool $asleep,
    ) {}
}
