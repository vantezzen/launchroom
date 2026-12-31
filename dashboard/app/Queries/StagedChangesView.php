<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\StagedChanges\PromotedImageData;
use App\Data\StagedChanges\ShortGapData;
use App\Data\StagedChanges\StagedChangesData;
use App\Data\StagedChanges\StagedServiceData;
use App\Enums\ChangeEffect;
use App\Enums\ConnectionStyle;
use App\Enums\ShortGapPolicy;
use App\Exceptions\UnresolvedReferences;
use App\Models\Environment;
use App\Models\EnvironmentPromotion;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\ConfigAsCode\ManagedPaths;
use App\Services\Deployments\Placer;
use App\Services\Variables\SpecVariableResolver;
use App\Support\Changes\SpecDiff;
use App\Support\NextCache\NextCache;
use App\Support\Variables\ReferenceError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The staged changes pill and review page (docs/06 §4): SpecDiff between the
 * last applied revision and the current intent, grouped by service (services
 * first, by name; environment-level items last).
 */
final readonly class StagedChangesView
{
    public function __construct(
        private CurrentEnvironmentSpec $currentSpec,
        private SpecVariableResolver $resolver,
        private Placer $placer,
    ) {}

    /**
     * How many changes wait in each environment, in a fixed number of
     * queries regardless of how many there are (Needs attention).
     *
     * @param  EloquentCollection<int, Environment>  $environments
     * @return array<int, int> environment id => count
     */
    public function counts(EloquentCollection $environments): array
    {
        $environments->loadMissing('lastAppliedRevision');
        // The newest of an environment wins.
        $promotions = $this->openPromotions()->whereIn('to_environment_id', $environments->modelKeys())->oldest('id')->get()->keyBy('to_environment_id');
        $specs = $this->currentSpec->many($environments);
        $counts = [];

        foreach ($environments as $environment) {
            $current = $specs[$environment->id];
            $counts[$environment->id] = count(SpecDiff::between($environment->lastAppliedRevision?->spec, $current)->items)
                + count($this->promotedImages($promotions->get($environment->id), $current));
        }

        return $counts;
    }

    public function get(Environment $environment, bool $withBlockers = false): StagedChangesData
    {
        $environment->loadMissing(['project', 'lastAppliedRevision']);
        $base = $environment->lastAppliedRevision?->spec;
        $current = $this->currentSpec->get($environment);
        $changes = SpecDiff::between($base, $current);

        /** @var array<string, list<ChangeItem>> $byService */
        $byService = [];
        $other = [];

        foreach ($changes->items as $item) {
            if ($item->serviceId === null) {
                $other[] = $item;
            } else {
                $byService[$item->serviceId][] = $item;
            }
        }

        $groups = [];

        foreach ($byService as $serviceId => $items) {
            $service = $current->service($serviceId) ?? $base?->service($serviceId);
            $groups[] = new StagedServiceData(
                serviceId: $serviceId,
                name: $service->name ?? $serviceId,
                slug: $service?->slug,
                effect: $changes->effectFor($serviceId),
                items: $items,
                note: $this->nextCacheNote($base, $current, $serviceId, $changes->effectFor($serviceId)),
            );
        }

        // Services restarted only through references (no item of their own).
        foreach ($changes->services as $serviceId => $effect) {
            if (! isset($byService[$serviceId]) && $effect !== ChangeEffect::None && ($service = $current->service($serviceId)) instanceof ServiceSpec) {
                $groups[] = new StagedServiceData($serviceId, $service->name, $service->slug, $effect, []);
            }
        }

        usort($groups, static fn (StagedServiceData $a, StagedServiceData $b): int => strcasecmp($a->name, $b->name));

        if ($other !== []) {
            $groups[] = new StagedServiceData(null, 'Environment and shared variables', null, ChangeEffect::None, $other);
        }

        $images = $this->promotedImages($this->openPromotions()->where('to_environment_id', $environment->id)->latest('id')->first(), $current);
        $blockers = $withBlockers ? $this->blockers($environment, $current) : null;
        $blockerScope = $blockers[0]->scope ?? null;

        return new StagedChangesData(
            projectId: $environment->project->public_id,
            projectName: $environment->project->name,
            environmentId: $environment->public_id,
            environmentName: $environment->name,
            count: count($changes->items) + count($images),
            neverDeployed: $base === null,
            revision: $environment->lastAppliedRevision?->number,
            groups: $groups,
            blockers: $blockers === null ? [] : array_map(static fn (ReferenceError $error): string => $error->message(), $blockers),
            canDeploy: Gate::allows('deploy', $environment),
            environmentKind: $environment->kind,
            promotedImages: $images,
            configFile: ManagedPaths::staged($environment, $current, $changes->items),
            shortGaps: $withBlockers ? $this->shortGaps($environment, $current, $groups) : [],
            blockerServiceId: $blockerScope === null ? null : $this->serviceIdBySlug($current, $blockerScope),
        );
    }

    /**
     * Services whose update replaces running copies and fits only when the
     * old copy stops first (docs/04 §8, D118). Services set to Never are
     * left out: their deploy fails with the memory explanation instead.
     *
     * @param  list<StagedServiceData>  $groups
     * @return list<ShortGapData>
     */
    private function shortGaps(Environment $environment, EnvironmentSpec $current, array $groups): array
    {
        $specs = [];

        foreach ($groups as $group) {
            $spec = $group->serviceId === null ? null : $current->service($group->serviceId);

            if ($spec instanceof ServiceSpec && in_array($group->effect, [ChangeEffect::Restart, ChangeEffect::Rebuild], true) && $spec->deploy->shortGap !== ShortGapPolicy::Never) {
                $specs[$spec->instanceId] = $spec;
            }
        }

        if ($specs === []) {
            return [];
        }

        $instances = ServiceInstance::query()
            ->where('environment_id', $environment->id)
            ->whereIn('public_id', array_keys($specs))
            ->whereNotNull('active_deployment_id')
            ->get();
        $gaps = [];

        foreach ($instances as $instance) {
            $spec = $specs[$instance->public_id];
            $serverId = $this->placer->shortGapNeeded($instance, $spec);
            $server = $serverId === null ? null : Server::query()->whereKey($serverId)->first(['id', 'name']);

            if ($server instanceof Server) {
                $gaps[] = new ShortGapData($spec->id, $spec->name, $server->name, $spec->deploy->shortGap === ShortGapPolicy::Allow);
            }
        }

        return $gaps;
    }

    /**
     * @return Builder<EnvironmentPromotion>
     */
    private function openPromotions(): Builder
    {
        return EnvironmentPromotion::query()
            ->whereNull('images_applied_at')
            ->whereRaw("images <> '[]'::jsonb AND images <> '{}'::jsonb")
            ->with('fromEnvironment:id,name');
    }

    /**
     * Commits pinned by "Also promote images" that the next Deploy builds
     * (docs/06 §6.4).
     *
     * @return list<PromotedImageData>
     */
    private function promotedImages(?EnvironmentPromotion $promotion, EnvironmentSpec $current): array
    {
        if (! $promotion instanceof EnvironmentPromotion) {
            return [];
        }

        $images = [];

        foreach ($promotion->images->items() as $serviceId => $pin) {
            $service = $current->service($serviceId);

            if ($service instanceof ServiceSpec) {
                $images[] = new PromotedImageData($serviceId, $service->name, $pin->commitSha, $pin->deployment, $promotion->fromEnvironment->name);
            }
        }

        return $images;
    }

    /**
     * @return list<ReferenceError>
     */
    private function blockers(Environment $environment, EnvironmentSpec $spec): array
    {
        try {
            $this->resolver->resolveAll($environment->project, $spec);
        } catch (UnresolvedReferences $e) {
            return $e->errors;
        }

        return [];
    }

    /**
     * Why a shared Next.js cache (D155) is in the change: the new node, and
     * the app rebuilding for its new cache connection.
     */
    private function nextCacheNote(?EnvironmentSpec $base, EnvironmentSpec $current, string $serviceId, ChangeEffect $effect): ?string
    {
        foreach ($current->connections as $id => $connection) {
            if ($connection->style !== ConnectionStyle::NextCache || isset($base?->connections[$id])) {
                continue;
            }

            if ($connection->toServiceId === $serviceId && $effect === ChangeEffect::New) {
                return NextCache::reason($current->service($connection->fromServiceId)->name ?? 'the app');
            }

            if ($connection->fromServiceId === $serviceId && $effect === ChangeEffect::Rebuild) {
                return NextCache::rebuildReason($current->service($connection->toServiceId)->name ?? 'the cache');
            }
        }

        return null;
    }

    private function serviceIdBySlug(EnvironmentSpec $spec, string $slug): ?string
    {
        foreach ($spec->services as $service) {
            if ($service->slug === $slug) {
                return $service->id;
            }
        }

        return null;
    }
}
