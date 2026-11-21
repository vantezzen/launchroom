<?php

declare(strict_types=1);

namespace App\Data\Traces;

use App\Enums\Traces\TraceWake;
use Spatie\LaravelData\Data;

/**
 * What the hibernation module did with a traced request (docs/23 tag 0x12,
 * docs/24 §6.4) and how long it held it.
 */
final class TraceWakeData extends Data
{
    public function __construct(
        public TraceWake $outcome,
        public int $ms,
    ) {}
}
