<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use App\Enums\Storage\ClaimMode;
use Spatie\LaravelData\Data;

/**
 * NodeState `volumes[].claim` (feature `storageClaims`, D170): what the
 * server writes to a storage other servers reach before it starts anything
 * on the volume. The higher `epoch` is right. `takeoverFrom` is a server a
 * person confirmed to be off.
 */
final class VolumeClaim extends Data
{
    public function __construct(
        public ClaimMode $mode,
        public int $epoch,
        public ?string $takeoverFrom = null,
        public bool $database = false,
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(ClaimMode::from(Wire::string($wire, 'mode')), Wire::int($wire, 'epoch'), Wire::nullableString($wire, 'takeoverFrom'), Wire::nullableBool($wire, 'database') === true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return [
            'mode' => $this->mode->value,
            'epoch' => $this->epoch,
            ...($this->takeoverFrom === null ? [] : ['takeoverFrom' => $this->takeoverFrom]),
            ...($this->database ? ['database' => true] : []),
        ];
    }
}
