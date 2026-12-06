<?php

declare(strict_types=1);

namespace App\Services\Deployments;

use App\Data\Services\CronRequest;
use App\Data\Specs\ServiceSpec;
use App\Enums\ServiceKind;
use App\Enums\WorkloadRole;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Scheduling\PlacementFailed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Keeps request-path crons (D139) beside their app. Such a cron runs no
 * container: launchroomd on the app's server requests the path at the
 * app's private address. When the app's serving replicas change servers
 * (a rollout onto another server, a server move, a dead server's replicas
 * moving away), the cron's serving placement moves to one of the app's new
 * servers under a fresh workload id, chosen by the {@see Placer} like a
 * deploy of the cron would. The caller renders the returned servers in the
 * same pass as the app's own change, so the cron never runs on a server
 * where its app no longer serves.
 */
final readonly class RequestCronPlacements
{
    public function __construct(
        private Placer $placer,
    ) {}

    /**
     * Whether $placement belongs to a request-path cron.
     */
    public static function requestsPath(Placement $placement): bool
    {
        return self::spec($placement) instanceof ServiceSpec;
    }

    /**
     * Moves the request-path crons of the apps behind $appInstanceIds to
     * where those apps serve now.
     *
     * @param  list<int>  $appInstanceIds
     * @return list<int> the servers the crons left and went to (to render)
     */
    public function follow(array $appInstanceIds): array
    {
        if ($appInstanceIds === []) {
            return [];
        }

        $apps = ServiceInstance::query()->whereKey($appInstanceIds)->get(['id', 'service_id', 'environment_id']);
        $touched = [];

        foreach ($apps as $app) {
            $serving = Placement::query()
                ->where('service_instance_id', $app->id)
                ->where('role', WorkloadRole::Serving->value)
                ->distinct()
                ->pluck('server_id')
                ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
                ->all();

            if ($serving === []) {
                // Stopped or not deployed: there is nothing to follow.
                continue;
            }

            $crons = Placement::query()
                ->where('role', WorkloadRole::Serving->value)
                ->whereNotIn('server_id', $serving)
                ->whereHas('serviceInstance', static fn (Builder $query): Builder => $query
                    ->where('environment_id', $app->environment_id)
                    ->whereHas('service', static fn (Builder $service): Builder => $service->where('parent_service_id', $app->service_id)->where('kind', ServiceKind::Cron->value)))
                ->with(['deployment.revision', 'serviceInstance.service', 'serviceInstance.environment', 'serviceInstance.volumes'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($crons as $placement) {
                $spec = self::spec($placement);

                if (! $spec instanceof ServiceSpec) {
                    continue;
                }

                try {
                    $target = $this->placer->plan($placement->deployment, $spec, 1)->serverIds[0] ?? null;
                } catch (PlacementFailed $e) {
                    Log::warning('A request-path cron could not follow its app to another server.', ['workload' => $placement->workload_id, 'reason' => $e->getMessage()]);

                    continue;
                }

                if ($target === null || $target === $placement->server_id) {
                    continue;
                }

                RetiredWorkloads::remember([$placement]);
                $placement->delete();
                $this->placer->createPlacement($placement->deployment, $spec, $placement->slot, $target);

                $touched[] = $placement->server_id;
                $touched[] = $target;
            }
        }

        return array_values(array_unique($touched));
    }

    private static function spec(Placement $placement): ?ServiceSpec
    {
        $spec = $placement->deployment->revision?->spec->service($placement->serviceInstance->service->public_id);

        return $spec !== null && $spec->kind === ServiceKind::Cron && $spec->deploy->schedule?->request instanceof CronRequest ? $spec : null;
    }
}
