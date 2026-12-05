<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Imports\DiscoveryProgress;
use App\Enums\Imports\DiscoveryPhase;
use App\Events\Broadcasts\ImportChanged;
use App\Models\Imports\ImportRun;

/**
 * Where a reader's progress goes while a run discovers its source
 * (`import_runs.discovery`, docs/25 §2.2): saved and nudged at most every
 * two seconds, and always when the phase changes.
 */
final class RunDiscoveryProgress implements DiscoveryProgress
{
    private const float EVERY_SECONDS = 2.0;

    private ?float $savedAt = null;

    private ?DiscoveryPhase $phase = null;

    public function __construct(
        private readonly ImportRun $run,
    ) {}

    public function report(DiscoveryPhase $phase, int $done, ?int $total = null): void
    {
        $now = microtime(true);

        if ($phase === $this->phase && $this->savedAt !== null && $now - $this->savedAt < self::EVERY_SECONDS) {
            return;
        }

        $this->phase = $phase;
        $this->savedAt = $now;
        $this->run->forceFill(['discovery' => ['phase' => $phase->value, 'done' => max(0, $done), 'total' => $total]])->save();
        ImportChanged::about($this->run);
    }
}
