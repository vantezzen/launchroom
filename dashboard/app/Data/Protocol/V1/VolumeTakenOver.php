<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use Spatie\LaravelData\Data;

/** NodeState `takenOver[]`: a database that belongs to another server now, which this one may still run (docs/03 §14.8). */
final class VolumeTakenOver extends Data
{
    public function __construct(
        public string $volume,
        public string $name,
        public string $storage,
        public int $epoch,
        public string $by,
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(Wire::string($wire, 'volume'), Wire::string($wire, 'name'), Wire::string($wire, 'storage'), Wire::int($wire, 'epoch'), Wire::string($wire, 'by'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return ['volume' => $this->volume, 'name' => $this->name, 'storage' => $this->storage, 'epoch' => $this->epoch, 'by' => $this->by];
    }
}
