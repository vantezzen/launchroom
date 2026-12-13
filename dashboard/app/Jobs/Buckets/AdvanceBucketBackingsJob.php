<?php

declare(strict_types=1);

namespace App\Jobs\Buckets;

use App\Actions\Buckets\AdvanceBucketBackings;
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
 * Moves copies of Bucket service files along right after a copy task or
 * the bucket's deploy finished (D150); the transfers tick is the safety
 * net. Every step is idempotent.
 */
#[Backoff([5, 30])]
#[Timeout(120)]
#[Tries(3)]
#[UniqueFor(30)]
final class AdvanceBucketBackingsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'bucket-backings';
    }

    public function handle(AdvanceBucketBackings $advance): void
    {
        $advance->handle();
    }
}
