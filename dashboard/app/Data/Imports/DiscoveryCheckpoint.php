<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * Where a paused discovery continues (docs/25 §2.2): the reader's own
 * state (what it read so far, as refs only; the values stay in the run's
 * vault) and how far it got. Stored sealed with the vault.
 */
final class DiscoveryCheckpoint extends Data
{
    /**
     * @param  array<string, mixed>  $state
     */
    public function __construct(
        public array $state,
        public int $done = 0,
        public ?int $total = null,
    ) {}
}
