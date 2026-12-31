<?php

declare(strict_types=1);

namespace App\Jobs\Security;

use App\Actions\Security\RequestInventory;
use App\Enums\DeploymentTrigger;
use App\Enums\Security\InventoryStatus;
use App\Models\Deployment;
use App\Models\Security\ImageInventory;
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
 * A deployment went live: make sure its image is inventoried (docs/22
 * §3.1) and re-evaluate the team (a rollback can bring a version back).
 *
 * A scan takes as much CPU as a small build, so an image without an inventory
 * is scanned only once its version has been live for SETTLE_MINUTES, and not
 * at all when another version replaced it by then. Security updates are
 * scanned at once: their result is what the update waits for.
 */
#[Timeout(60)]
#[Tries(3)]
#[Backoff(30)]
#[UniqueFor(600)]
final class RequestInventoryJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const int SETTLE_MINUTES = 10;

    public function __construct(
        public readonly int $deploymentId,
        public readonly bool $settled = true,
    ) {}

    public function uniqueId(): string
    {
        return $this->deploymentId.($this->settled ? ':settled' : '');
    }

    public function handle(RequestInventory $request): void
    {
        $deployment = Deployment::query()->whereKey($this->deploymentId)->first();

        if (! $deployment instanceof Deployment) {
            return;
        }

        if (! $this->settled && $deployment->trigger !== DeploymentTrigger::SecurityUpdate && ! $this->hasInventory($deployment)) {
            dispatch(new self($this->deploymentId))->delay(now()->addMinutes(self::SETTLE_MINUTES));

            return;
        }

        if ($deployment->serviceInstance->active_deployment_id !== $deployment->id) {
            return; // replaced meanwhile
        }

        // Without a scan nothing changes; its result starts the evaluation.
        if ($request->handle($deployment)?->status === InventoryStatus::Ready) {
            dispatch(new EvaluateSecurityFindingsJob($deployment->team_id));
        }
    }

    private function hasInventory(Deployment $deployment): bool
    {
        return ImageInventory::query()
            ->where('team_id', $deployment->team_id)
            ->where('image', $deployment->image)
            ->exists();
    }
}
