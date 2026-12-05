<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\Data\Api\DeployHookData;
use App\Data\Api\DeployHookTargetData;
use App\Data\Api\ServiceDeployHooksData;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Models\DeployHook;
use App\Models\ServiceInstance;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tokens & CLI → For CI (docs/16 §1.5): the team's deploy hooks and the
 * apps and images a new one can deploy (lasting environments only: a preview
 * comes and goes with its pull request).
 */
final class DeployHooks
{
    /**
     * @return list<DeployHookData>
     */
    public function forTeam(Team $team): array
    {
        return array_values(DeployHook::query()
            ->where('team_id', $team->id)
            ->with(['serviceInstance.service:id,name', 'serviceInstance.environment.project:id,name', 'creator:id,name'])
            ->orderBy('name')
            ->orderByDesc('id')
            ->get()
            ->map(DeployHookData::fromHook(...))
            ->all());
    }

    /**
     * Settings → Deploy of one service instance: its hooks and whether a new
     * one can target it (the same rules as {@see self::targets()}).
     */
    public function forInstance(ServiceInstance $instance, bool $canManage): ?ServiceDeployHooksData
    {
        $instance->loadMissing(['service', 'environment.project']);

        if (! in_array($instance->service->kind, [ServiceKind::App, ServiceKind::Image], true)) {
            return null;
        }

        $unavailable = match (true) {
            $instance->environment->kind === EnvironmentKind::Preview => 'Previews come and go with their pull request, so they get no deploy hooks.',
            $instance->active_deployment_id === null => 'Deploy it once first: a hook redeploys what is already live.',
            default => null,
        };

        return new ServiceDeployHooksData(
            hooks: array_values(DeployHook::query()
                ->where('service_instance_id', $instance->id)
                ->with(['serviceInstance.service:id,name', 'serviceInstance.environment.project:id,name', 'creator:id,name'])
                ->orderBy('name')
                ->orderByDesc('id')
                ->get()
                ->map(DeployHookData::fromHook(...))
                ->all()),
            target: $unavailable === null ? new DeployHookTargetData(
                id: $instance->public_id,
                projectName: $instance->environment->project->name,
                environmentName: $instance->environment->name,
                serviceName: $instance->service->name,
            ) : null,
            unavailable: $unavailable,
            canManage: $canManage,
        );
    }

    /**
     * @return list<DeployHookTargetData>
     */
    public function targets(Team $team): array
    {
        return array_values(ServiceInstance::query()
            ->where('team_id', $team->id)
            ->current()
            ->whereNotNull('active_deployment_id')
            ->whereHas('environment', static fn (Builder $query) => $query->where('kind', '!=', EnvironmentKind::Preview->value))
            ->whereHas('service', static fn (Builder $query) => $query->whereIn('kind', [ServiceKind::App->value, ServiceKind::Image->value]))
            ->with(['service:id,name,kind', 'environment.project:id,name'])
            ->get()
            ->map(static fn (ServiceInstance $instance): DeployHookTargetData => new DeployHookTargetData(
                id: $instance->public_id,
                projectName: $instance->environment->project->name,
                environmentName: $instance->environment->name,
                serviceName: $instance->service->name,
            ))
            ->sortBy(static fn (DeployHookTargetData $target): string => $target->projectName.'/'.$target->environmentName.'/'.$target->serviceName)
            ->all());
    }
}
