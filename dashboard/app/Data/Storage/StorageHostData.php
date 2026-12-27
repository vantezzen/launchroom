<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DeviceData;
use App\Data\Servers\DiskForecastData;
use App\Enums\ServerStatus;
use Spatie\LaravelData\Data;

/** A server on the Storage page: its built-in disk and the disks found on it (D170). */
final class StorageHostData extends Data
{
    /**
     * @param  list<StorageServiceData>  $services  on its built-in disk, biggest first
     * @param  list<StorageCopyData>  $copies  old copies on its built-in disk
     * @param  list<FoundDiskData>  $found
     */
    public function __construct(
        public string $id,
        public string $name,
        public DeviceData $device,
        /** The page of its built-in disk. */
        public string $href,
        public string $serverHref,
        public ServerStatus $status,
        public bool $online,
        /** Why it can't use other disks, as what to do about it. */
        public ?string $unavailable,
        public ?int $totalBytes,
        public ?int $freeBytes,
        public ?StorageTestData $speed,
        public array $services,
        public array $copies,
        public array $found,
        public ?string $measuredAt,
        /** Why it can't mount network storage, as what to do. */
        public ?string $networkUnavailable = null,
        /** launchroom's firewall is off, so its apps can reach network storage themselves. */
        public bool $firewallOff = false,
        public ?DiskForecastData $forecast = null,
    ) {}
}
