<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Actions\Storage\AdvanceStorageAddressChanges;
use App\Actions\Storage\AdvanceStorageMoves;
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
 * Moves between storages take their next step right after something they
 * wait for happened (D170). While one waits for its server to report, it is
 * looked at again after a few seconds: every second counts while a service
 * is stopped. `launchroom:storage-moves:tick` is the safety net.
 */
#[Backoff([5, 30])]
#[Timeout(120)]
#[Tries(3)]
#[UniqueFor(30)]
final class AdvanceStorageMovesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const int RECHECK_SECONDS = 3;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'storage-moves';
    }

    public function handle(AdvanceStorageMoves $advance, AdvanceStorageAddressChanges $addresses): void
    {
        $waiting = $addresses->handle();

        // A queue that runs jobs at once (sync) can't wait: the tick looks again.
        if (($advance->handle() || $waiting) && $this->job !== null && $this->job->getConnectionName() !== 'sync') {
            dispatch(new self)->delay(now()->addSeconds(self::RECHECK_SECONDS));
        }
    }
}
