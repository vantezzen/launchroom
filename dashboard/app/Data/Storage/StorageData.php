<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DiskForecastData;
use App\Enums\Storage\StorageStatus;
use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/** A storage as its card shows it (D170, docs/08 "Storage"). */
final class StorageData extends Data
{
    /**
     * @param  list<StorageServerData>  $servers
     * @param  list<StorageServiceData>  $services  biggest first
     * @param  list<string>  $conflict  other servers that report it although only one may use it
     */
    public function __construct(
        public string $id,
        public string $name,
        public StorageType $type,
        public StorageStatus $status,
        public string $filesystem,
        public ?string $model,
        public ?string $source,
        public array $servers,
        public ?int $totalBytes,
        public ?int $freeBytes,
        /** What services and old copies of launchroom take. */
        public int $usedByServicesBytes,
        public int $oldCopiesBytes,
        public int $oldCopies,
        public array $services,
        public ?StorageTestData $speed,
        public bool $testing,
        public array $conflict,
        /** Sharing is unknown and nobody confirmed it. */
        public bool $canConfirmShared,
        public bool $shared,
        public ?string $failure,
        public ?DiskForecastData $forecast,
        public string $href,
        /** Where network storage launchroom mounts is. */
        public ?StorageAddressData $address = null,
        /** Why the setup failed, as code compares it: a StorageSetupRefusal, or `failed`. */
        public ?string $failureReason = null,
        /** Files keep extended attributes, so it can hold Buckets. */
        public bool $buckets = true,
        /** File locks work, which databases use. */
        public bool $locks = true,
    ) {}
}
