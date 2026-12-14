<?php

declare(strict_types=1);

namespace App\Data\Api;

use Spatie\LaravelData\Data;

/**
 * The CPU-bound hint of a service (D153, docs/15 §2.5) in the public API:
 * shown while the dashboard shows it; the dashboard stages the replica.
 */
final class ApiReplicaHintData extends Data
{
    public function __construct(
        /** "web could use another replica". */
        public string $title,
        public string $detail,
        /** Replicas now; the hint suggests one more. */
        public int $replicas,
        /** When it started holding (ISO 8601). */
        public string $since,
    ) {}
}
