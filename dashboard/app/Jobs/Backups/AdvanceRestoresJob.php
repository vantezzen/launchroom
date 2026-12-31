<?php

declare(strict_types=1);

namespace App\Jobs\Backups;

use App\Actions\Backups\AdvanceRestores;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Moves restores forward right after something they wait for happened: a
 * finished safety snapshot, stopped apps, a database that started. The
 * backups tick is the safety net. Every step is idempotent.
 */
#[Backoff([5, 30])]
#[Timeout(120)]
#[Tries(3)]
#[UniqueFor(30)]
final class AdvanceRestoresJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** A step can end before anything reports: how soon the next one is looked at. */
    public const int RECHECK_SECONDS = 5;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'restores';
    }

    public function handle(AdvanceRestores $advance): void
    {
        // A queue that runs jobs at once (sync) can't wait: the tick looks again.
        if ($advance->handle() > 0 && $this->job !== null && $this->job->getConnectionName() !== 'sync') {
            dispatch(new self)->delay(now()->addSeconds(self::RECHECK_SECONDS));
        }
    }
}
