<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * Whether a planned project fits a server (docs/25 §3.7): what it needs
 * (memory for its replicas, disk for its data plus a margin, the platform
 * its images need) and the server that has room, or why none has.
 */
final class PlanFit extends Data
{
    /**
     * @param  list<string>  $problems  one sentence each, with both numbers
     */
    public function __construct(
        public int $memoryMb,
        public int $diskMb,
        public ?string $platform = null,
        public ?string $serverId = null,
        public ?string $serverName = null,
        public bool $fits = true,
        public array $problems = [],
    ) {}
}
