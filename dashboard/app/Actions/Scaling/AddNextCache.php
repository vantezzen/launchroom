<?php

declare(strict_types=1);

namespace App\Actions\Scaling;

use App\Actions\Connections\CreateConnection;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Services\CreateServiceData;
use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\ServiceKind;
use App\Events\CanvasChanged;
use App\Models\CanvasLayout;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\NextCacheCandidates;
use App\Services\Projects\ServiceProvisioner;
use Illuminate\Support\Facades\DB;

/**
 * The shared Next.js cache (D155): when a Next.js app goes above one
 * replica, its staged change also adds a Valkey cache node ("<app> cache",
 * the cache flavour: 64 MB, LRU eviction, nothing on disk) connected with
 * the `next-cache` style. Both are ordinary staged rows: Review & apply
 * shows them with the reason, Discard drops them.
 *
 * Idempotent: an app that already has a Next.js cache connection gets
 * nothing new; when its cache isn't in this environment yet, the same node
 * is added here (the connection belongs to the project). Nothing is removed
 * when the replicas go back to one.
 */
final readonly class AddNextCache
{
    public function __construct(
        private CreateService $createService,
        private CreateConnection $createConnection,
        private ServiceProvisioner $provisioner,
        private DatabaseEngines $engines,
    ) {}

    public function handle(ServiceInstance $app, ?User $user = null): ?Service
    {
        return DB::transaction(function () use ($app, $user): ?Service {
            $app->loadMissing(['service.project', 'environment']);
            $service = $app->service;
            $environment = $app->environment;

            if ($app->scaling->replicas <= 1 || ! NextCacheCandidates::eligible($app)) {
                return null;
            }

            $actor = $user instanceof User ? AuditActor::user($user) : AuditActor::system();
            $cache = NextCacheCandidates::cacheOf($service);

            if ($cache instanceof Service) {
                $here = ServiceInstance::query()->current()->where('service_id', $cache->id)->where('environment_id', $environment->id)->exists();

                if (! $here) {
                    $environment->setRelation('project', $service->project);
                    $this->provisioner->provision($cache, $environment, actor: $user);
                    $this->place($app, $cache);
                    CanvasChanged::forProject($service->project_id);
                }

                return $cache;
            }

            $cache = $this->createService->handle($service->project, CreateServiceData::from([
                'name' => "{$service->name} cache",
                'kind' => ServiceKind::Database,
                'source' => new DatabaseSource(DatabaseEngine::Valkey, $this->engines->for(DatabaseEngine::Valkey)->defaultVersion(), DatabaseFlavour::Cache),
                'icon' => 'valkey',
            ]), $user, $actor, $environment);

            $this->createConnection->handle($service, $cache, ConnectionMode::Private, ConnectionStyle::NextCache, $user, $actor);
            $this->place($app, $cache);
            event(new CanvasChanged($environment->public_id, $cache->public_id));

            return $cache;
        });
    }

    /** Puts the node beside the app on this environment's canvas (when the app has a position). */
    private function place(ServiceInstance $app, Service $cache): void
    {
        $layout = CanvasLayout::query()->where('environment_id', $app->environment_id)->lockForUpdate()->first();
        /** @var array<string, array{x: float|int, y: float|int}> $positions */
        $positions = $layout->positions ?? [];
        $at = $positions[$app->service->public_id] ?? null;

        if (! $layout instanceof CanvasLayout || $at === null || isset($positions[$cache->public_id])) {
            return;
        }

        $layout->positions = [...$positions, $cache->public_id => ['x' => $at['x'] + 460, 'y' => $at['y']]];
        $layout->save();
    }
}
