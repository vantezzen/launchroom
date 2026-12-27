<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\NfsVersion;
use App\Models\Storage\Storage;
use App\Support\Protocol\NfsAddress;

/** Where a network storage is (D170), checked and as the server writes it. */
final readonly class NetworkAddress
{
    public function __construct(
        public string $host,
        public string $path,
        public int $port,
        public NfsVersion $version,
    ) {}

    public static function of(Storage $storage): self
    {
        return new self((string) $storage->host, (string) $storage->export_path, $storage->port ?? NfsAddress::PORT, $storage->nfs_version ?? NfsVersion::V42);
    }

    public function equals(self $other): bool
    {
        return $this->host === $other->host && $this->path === $other->path && $this->port === $other->port && $this->version === $other->version;
    }

    public function label(): string
    {
        return NfsAddress::label($this->host, $this->port, $this->path);
    }

    /**
     * @return array<string, string|int|NfsVersion>
     */
    public function columns(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'export_path' => $this->path, 'nfs_version' => $this->version];
    }
}
