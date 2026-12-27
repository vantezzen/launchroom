<?php

declare(strict_types=1);

namespace App\Data\Scaling;

use Spatie\LaravelData\Data;

/**
 * `service_instances.replica_hint` (D153, docs/15 §2.5): the numbers of the
 * last evaluation that found the service CPU-bound with room for another
 * replica. `since` is when it first held without a break, so a hint that
 * keeps holding for a day reaches Needs attention.
 */
final class ReplicaHintFinding extends Data
{
    public function __construct(
        /** First evaluation in the current run of holding ones (ISO 8601). */
        public string $since,
        /** The latest evaluation (ISO 8601). */
        public string $evaluatedAt,
        /** Replicas the service ran when it was evaluated. */
        public int $replicas,
        public int $cpuPct,
        public ?int $memoryPct,
        public float $p95QuietMs,
        public float $p95BusyMs,
        public int $requestsPerMinute,
        /** Where one more replica fits (server name). */
        public string $server,
    ) {}
}
