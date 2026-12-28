<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Canvas\EnvironmentLiveStatusData;
use App\Data\Canvas\NodeStatusData;
use App\Data\Canvas\ServiceLiveStatusData;
use App\Enums\NodeStatusReason;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Support\Canvas\ServiceProblems;

/**
 * An environment's live status (D108, docs/08 §23): the shell prop
 * `liveStatus` and `projects.live-status`, from the one status loader.
 */
final readonly class EnvironmentLiveStatus
{
    public function __construct(private ServiceStatusIndex $statuses, private SettingsUndo $undo) {}

    public function for(Environment $environment): EnvironmentLiveStatusData
    {
        // Before reading: whatever committed before this moment is in it.
        $version = (int) floor(microtime(true) * 1_000_000);
        $environment->loadMissing('project');
        $entries = $this->statuses->in([$environment->id])[$environment->id] ?? [];
        $services = [];

        foreach ($entries as $entry) {
            $service = $entry['instance']->service;
            $services[] = new ServiceLiveStatusData(
                serviceId: $service->public_id,
                name: $entry['name'],
                logo: $entry['logo'],
                status: $entry['status'],
                problem: ServiceProblems::for($environment->project->public_id, $environment->public_id, $service->public_id, $entry['name'], $entry['status']),
                canUndo: $this->canUndo($entry['instance'], $entry['status']),
            );
        }

        return new EnvironmentLiveStatusData($environment->public_id, $version, EnvironmentStatuses::healthOf($entries), $services);
    }

    private function canUndo(ServiceInstance $instance, NodeStatusData $status): bool
    {
        if ($status->reason !== NodeStatusReason::LastDeployFailed || $status->deploymentId === null) {
            return false;
        }

        $failed = Deployment::query()->where('service_instance_id', $instance->id)->where('public_id', $status->deploymentId)->first();

        return $failed instanceof Deployment && $this->undo->mayOffer($failed);
    }
}
