<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/**
 * NodeState `bucketMirrors[]` (feature `bucketMirror`, D160): a Bucket
 * service's standby copy that the primary's server keeps in sync. `id` is
 * the instance (`sin_`), `workload` the primary's serving workload in the
 * same state, `target` the copy's S3 port on the other server's mesh
 * address. The buckets, port, region and key names come from the
 * workload's own `buckets`; nothing secret is in the entry.
 */
final class BucketMirrorSpec extends Data
{
    public function __construct(
        public string $id,
        public string $workload,
        public string $target,
        public string $targetServer,
        public string $interval,
        public bool $reclaim = false,
        public ?int $approvedDeletes = null,
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(
            Wire::string($wire, 'id'),
            Wire::string($wire, 'workload'),
            Wire::string($wire, 'target'),
            Wire::string($wire, 'targetServer'),
            Wire::string($wire, 'interval'),
            Wire::nullableBool($wire, 'reclaim') ?? false,
            Wire::nullableInt($wire, 'approvedDeletes'),
        );
    }

    /**
     * @return array<string, string|int|bool>
     */
    public function toProtocol(): array
    {
        return [
            'id' => $this->id,
            'workload' => $this->workload,
            'target' => $this->target,
            'targetServer' => $this->targetServer,
            'interval' => $this->interval,
            ...($this->reclaim ? ['reclaim' => true] : []),
            ...($this->approvedDeletes !== null && $this->approvedDeletes > 0 ? ['approvedDeletes' => $this->approvedDeletes] : []),
        ];
    }
}
