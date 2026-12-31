<?php

declare(strict_types=1);

namespace App\Scheduling;

/**
 * Why a replica set didn't fit, in numbers (PlacementFailed::$memory): what
 * one replica needs, the most any eligible server has free and which
 * server that is (the failure card lists what uses its memory, D118).
 */
final readonly class MemoryShortfall
{
    public function __construct(
        public int $needMb,
        public int $mostFreeMb,
        /** The eligible server with the most free memory; null when none reported any. */
        public ?int $serverId = null,
        public int $replicas = 1,
        /** There may be room once workloads that started moments ago are measured. */
        public bool $unmeasured = false,
    ) {}
}
