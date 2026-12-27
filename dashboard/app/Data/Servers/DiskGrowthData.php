<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

/** How a disk filled up over the last 30 days and where that leads (D172). */
final class DiskGrowthData extends Data
{
    /**
     * @param  list<DiskGrowthPointData>  $points  oldest first
     */
    public function __construct(
        /** "server-1’s built-in disk", "fast-disk". */
        public string $disk,
        public int $totalMb,
        public array $points,
        /** Null without a day of history. Negative when it shrinks. */
        public ?int $perDayMb,
        /** The service drawn inside the disk's use: the one asked for, the one that grows, or the largest. */
        public ?string $service,
        public ?int $servicePerDayMb,
        /** That service makes up most of the growth. */
        public bool $serviceGrows,
    ) {}
}
