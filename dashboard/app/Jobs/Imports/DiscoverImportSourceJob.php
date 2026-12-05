<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Actions\Imports\DiscoverImportSource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;

/**
 * Reads a run's source (docs/25 §2.2) on the long lane: a large account
 * takes minutes. One per run at a time; a rate limit ends it with a
 * checkpoint and a later job continues (the imports tick dispatches one
 * again when it went missing).
 */
#[Tries(1)]
#[Timeout(1800)]
#[UniqueFor(1900)]
final class DiscoverImportSourceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $runId,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(DiscoverImportSource $discover): void
    {
        $discover->handle($this->runId);
    }
}
