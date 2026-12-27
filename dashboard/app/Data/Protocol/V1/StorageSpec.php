<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Protocol\Wire;
use App\Enums\Storage\NfsVersion;
use App\Enums\Storage\StorageKind;
use Spatie\LaravelData\Data;

/**
 * NodeState `storages[]` (D170, feature `storage`) and the storage of a
 * storage_setup task: a disk by its filesystem's UUID, a filesystem the
 * server mounted by its mount point, or an NFS share by its address
 * (feature `networkStorage`). `installation` is this launchroom's id,
 * which the marker on the storage has to carry.
 */
final class StorageSpec extends Data
{
    public function __construct(
        public string $id,
        public string $installation,
        public StorageKind $kind,
        public string $filesystem,
        public ?string $uuid = null,
        public ?string $mountPoint = null,
        public ?string $host = null,
        public ?int $port = null,
        public ?string $exportPath = null,
        public ?NfsVersion $nfsVersion = null,
        /** A person confirmed that it has a public address; only sent when true. */
        public ?bool $allowPublic = null,
    ) {}

    public static function fromProtocol(object $wire): self
    {
        return new self(
            Wire::string($wire, 'id'),
            Wire::string($wire, 'installation'),
            StorageKind::from(Wire::string($wire, 'kind')),
            Wire::string($wire, 'filesystem'),
            Wire::nullableString($wire, 'uuid'),
            Wire::nullableString($wire, 'mountPoint'),
            Wire::nullableString($wire, 'host'),
            isset($wire->port) && is_int($wire->port) ? $wire->port : null,
            Wire::nullableString($wire, 'exportPath'),
            isset($wire->nfsVersion) ? NfsVersion::from(Wire::string($wire, 'nfsVersion')) : null,
            ($wire->allowPublic ?? false) === true ? true : null,
        );
    }

    /**
     * @return array<string, string|int|bool>
     */
    public function toProtocol(): array
    {
        return array_filter([
            'id' => $this->id,
            'installation' => $this->installation,
            'kind' => $this->kind->value,
            'filesystem' => $this->filesystem,
            'uuid' => $this->uuid,
            'mountPoint' => $this->mountPoint,
            'host' => $this->host,
            'port' => $this->port,
            'allowPublic' => $this->allowPublic,
            'exportPath' => $this->exportPath,
            'nfsVersion' => $this->nfsVersion?->value,
        ], static fn (string|int|bool|null $value): bool => $value !== null);
    }
}
