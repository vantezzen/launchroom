<?php

declare(strict_types=1);

namespace App\Queries\Metrics;

use App\Data\Metrics\ConnectionUsageData;
use App\Data\Services\DatabaseSource;
use App\Enums\DaemonFeature;
use App\Enums\ServiceKind;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Services\Backups\DatabaseWorkloads;
use App\Support\Metrics\Cast;
use App\Support\Metrics\MetricWindow;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Open and allowed connections of managed Postgres, MySQL and MariaDB
 * databases (D180, docs/15 §1): the most per bucket, an average would hide
 * the minute in which apps were refused.
 */
final class ConnectionMetrics
{
    /** A sample older than this isn't what is open now. */
    private const int CURRENT_MINUTES = 5;

    /**
     * @param  list<int>  $instanceIds
     * @return array<int, array{used: array<int, float|null>, peak: int|null, current: int|null, limit: int|null, updateServer: string|null}> by service_instances.id
     */
    public static function forInstances(array $instanceIds, MetricWindow $window): array
    {
        $databases = $instanceIds === [] ? [] : ServiceInstance::query()
            ->whereKey($instanceIds)
            ->whereHas('service', static fn (Builder $service) => $service->where('kind', ServiceKind::Database->value))
            ->with('service')
            ->get()
            ->filter(static fn (ServiceInstance $instance): bool => ($source = $instance->databaseSource()) instanceof DatabaseSource && $source->engine->reportsConnections())
            ->all();

        if ($databases === []) {
            return [];
        }

        $out = [];

        foreach ($databases as $instance) {
            $placement = DatabaseWorkloads::servingPlacement($instance);
            $out[$instance->id] = [
                'used' => $window->empty(),
                'peak' => null,
                'current' => null,
                'limit' => null,
                'updateServer' => $placement instanceof Placement && ! $placement->server->supportsDaemonFeature(DaemonFeature::DbConnections) ? $placement->server->name : null,
            ];
        }

        $samples = DB::table('workload_metric_samples')
            ->whereIn('service_instance_id', array_keys($out))
            ->whereNotNull('connections')
            ->where('resolution', $window->resolution())
            ->where('at', '>=', $window->from());

        foreach ((clone $samples)->selectRaw('service_instance_id as k, '.MetricWindow::BUCKET_SQL.', max(connections) as used', $window->bucketBinding())->groupBy('k', 'b')->get() as $row) {
            $index = $window->index($row->b ?? null);
            $id = Cast::id($row->k ?? null);

            if ($index !== null && isset($out[$id])) {
                $used = Cast::id($row->used ?? null);
                $out[$id]['used'][$index] = (float) $used;
                $out[$id]['peak'] = max($out[$id]['peak'] ?? 0, $used);
            }
        }

        $newest = DB::table('workload_metric_samples')
            ->whereIn('service_instance_id', array_keys($out))
            ->whereNotNull('connections')
            ->where('at', '>=', $window->from())
            ->orderBy('service_instance_id')
            ->orderByDesc('at')
            ->selectRaw('distinct on (service_instance_id) service_instance_id, at >= ? as fresh, connections, max_connections', [$window->now->subMinutes(self::CURRENT_MINUTES)->toIso8601String()])
            ->get();

        foreach ($newest as $row) {
            $id = Cast::id($row->service_instance_id ?? null);

            if (! isset($out[$id])) {
                continue;
            }

            $out[$id]['limit'] = Cast::int($row->max_connections ?? null);
            $out[$id]['current'] = ($row->fresh ?? false) === true ? Cast::int($row->connections ?? null) : null;
        }

        return $out;
    }

    /**
     * @param  array{used: array<int, float|null>, peak: int|null, current: int|null, limit: int|null, updateServer: string|null}|null  $usage
     */
    public static function data(?array $usage, int $count): ?ConnectionUsageData
    {
        return $usage === null ? null : new ConnectionUsageData(MetricWindow::finish($usage['used'], $count), $usage['peak'], $usage['current'], $usage['limit'], $usage['updateServer']);
    }
}
