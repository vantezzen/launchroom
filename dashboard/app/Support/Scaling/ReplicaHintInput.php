<?php

declare(strict_types=1);

namespace App\Support\Scaling;

use App\Enums\ServiceKind;

/**
 * What the CPU-bound hint (D153) looks at for one service instance, read
 * by App\Queries\Metrics\ReplicaHintMetrics and the evaluator: the service's
 * facts, its last hour of usage per minute, its requests in 5-minute buckets
 * and whether one more replica fits somewhere.
 */
final readonly class ReplicaHintInput
{
    /**
     * @param  list<array{cpuCores: float, memMb: int|null, replicas: int}>  $minutes  one entry per minute with samples: CPU summed over the replicas, the highest replica's memory, how many replicas reported
     * @param  list<array{requests: int, latency: list<int>|null}>  $buckets  requests and the summed latency histogram per 5-minute bucket (docs/15 §1.1)
     * @param  string|null  $roomServer  the server the scheduler would put one more replica on (null: none has the memory)
     * @param  float|null  $roomIdleCores  that server's idle cores over the hour
     */
    public function __construct(
        public ServiceKind $kind,
        public bool $hasVolume,
        public bool $usesSqlite,
        public bool $hasReplicaWarnings,
        public int $replicas,
        public float $cpuLimit,
        public int $memoryLimitMb,
        public ?int $serverCores,
        public array $minutes,
        public array $buckets,
        public ?string $roomServer,
        public ?float $roomIdleCores,
    ) {}
}
