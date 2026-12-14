<?php

declare(strict_types=1);

use App\Enums\Scaling\ReplicaHintRefusal;
use App\Enums\ServiceKind;
use App\Support\Scaling\ReplicaHint;
use App\Support\Scaling\ReplicaHintInput;

/**
 * A latency histogram (docs/15 §1.1) with every request in one bucket:
 * index 6 holds 50–100 ms, 8 holds 250–500 ms.
 *
 * @return list<int>
 */
function hintHistogram(int $requests, int $bucket): array
{
    $histogram = array_fill(0, 15, 0);
    $histogram[$bucket] = $requests;

    return $histogram;
}

/**
 * An hour of minutes at $cores per replica, $memMb on the highest replica.
 *
 * @return list<array{cpuCores: float, memMb: int|null, replicas: int}>
 */
function hintMinutes(float $cores, int $replicas = 1, ?int $memMb = 200, int $count = 60): array
{
    return array_fill(0, $count, ['cpuCores' => $cores * $replicas, 'memMb' => $memMb, 'replicas' => $replicas]);
}

/**
 * Twelve 5-minute buckets: six quiet ones (p95 in 50–100 ms) and six busy
 * ones (p95 in 250–500 ms), unless latency stays flat.
 *
 * @return list<array{requests: int, latency: list<int>|null}>
 */
function hintBuckets(int $quiet = 300, int $busy = 600, bool $rising = true): array
{
    $buckets = [];

    for ($i = 0; $i < 6; $i++) {
        $buckets[] = ['requests' => $quiet, 'latency' => hintHistogram($quiet, 6)];
        $buckets[] = ['requests' => $busy, 'latency' => hintHistogram($busy, $rising ? 8 : 6)];
    }

    return $buckets;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function hintInput(array $overrides = []): ReplicaHintInput
{
    $values = [
        'kind' => ServiceKind::App,
        'hasVolume' => false,
        'usesSqlite' => false,
        'hasReplicaWarnings' => false,
        'replicas' => 1,
        'cpuLimit' => 1.0,
        'memoryLimitMb' => 512,
        'serverCores' => 4,
        'minutes' => hintMinutes(0.95),
        'buckets' => hintBuckets(),
        'roomServer' => 'fra-1',
        'roomIdleCores' => 2.5,
        ...$overrides,
    ];

    return new ReplicaHintInput(...$values);
}

test('a busy app with latency following load and room holds, with its numbers', function (): void {
    $verdict = ReplicaHint::evaluate(hintInput());

    expect($verdict->holds())->toBeTrue()
        ->and($verdict->cpuPct)->toBe(95)
        ->and($verdict->memoryPct)->toBe(39)
        ->and($verdict->p95QuietMs)->toBeLessThanOrEqual(100.0)
        ->and($verdict->p95BusyMs)->toBeGreaterThan(250.0)
        ->and($verdict->requestsPerMinute)->toBe(90)
        ->and($verdict->server)->toBe('fra-1');
});

test('the detection table', function (array $overrides, ?ReplicaHintRefusal $refusal): void {
    expect(ReplicaHint::evaluate(hintInput($overrides))->refusal)->toBe($refusal);
})->with([
    'image services count like apps' => [['kind' => ServiceKind::Image], null],
    'three busy replicas' => [['replicas' => 3, 'minutes' => hintMinutes(0.9, 3)], null],
    'a limit above the server cores: the cores count' => [['cpuLimit' => 8.0, 'serverCores' => 2, 'minutes' => hintMinutes(1.8)], null],
    'workers have no latency to compare' => [['kind' => ServiceKind::Worker], ReplicaHintRefusal::NotWeb],
    'crons' => [['kind' => ServiceKind::Cron], ReplicaHintRefusal::NotWeb],
    'a bucket service' => [['kind' => ServiceKind::Bucket], ReplicaHintRefusal::NotWeb],
    'stopped' => [['replicas' => 0], ReplicaHintRefusal::Replicas],
    'at the maximum' => [['replicas' => 64, 'minutes' => hintMinutes(0.95, 64)], ReplicaHintRefusal::Replicas],
    'half an hour of samples' => [['minutes' => hintMinutes(0.95, count: 30)], ReplicaHintRefusal::NotEnoughData],
    'idle' => [['minutes' => hintMinutes(0.2)], ReplicaHintRefusal::CpuNotHigh],
    'busy against the server, not the limit' => [['cpuLimit' => 4.0, 'serverCores' => 8, 'minutes' => hintMinutes(0.95)], ReplicaHintRefusal::CpuNotHigh],
    'busy for half the hour' => [['minutes' => [...hintMinutes(0.95, count: 30), ...hintMinutes(0.3, count: 30)]], ReplicaHintRefusal::CpuNotHigh],
    'just under the busy line' => [['minutes' => hintMinutes(0.84)], ReplicaHintRefusal::CpuNotHigh],
    'memory near its limit' => [['minutes' => hintMinutes(0.95, memMb: 470)], ReplicaHintRefusal::MemoryBound],
    'no requests' => [['buckets' => []], ReplicaHintRefusal::NoTraffic],
    'too few requests per bucket' => [['buckets' => hintBuckets(quiet: 20, busy: 40)], ReplicaHintRefusal::NoTraffic],
    'latency flat under load' => [['buckets' => hintBuckets(rising: false)], ReplicaHintRefusal::LatencyFlat],
    'load that doesn\'t vary' => [['buckets' => hintBuckets(quiet: 500, busy: 520)], ReplicaHintRefusal::LatencyFlat],
    'no server with the memory' => [['roomServer' => null, 'roomIdleCores' => null], ReplicaHintRefusal::NoRoom],
    'the server has no idle core' => [['roomIdleCores' => 0.4], ReplicaHintRefusal::NoRoom],
    'a small limit needs only its share idle' => [['cpuLimit' => 0.25, 'minutes' => hintMinutes(0.24), 'roomIdleCores' => 0.3], null],
]);

test('stateful services are refused before any number is read', function (array $overrides, ReplicaHintRefusal $refusal): void {
    // The numbers alone would hold: what the service is decides first.
    $verdict = ReplicaHint::evaluate(hintInput($overrides));

    expect($verdict->refusal)->toBe($refusal)
        ->and($verdict->cpuPct)->toBeNull();
})->with([
    'a database' => [['kind' => ServiceKind::Database], ReplicaHintRefusal::Database],
    'an app with a volume' => [['hasVolume' => true], ReplicaHintRefusal::Volume],
    'an image with a volume' => [['kind' => ServiceKind::Image, 'hasVolume' => true], ReplicaHintRefusal::Volume],
    'an SQLite app' => [['usesSqlite' => true], ReplicaHintRefusal::Sqlite],
    'an app Settings → Scaling warns about' => [['hasReplicaWarnings' => true], ReplicaHintRefusal::ReplicaWarnings],
]);

test('the same input always gives the same verdict', function (): void {
    $input = hintInput(['buckets' => array_reverse(hintBuckets())]);

    expect(ReplicaHint::evaluate($input))->toEqual(ReplicaHint::evaluate(hintInput()));
});
