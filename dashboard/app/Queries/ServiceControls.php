<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Canvas\ServiceControlsData;
use App\Data\Hibernation\HibernationControlsData;
use App\Data\Specs\EnvironmentSpec;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Storage\StorageState;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\Hibernation\HibernationGroup;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Storage\StorageStatuses;
use App\Support\Storage\StorageWords;
use Illuminate\Support\Facades\Gate;

/**
 * The service panel header's actions for one viewer (D68, docs/08 §13).
 */
final readonly class ServiceControls
{
    public function __construct(
        private StagedForService $staged,
    ) {}

    /**
     * @param  EnvironmentSpec|null  $current  the environment's current spec, when the caller already built it
     */
    public function for(ServiceInstance $instance, User $user, ?EnvironmentSpec $current = null): ServiceControlsData
    {
        $instance->loadMissing(['service', 'environment']);
        $service = $instance->service;
        $stoppedBy = $instance->stopped_by_id === null ? null : User::query()->whereKey($instance->stopped_by_id)->value('name');

        return new ServiceControlsData(
            canControl: $instance->removed_at === null && Gate::forUser($user)->allows('deploy', $instance->environment),
            running: $instance->active_deployment_id !== null,
            stopped: $instance->stopped_at !== null,
            stoppedAt: $instance->stopped_at,
            stoppedBy: is_string($stoppedBy) ? $stoppedBy : null,
            versioned: $service->kind->deploysNewVersions(),
            staged: $this->staged->has($instance, $current),
            deploying: Deployment::query()->where('service_instance_id', $instance->id)->unfinished()->exists(),
            processes: $service->kind->deploysNewVersions() ? ServiceProcesses::of($instance)->count() : 0,
            dependents: Connection::query()->where('to_service_id', $service->id)->count(),
            hibernation: $this->hibernation($instance),
            stopWaits: $this->stopWaits($instance),
        );
    }

    /** A container that waits for a network storage can't be stopped until it answers again (D170). */
    private function stopWaits(ServiceInstance $instance): ?string
    {
        $waiting = StorageStatuses::waiting([$instance->id])[$instance->id] ?? null;

        return $waiting?->network === true && $waiting->state === StorageState::Missing ? StorageWords::stopWaits($waiting->name) : null;
    }

    private function hibernation(ServiceInstance $instance): ?HibernationControlsData
    {
        $environment = $instance->environment;
        $preview = $environment->kind === EnvironmentKind::Preview;
        $group = HibernationGroup::query()->where('team_id', $instance->team_id)->where('key', $preview ? $environment->public_id : $instance->public_id)->first();

        if (! $group instanceof HibernationGroup) {
            return null;
        }

        $environment->loadMissing('project');
        $route = ['project' => $environment->project->public_id, 'environment' => $environment->public_id, 'service' => $instance->service->public_id];
        $blocked = $group->state === HibernationState::Awake && $group->hold instanceof HibernationHold && $group->hold->blocksManualHibernation()
            ? $group->hold->text($preview ? 'this preview' : $instance->service->name)
            : null;

        return new HibernationControlsData(
            state: $group->state,
            hibernateBlocked: $blocked,
            wakeUrl: route('hibernation.services.wake', $route, false),
            hibernateUrl: route('hibernation.services.hibernate', $route, false),
            preview: $preview,
        );
    }
}
