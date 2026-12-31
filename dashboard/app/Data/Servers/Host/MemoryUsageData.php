<?php

declare(strict_types=1);

namespace App\Data\Servers\Host;

use Spatie\LaravelData\Data;

/** Total memory, MemAvailable (the page cache counts as free) and free swap. */
final class MemoryUsageData extends Data
{
    public function __construct(
        public int $totalMb,
        public int $availableMb,
        /** Free swap; 0 without swap or from a server that doesn't report it yet. */
        public int $swapFreeMb = 0,
        /** When it was read (with every report); null from a server that reports only the snapshot's time. */
        public ?string $measuredAt = null,
    ) {}

    /**
     * What new services may use (D72, D189): the memory that is free, and
     * with swap half of what is free there, at most a quarter of the
     * memory. Idle processes move to swap, so a small server has more room
     * than its free memory says; an app that worked in swap would be slow.
     */
    public function roomMb(): int
    {
        return $this->availableMb + min(intdiv(max(0, $this->swapFreeMb), 2), intdiv(max(0, $this->totalMb), 4));
    }
}
