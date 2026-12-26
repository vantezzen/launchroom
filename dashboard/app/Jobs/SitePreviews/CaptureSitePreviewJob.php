<?php

declare(strict_types=1);

namespace App\Jobs\SitePreviews;

use App\Actions\SitePreviews\StartSitePreview;
use App\Models\Deployment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Starts a live deployment's site preview a minute after it went live
 * (D166). Idempotent: a deployment with a preview row, no longer live or
 * with the setting off is a no-op.
 */
#[Timeout(30)]
#[Tries(1)]
#[UniqueFor(600)]
final class CaptureSitePreviewJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public readonly int $deploymentId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->deploymentId;
    }

    public function handle(StartSitePreview $start): void
    {
        $deployment = Deployment::query()->whereKey($this->deploymentId)->first();

        if ($deployment instanceof Deployment) {
            $start->handle($deployment);
        }
    }
}
