<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use App\Models\Volume;
use Spatie\LaravelData\Data;

/**
 * NodeState `volumes[]`: named, launchroom-labelled volumes (never deleted
 * because they leave this list; see VolumeDeletion). `service` is the
 * owner's service id of a volume other services of its environment mount
 * too (shared volume, daemon feature `sharedVolumes`, D73). `storage` puts
 * the data into a folder of that storage (feature `storage`, D170), `claim`
 * says who uses it there (feature `storageClaims`, App\Services\Storage\StorageClaims).
 */
final class VolumeSpec extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $service = null,
        public ?string $storage = null,
        public ?VolumeClaim $claim = null,
    ) {}

    /**
     * The volume where its data is now; `service` when workloads of other
     * services mount it too (D73).
     */
    public static function of(Volume $volume, ?string $service = null): self
    {
        return new self($volume->public_id, $volume->dockerName(), $service, $volume->storage_id === null ? null : $volume->storage?->public_id);
    }

    public static function fromProtocol(object $wire): self
    {
        $claim = Wire::object($wire, 'claim');

        return new self(Wire::string($wire, 'id'), Wire::string($wire, 'name'), Wire::nullableString($wire, 'service'), Wire::nullableString($wire, 'storage'), $claim === null ? null : VolumeClaim::fromProtocol($claim));
    }

    /**
     * @return array<string, mixed>
     */
    public function toProtocol(): array
    {
        return [
            ...array_filter(['id' => $this->id, 'name' => $this->name, 'service' => $this->service, 'storage' => $this->storage], is_string(...)),
            ...($this->claim instanceof VolumeClaim ? ['claim' => $this->claim->toProtocol()] : []),
        ];
    }
}
