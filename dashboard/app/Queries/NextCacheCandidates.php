<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Protocol\V1\BuildSummary;
use App\Data\Protocol\V1\NextBuildInfo;
use App\Data\Services\DatabaseSource;
use App\Enums\ConnectionStyle;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Support\NextCache\NextCache;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which apps get a shared Next.js cache (D155), and the cache an app already
 * has.
 *
 * An app qualifies when its plan or last build says Next.js through the
 * launchroom adapter (Next 15.4 and later: the adapter installs the
 * handlers), and no build reported a cache handler of the app's own. Before
 * any plan there is nothing to go by, so nothing is added.
 */
final class NextCacheCandidates
{
    public static function eligible(ServiceInstance $app): bool
    {
        $app->loadMissing(['service', 'environment']);

        if ($app->service->kind !== ServiceKind::App || $app->environment->kind === EnvironmentKind::Preview) {
            return false;
        }

        return self::eligibleWith($app, Deployment::query()
            ->where('service_instance_id', $app->id)
            ->whereNotNull('plan')
            ->latest('id')
            ->first()?->plan?->summary);
    }

    /**
     * eligible() with the latest build's summary already at hand ($built:
     * the latest deployment with a plan, or null when there is none).
     */
    public static function eligibleWith(ServiceInstance $app, ?BuildSummary $built): bool
    {
        $app->loadMissing(['service', 'environment']);

        if ($app->service->kind !== ServiceKind::App || $app->environment->kind === EnvironmentKind::Preview) {
            return false;
        }

        $next = $built?->next;

        if ($next instanceof NextBuildInfo && $next->cacheHandler && $next->cacheHandlerSource !== 'launchroom') {
            return false;
        }

        if ($next instanceof NextBuildInfo) {
            return true;
        }

        return self::usesAdapter($app->plan?->summary) || self::usesAdapter($built);
    }

    /**
     * The cache service the app's Next.js cache connection points at, if it
     * has one (in any environment: connections belong to the project).
     */
    public static function cacheOf(Service $app): ?Service
    {
        $connection = Connection::query()
            ->where('from_service_id', $app->id)
            ->where('style', ConnectionStyle::NextCache->value)
            ->with('to')
            ->orderBy('id')
            ->first();

        return $connection?->to;
    }

    /** The name of the app's cache when it has one in the app's environment (one query). */
    public static function cacheNameHere(ServiceInstance $app): ?string
    {
        $name = Service::query()
            ->whereIn('id', Connection::query()->select('to_service_id')->where('from_service_id', $app->service_id)->where('style', ConnectionStyle::NextCache->value))
            ->whereHas('instances', static fn (Builder $query): Builder => $query->whereNull('removed_at')->where('environment_id', $app->environment_id))
            ->orderBy('id')
            ->value('name');

        return is_string($name) ? $name : null;
    }

    /** Whether the service is a cache node (Valkey with the cache flavour). */
    public static function isCache(Service $service): bool
    {
        return $service->source instanceof DatabaseSource && $service->source->isCache();
    }

    private static function usesAdapter(?BuildSummary $summary): bool
    {
        if (! $summary instanceof BuildSummary || strtolower((string) $summary->framework) !== 'next') {
            return false;
        }

        foreach ($summary->presets ?? [] as $preset) {
            foreach ($preset->decisions as $decision) {
                if ($decision->id === NextCache::ADAPTER_DECISION) {
                    return true;
                }
            }
        }

        return false;
    }
}
