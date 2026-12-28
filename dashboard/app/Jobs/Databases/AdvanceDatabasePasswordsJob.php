<?php

declare(strict_types=1);

namespace App\Jobs\Databases;

use App\Actions\Databases\AdvanceDatabasePasswords;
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
 * Moves password changes of databases forward right after something they wait
 * for happened (D180). While a run waits for a server or a restart
 * it looks again after a few seconds; the transfers
 * tick is the safety net. Every step is idempotent.
 */
#[Backoff([5, 30])]
#[Timeout(120)]
#[Tries(3)]
#[UniqueFor(30)]
final class AdvanceDatabasePasswordsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** How soon a run that waits for reports is looked at again. */
    public const int RECHECK_SECONDS = 5;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'database-passwords';
    }

    public function handle(AdvanceDatabasePasswords $advance): void
    {
        // A queue that runs jobs at once (sync) can't wait: the tick looks again.
        if ($advance->handle() && $this->job !== null && $this->job->getConnectionName() !== 'sync') {
            dispatch(new self)->delay(now()->addSeconds(self::RECHECK_SECONDS));
        }
    }
}
