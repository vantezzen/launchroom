<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Protocol\V1\FoundStorage;
use App\Enums\Storage\StorageKind;
use App\Support\Protocol\Grammar;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * Which of a server's found disks a request means (D170): only identifiers.
 * Its size, serial, filesystem and address are read from the server's last
 * report, never from the request.
 */
final class FoundDiskRef extends Data
{
    public function __construct(
        public StorageKind $kind,
        #[Regex(Grammar::DEVICE_NUMBER)]
        public ?string $device = null,
        #[Regex(Grammar::FILESYSTEM_UUID)]
        public ?string $uuid = null,
        #[Max(255), Regex(Grammar::CONTAINER_PATH)]
        public ?string $mountPoint = null,
    ) {}

    public static function of(FoundStorage $found): self
    {
        return new self($found->kind, $found->device, $found->uuid, $found->mountPoint);
    }

    public function matches(FoundStorage $found): bool
    {
        return $this->kind === $found->kind
            && $this->device === $found->device
            && $this->uuid === $found->uuid
            && $this->mountPoint === $found->mountPoint;
    }
}
