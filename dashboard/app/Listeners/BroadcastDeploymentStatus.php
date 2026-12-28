<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\DeploymentStatus;
use App\Events\Broadcasts\DeploymentUpdated;
use App\Events\CanvasChanged;
use App\Events\DeploymentStatusChanged;
use App\Models\Deployment;
use App\Models\Membership;
use App\Queries\FirstDeployment;
use App\Queries\LiveMoment;

/**
 * Pushes deployment status changes to open dashboards (environment and
 * deployment channels, and the member channel of whoever started it).
 * Every change says whether the canvas shows it on its first deployment
 * card or as "Site is live"; going live also carries the address.
 */
final readonly class BroadcastDeploymentStatus
{
    public function __construct(
        private LiveMoment $moments,
        private FirstDeployment $first,
    ) {}

    public function handle(DeploymentStatusChanged $event): void
    {
        $deployment = Deployment::query()
            ->whereKey($event->deploymentId)
            ->with(['environment:id,public_id,project_id,kind', 'environment.project:id,public_id', 'serviceInstance:id,service_id', 'serviceInstance.service:id,public_id,name'])
            ->first();

        if ($deployment === null) {
            return;
        }

        // Whoever started it follows it on their own channel, on any page.
        $member = $deployment->actor_id === null ? null : Membership::query()
            ->where('team_id', $deployment->team_id)
            ->where('user_id', $deployment->actor_id)
            ->value('public_id');

        // Going live: the address for the toast's Visit, and whether the
        // canvas celebrates it instead (D166).
        $live = $event->to === DeploymentStatus::Active;
        $host = $live ? LiveMoment::address($deployment->serviceInstance, reachable: true) : null;

        broadcast(new DeploymentUpdated(
            $deployment->public_id,
            $deployment->environment->public_id,
            $deployment->serviceInstance->service->public_id,
            $event->to->value,
            statusChanged: true,
            memberId: is_string($member) ? $member : null,
            projectId: $deployment->environment->project->public_id,
            serviceName: $deployment->serviceInstance->service->name,
            commitSha: $deployment->commit_sha,
            url: $host === null ? null : 'https://'.$host,
            liveMoment: $this->first->covers($deployment) || ($live && $this->moments->isMoment($deployment)),
        ));

        // Canvas nodes show the service's deployment status.
        broadcast(new CanvasChanged($deployment->environment->public_id, $deployment->serviceInstance->service->public_id));
    }
}
