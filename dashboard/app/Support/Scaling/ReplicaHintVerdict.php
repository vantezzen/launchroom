<?php

declare(strict_types=1);

namespace App\Support\Scaling;

use App\Enums\Scaling\ReplicaHintRefusal;

/**
 * The CPU-bound hint's answer for one service (D153): either it holds, with
 * the numbers the insight names, or the first reason it doesn't.
 */
final readonly class ReplicaHintVerdict
{
    public function __construct(
        public ?ReplicaHintRefusal $refusal,
        /** Average CPU per replica over the hour, in % of what one replica may use. */
        public ?int $cpuPct = null,
        /** Highest replica's memory, in % of its limit. */
        public ?int $memoryPct = null,
        /** p95 of the quieter and the busier half of the 5-minute buckets. */
        public ?float $p95QuietMs = null,
        public ?float $p95BusyMs = null,
        public ?int $requestsPerMinute = null,
        public ?string $server = null,
    ) {}

    public static function refused(ReplicaHintRefusal $refusal): self
    {
        return new self($refusal);
    }

    public function holds(): bool
    {
        return ! $this->refusal instanceof ReplicaHintRefusal;
    }
}
