<?php

declare(strict_types=1);

namespace App\Queries\Metrics;

use App\Enums\MetricRange;
use App\Queries\RequestMetrics;
use App\Support\Metrics\Cast;
use App\Support\Metrics\MetricWindow;
use App\Support\Metrics\RequestStats;
use App\Support\Scaling\ReplicaHint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The metrics the CPU-bound hint reads (D153, docs/15 §2.5): the last hour
 * of 1-minute usage samples of a service instance's replicas, its requests
 * through RequestMetrics folded into 5-minute buckets, and a server's
 * average CPU. Callers pass ids they resolved themselves.
 */
final readonly class ReplicaHintMetrics
{
    public function __construct(
        private RequestMetrics $requests = new RequestMetrics,
    ) {}

    /**
     * Average CPU (cores) per replica-minute over the hour, per instance
     * with samples: the evaluator's cheap first pass.
     *
     * @return array<int, float>
     */
    public function averageCores(CarbonImmutable $now): array
    {
        /** @var array<int, float> */
        return DB::table('workload_metric_samples')
            ->where('resolution', 1)
            ->where('at', '>=', $now->subMinutes(ReplicaHint::WINDOW_MINUTES))
            ->whereNotNull('cpu_cores')
            ->groupBy('service_instance_id')
            ->selectRaw('service_instance_id, avg(cpu_cores) as cores')
            ->pluck('cores', 'service_instance_id')
            ->map(static fn (mixed $cores): float => Cast::float($cores) ?? 0.0)
            ->all();
    }

    /**
     * One entry per minute with samples, oldest first.
     *
     * @return list<array{cpuCores: float, memMb: int|null, replicas: int}>
     */
    public function minutes(int $instanceId, CarbonImmutable $now): array
    {
        return array_values(DB::table('workload_metric_samples')
            ->where('service_instance_id', $instanceId)
            ->where('resolution', 1)
            ->where('at', '>=', $now->subMinutes(ReplicaHint::WINDOW_MINUTES))
            ->whereNotNull('cpu_cores')
            ->groupBy('at')
            ->orderBy('at')
            ->selectRaw('at, sum(cpu_cores) as cpu, max(mem_mb) as mem, count(*) as replicas')
            ->get()
            ->map(static fn (object $row): array => [
                'cpuCores' => Cast::float($row->cpu ?? null) ?? 0.0,
                'memMb' => Cast::int($row->mem ?? null),
                'replicas' => Cast::int($row->replicas ?? null) ?? 0,
            ])
            ->all());
    }

    /**
     * Requests and summed latency histograms in 5-minute buckets.
     *
     * @return list<array{requests: int, latency: list<int>|null}>
     */
    public function buckets(int $instanceId, CarbonImmutable $now): array
    {
        $window = new MetricWindow(MetricRange::Hour, $now);
        $minutes = $this->requests->buckets(['instances' => [$instanceId]], $window, false)[0] ?? [];
        $buckets = [];

        foreach ($minutes as $i => $agg) {
            $b = intdiv($i, ReplicaHint::BUCKET_MINUTES);
            $buckets[$b] ??= ['requests' => 0, 'latency' => null];
            $buckets[$b]['requests'] += $agg['requests'];
            $buckets[$b]['latency'] = RequestStats::add($buckets[$b]['latency'], $agg['latency']);
        }

        ksort($buckets);

        return array_values($buckets);
    }

    /** A server's average CPU (%) over the hour; null without samples. */
    public function serverCpuPct(int $serverId, CarbonImmutable $now): ?float
    {
        return Cast::float(DB::table('server_metric_samples')
            ->where('server_id', $serverId)
            ->where('resolution', 1)
            ->where('at', '>=', $now->subMinutes(ReplicaHint::WINDOW_MINUTES))
            ->avg('cpu_pct'));
    }
}
