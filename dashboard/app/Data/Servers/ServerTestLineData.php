<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\HealthCheckState;
use Spatie\LaravelData\Data;

/**
 * One measurement of a server test in plain words: what was measured, the
 * number, and a sentence comparing it with the reference (D168).
 */
final class ServerTestLineData extends Data
{
    public function __construct(
        public string $key,
        public string $label,
        public string $value,
        public HealthCheckState $state,
        public string $detail,
    ) {}
}
