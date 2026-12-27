<?php

declare(strict_types=1);

namespace App\Support\Scaling;

use App\Enums\Scaling\ReplicaHintRefusal;
use App\Enums\ServiceKind;
use App\Support\Metrics\RequestStats;

/**
 * "This service is CPU-bound, add a replica" (D153, docs/15 §2.5): pure
 * and deterministic over one hour of metrics. Conservative on purpose: it
 * only speaks when every sign points the same way, because a wrong hint
 * costs memory and trust while a missed one costs nothing new.
 *
 * It holds when all of these are true:
 *  1. the service answers requests (app or image), has no volume, isn't a
 *     database or an SQLite app, Settings → Scaling has no warning about
 *     running it more than once, and runs 1 to 63 replicas;
 *  2. at least 45 of the last 60 minutes have usage samples;
 *  3. its replicas were busy: in at least 75 % of those minutes the average
 *     replica used 85 % or more of what one replica may use (its CPU limit,
 *     or its server's cores when those are fewer), and 80 % on average;
 *  4. it isn't memory-bound: the highest replica stayed under 85 % of its
 *     memory limit on average;
 *  5. latency followed load: at least 6 of the hour's 5-minute buckets
 *     had 50 requests or more; sorted by requests, the busier half had at
 *     least 20 % more requests than the quieter half, and its p95 was at
 *     least 25 % and 20 ms slower;
 *  6. one more replica fits: the scheduler finds a server with the memory,
 *     and that server had at least min(CPU limit, 1) cores idle on average.
 */
final class ReplicaHint
{
    public const int WINDOW_MINUTES = 60;

    public const int MIN_MINUTES = 45;

    public const int BUSY_PCT = 85;

    public const float BUSY_SHARE = 0.75;

    public const int MIN_AVERAGE_PCT = 80;

    public const int MEMORY_BOUND_PCT = 85;

    public const int BUCKET_MINUTES = 5;

    /** The same floor as App\Queries\RequestMetrics::MIN_REQUESTS (D125). */
    public const int MIN_BUCKET_REQUESTS = 50;

    public const int MIN_BUCKETS = 6;

    public const float LOAD_RATIO = 1.2;

    public const float LATENCY_RATIO = 1.25;

    public const int LATENCY_MIN_RISE_MS = 20;

    public const int MAX_REPLICAS = 64;

    /** How long the hint must hold before Needs attention lists it. */
    public const int SUSTAINED_HOURS = 24;

    /** A dismissed hint stays hidden this long. */
    public const int DISMISSED_DAYS = 30;

