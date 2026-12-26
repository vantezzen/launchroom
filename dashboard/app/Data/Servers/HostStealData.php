<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

/**
 * How much of a server's CPU other customers of its host take (CPU steal,
 * D168, docs/15 §2.6), from the last hour of per-minute samples.
 * `reported` is false for servers without daemon feature `hostSteal` (their
 * steal is unknown, not zero). `sustained`: the hour averaged at least the
 * threshold of the HostSteal query (10 %); the server page shows a notice
 * then. `line` is the one calm sentence for overviews
 * ("Gets its full CPU"), null while unknown.
 */
final class HostStealData extends Data
{
    public function __construct(
        public string $serverId,
        public bool $reported,
        public ?float $stealPct,
        public ?float $iowaitPct,
        public int $minutes,
        public bool $sustained,
        public ?string $line,
    ) {}
}
