<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\Servers\HardeningState;
use Spatie\LaravelData\Data;

/**
 * Overview → Server summary: the server's basic hardening (D164), worded for
 * the page. A measure is null when launchroomd reported nothing about it.
 */
final class ServerHardeningData extends Data
{
    public function __construct(
        public ?HardeningState $securityUpdates,
        public ?HardeningState $fail2ban,
        public string $value,
        public ?string $detail = null,
    ) {}
}
