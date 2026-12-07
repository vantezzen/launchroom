<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\DeploymentStatus;
use App\Enums\ServiceKind;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use Illuminate\Database\Eloquent\Builder;

/**
 * Start order of services that start for the first time together (docs/04
 * §8, start order): a service's first rollout waits until the image and app
 * services it connects to (canvas connections, Compose `depends_on`) that are starting
 * for the first time in the same environment are live, so a template part
 * (Supabase's Auth, REST, Storage) doesn't crash-loop against the template's
 * own Postgres image while it still initialises and fail its deployment.
 * Managed databases aren't waited for: their engines start in seconds with
 * a known health check, and apps start beside them as before.
 *
 * Only first starts: once a service ran, its dependencies run too, and a
 * later deploy never waits. A dependency that connects back (a direct
 * cycle) is never waited for, and AdvanceDeployment stops waiting after
 * MAX_WAIT_SECONDS whatever happens, so a longer cycle or a stuck
 * dependency can't hold a rollout for good. A dependency whose deployment
 * failed ends the wait too: the dependent starts and reports its own error.
 */
final readonly class StartOrder
{
    public const int MAX_WAIT_SECONDS = 600;

    /**
     * The name of a service $deployment should wait for before it places
     * anything, or null to roll out now.
     */
    public function waitingFor(Deployment $deployment): ?string
    {
        $instance = $deployment->serviceInstance;

        if ($instance->active_deployment_id !== null) {
            return null;
        }

        $targets = Connection::query()
            ->where('from_service_id', $instance->service_id)
            ->whereNotIn('to_service_id', Connection::query()->select('from_service_id')->where('to_service_id', $instance->service_id))
            ->whereHas('to', static fn (Builder $service): Builder => $service->whereIn('kind', [ServiceKind::Image->value, ServiceKind::App->value]))
            ->pluck('to_service_id')
            ->all();

        if ($targets === []) {
            return null;
        }

        $waiting = Deployment::query()
            ->where('environment_id', $deployment->environment_id)
            ->whereKeyNot($deployment->id)
            ->whereIn('status', DeploymentStatus::values(DeploymentStatus::unfinished()))
            ->whereHas('serviceInstance', /** @param Builder<ServiceInstance> $query */ static function (Builder $query) use ($targets): void {
                $query->whereIn('service_id', $targets)->whereNull('active_deployment_id')->whereNull('stopped_at');
            })
            ->with('serviceInstance.service')
            ->orderBy('id')
            ->first();

        return $waiting?->serviceInstance->service->name;
    }

    /**
     * Unfinished first deployments in $finished's environment whose service
     * connects to its service: they may be waiting for it (rollOut).
     *
     * @return list<int>
     */
    public function dependents(Deployment $finished): array
    {
        $instance = $finished->serviceInstance;
        $from = Connection::query()->where('to_service_id', $instance->service_id)->pluck('from_service_id')->all();

        if ($from === []) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = Deployment::query()
            ->where('environment_id', $finished->environment_id)
            ->where('status', DeploymentStatus::RollingOut->value)
            ->whereHas('serviceInstance', /** @param Builder<ServiceInstance> $query */ static function (Builder $query) use ($from): void {
                $query->whereIn('service_id', $from)->whereNull('active_deployment_id');
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return $ids;
    }
}
