<?php

declare(strict_types=1);

namespace App\Contracts\Imports;

use App\Enums\Imports\DiscoveryPhase;

/**
 * Where a reader reports how far discovery got (docs/25 §2.2); the run
 * engine shows it while a source is read.
 */
interface DiscoveryProgress
{
    public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void;
}
