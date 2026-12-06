<?php

declare(strict_types=1);

namespace App\Jobs\Security;

use App\Actions\Security\FinishSecurityPatches;
use App\Models\Deployment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A deployment that carries security patches finished, failed or was
 * replaced: close its patch rows (D140). Idempotent; the minute sweep
 * (`launchroom:security:updates`) catches what this misses, and closes
 * rows of a deployment in probation once probation ends.
 */
#[Timeout(60)]
#[Tries(3)]
#[Backoff(30)]
final class FinishSecurityPatchesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $deploymentId,
    ) {}

    public function handle(FinishSecurityPatches $finish): void
    {
        $deployment = Deployment::query()->whereKey($this->deploymentId)->first();

        if ($deployment instanceof Deployment) {
            $finish->handle($deployment);
        }
    }
}
