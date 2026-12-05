<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Actions\Imports\AdvanceImportRuns;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;

/**
 * Moves an import run (or every open one) forward right after something
 * it waits for changed, instead of at the next tick (docs/25 §6.2).
 * Idempotent; one queued per run at a time.
 */
#[Tries(3)]
#[Backoff([5, 15])]
#[Timeout(300)]
final class AdvanceImportRunsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?int $runId = null,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->runId === null ? 'all' : (string) $this->runId;
    }

    public function handle(AdvanceImportRuns $runs): void
    {
        $runs->handle($this->runId);
    }
}
