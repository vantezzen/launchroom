<?php

declare(strict_types=1);

namespace App\Jobs\Storage;

use App\Actions\Storage\StartFirstStorageTest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/** Tests a new storage once its server reports that it uses it (D170); every report asks again until it worked. */
#[Timeout(60)]
#[Tries(1)]
#[UniqueFor(60)]
final class StartFirstStorageTestJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $storageId,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->storageId;
    }

    public function handle(StartFirstStorageTest $start): void
    {
        $start->handle($this->storageId);
    }
}
