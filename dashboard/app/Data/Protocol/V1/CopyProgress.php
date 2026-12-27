<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/** TaskHeartbeat `copy`: how far a running volume_copy is (D170). */
final class CopyProgress extends Data
{
    public function __construct(
        #[Min(0)]
        public int $doneBytes,
        #[Min(0)]
        public int $totalBytes,
    ) {}
}
