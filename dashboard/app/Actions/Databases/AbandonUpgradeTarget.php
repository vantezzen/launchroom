<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\WorkloadRole;
use App\Events\NodeStateInvalidated;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Volumes\VolumeRetirements;
use Illuminate\Database\Eloquent\Collection;

/**
 * Takes away what an upgrade that failed or was cancelled before its switch
 * started (D148): the new version's workload stops at once and its
 * deployment ends; its pending volume is retired for deletion (it only
 * holds a partial copy). The old version was never touched. Inside the
 * caller's transaction.
 */
final readonly class AbandonUpgradeTarget
{
    public function __construct(
        private VolumeRetirements $retirements,
    ) {}

    public function handle(DatabaseUpgradeRun $run): void
    {
        $servers = [];
        $deployment = $run->target_deployment_id === null ? null : Deployment::query()->whereKey($run->target_deployment_id)->lockForUpdate()->first();

        if ($deployment instanceof Deployment && ! $deployment->status->isFinished() && $deployment->status !== DeploymentStatus::Active) {
            $placements = Placement::query()->where('deployment_id', $deployment->id)->get();
            Placement::query()->whereKey($placements->modelKeys())->update(['role' => WorkloadRole::Draining->value, 'drain_until' => now()]);
            $servers = $placements->pluck('server_id')->all();

            if ($deployment->status->canTransitionTo(DeploymentStatus::Cancelled)) {
                $deployment->transitionTo(DeploymentStatus::Cancelled);
            } else {
                $deployment->fail(DeploymentFailureClass::RuntimeError, 'Stopped: the upgrade didn’t finish.');
            }
        }

        $volume = $run->new_volume_id === null ? null : Volume::query()->whereKey($run->new_volume_id)->whereNotNull('pending_at')->first();

        if ($volume instanceof Volume) {
            $instance = ServiceInstance::query()->whereKey($run->service_instance_id)->firstOrFail();
            $this->retirements->retire(new Collection([$instance]), 'upgrade_abandoned', overridden: true, only: [$volume->id], retainUntil: now());
            $volume->delete();
            $servers[] = $volume->server_id;
        }

        NodeStateInvalidated::servers($servers);
    }
}