    public static function evaluate(ReplicaHintInput $input): ReplicaHintVerdict
    {
        $refusal = self::refusalByKind($input);

        if ($refusal instanceof ReplicaHintRefusal) {
            return ReplicaHintVerdict::refused($refusal);
        }

        $minutes = array_values(array_filter($input->minutes, static fn (array $m): bool => $m['replicas'] > 0));

        if (count($minutes) < self::MIN_MINUTES) {
            return ReplicaHintVerdict::refused(ReplicaHintRefusal::NotEnoughData);
        }

        $capacity = $input->serverCores === null ? $input->cpuLimit : min($input->cpuLimit, (float) $input->serverCores);

        if ($capacity <= 0) {
            return ReplicaHintVerdict::refused(ReplicaHintRefusal::NotEnoughData);
        }

        $busy = 0;
        $sum = 0.0;

        foreach ($minutes as $minute) {
            $pct = $minute['cpuCores'] / $minute['replicas'] / $capacity * 100;
            $sum += $pct;
            $busy += $pct >= self::BUSY_PCT ? 1 : 0;
        }

        $cpuPct = (int) round($sum / count($minutes));

        if ($busy < self::BUSY_SHARE * count($minutes) || $cpuPct < self::MIN_AVERAGE_PCT) {
            return new ReplicaHintVerdict(ReplicaHintRefusal::CpuNotHigh, cpuPct: $cpuPct);
        }

        $memory = array_values(array_filter(array_map(static fn (array $m): ?int => $m['memMb'], $minutes), is_int(...)));
        $memoryPct = $memory === [] || $input->memoryLimitMb <= 0 ? null : (int) round(array_sum($memory) / count($memory) / $input->memoryLimitMb * 100);

        if ($memoryPct !== null && $memoryPct >= self::MEMORY_BOUND_PCT) {
            return new ReplicaHintVerdict(ReplicaHintRefusal::MemoryBound, cpuPct: $cpuPct, memoryPct: $memoryPct);
        }

        $total = array_sum(array_map(static fn (array $b): int => $b['requests'], $input->buckets));
        $perMinute = (int) round($total / self::WINDOW_MINUTES);
        $counted = array_values(array_filter($input->buckets, static fn (array $b): bool => $b['requests'] >= self::MIN_BUCKET_REQUESTS && $b['latency'] !== null));

        if (count($counted) < self::MIN_BUCKETS) {
            return new ReplicaHintVerdict(ReplicaHintRefusal::NoTraffic, cpuPct: $cpuPct, memoryPct: $memoryPct, requestsPerMinute: $perMinute);
        }

        usort($counted, static fn (array $a, array $b): int => $a['requests'] <=> $b['requests']);
        $half = intdiv(count($counted), 2);
        $quiet = array_slice($counted, 0, $half);
        $loud = array_slice($counted, count($counted) - $half);
        [$quietRequests, $quietP95] = self::half($quiet);
        [$loudRequests, $loudP95] = self::half($loud);

        $rising = $quietP95 !== null && $loudP95 !== null
            && $loudRequests >= self::LOAD_RATIO * $quietRequests
            && $loudP95 >= self::LATENCY_RATIO * $quietP95
            && $loudP95 - $quietP95 >= self::LATENCY_MIN_RISE_MS;

        if (! $rising) {
            return new ReplicaHintVerdict(ReplicaHintRefusal::LatencyFlat, cpuPct: $cpuPct, memoryPct: $memoryPct, p95QuietMs: $quietP95, p95BusyMs: $loudP95, requestsPerMinute: $perMinute);
        }

        if ($input->roomServer === null || $input->roomIdleCores === null || $input->roomIdleCores < min($input->cpuLimit, 1.0)) {
            return new ReplicaHintVerdict(ReplicaHintRefusal::NoRoom, cpuPct: $cpuPct, memoryPct: $memoryPct, p95QuietMs: $quietP95, p95BusyMs: $loudP95, requestsPerMinute: $perMinute);
        }

        return new ReplicaHintVerdict(null, $cpuPct, $memoryPct, $quietP95, $loudP95, $perMinute, $input->roomServer);
    }

    private static function refusalByKind(ReplicaHintInput $input): ?ReplicaHintRefusal
    {
        return match (true) {
            $input->kind === ServiceKind::Database => ReplicaHintRefusal::Database,
            ! in_array($input->kind, [ServiceKind::App, ServiceKind::Image], true) => ReplicaHintRefusal::NotWeb,
            $input->hasVolume => ReplicaHintRefusal::Volume,
            $input->usesSqlite => ReplicaHintRefusal::Sqlite,
            $input->hasReplicaWarnings => ReplicaHintRefusal::ReplicaWarnings,
            $input->replicas < 1 || $input->replicas >= self::MAX_REPLICAS => ReplicaHintRefusal::Replicas,
            default => null,
        };
    }

    /**
     * Requests and p95 of a set of buckets (histograms summed first).
     *
     * @param  list<array{requests: int, latency: list<int>|null}>  $buckets
     * @return array{int, float|null}
     */
    private static function half(array $buckets): array
    {
        $requests = 0;
        $histogram = null;

        foreach ($buckets as $bucket) {
            $requests += $bucket['requests'];
            $histogram = RequestStats::add($histogram, $bucket['latency']);
        }

        return [$requests, $histogram === null ? null : RequestStats::quantile($histogram, 0.95)];
    }
}
