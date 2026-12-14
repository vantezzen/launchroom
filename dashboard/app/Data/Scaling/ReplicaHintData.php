<?php

declare(strict_types=1);

namespace App\Data\Scaling;

use Spatie\LaravelData\Data;

/**
 * The CPU-bound insight as the service panel and Analytics → Resources
 * show it (D153, docs/15 §2.5): "web could use another replica" with the
 * numbers behind it, **Add a replica** (stages replicas + 1) and Dismiss.
 */
final class ReplicaHintData extends Data
{
    public function __construct(
        public string $serviceId,
        public string $serviceName,
        public string $title,
        public string $detail,
        /** Replicas now; Add a replica stages one more. */
        public int $replicas,
        /** When it started holding (ISO 8601). */
        public string $since,
        /** May change the service's settings (stage and dismiss). */
        public bool $canAct,
    ) {}
}
