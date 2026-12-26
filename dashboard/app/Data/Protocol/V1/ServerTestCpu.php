<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * The CPU part of a server test (protocol ServerTestCPU): DEFLATE
 * compression in MB of input per second on one core and on all cores, how
 * much the one-core rate varied, and the steal during the all-core phase.
 */
final class ServerTestCpu extends Data
{
    public function __construct(
        #[Min(1), Max(1024)]
        public int $cores,
        #[Min(0)]
        public float $singleMbps,
        #[Min(0)]
        public float $allMbps,
        #[Min(0), Max(100)]
        public float $singleSpreadPct = 0,
        #[Min(0), Max(100)]
        public ?float $stealPct = null,
    ) {}
}
