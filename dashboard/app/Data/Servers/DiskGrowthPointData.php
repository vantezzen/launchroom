<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

final class DiskGrowthPointData extends Data
{
    public function __construct(
        public string $at,
        public int $usedMb,
        /** The named service's part of it; null before its size was recorded. */
        public ?int $serviceMb,
    ) {}
}
