<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Data\Attributes\PublicIdOf;
use App\Enums\Storage\StorageProblem;
use App\Enums\Storage\StorageState;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * One storage of the NodeState as its server sees it (Report
 * `storage.storages[]`, D170). `inUse` false is what "safe to detach" needs.
 */
final class StorageStatus extends Data
{
    /**
     * @param  list<StorageFolder>|null  $folders
     * @param  list<StorageClaim>|null  $claims
     */
    public function __construct(
        #[PublicIdOf('sto')]
        public string $id,
        public StorageState $state,
        #[Regex(Report::TIME_PATTERN)]
        public string $since,
        public bool $inUse,
        #[Max(1024)]
        public ?string $message = null,
        #[Min(0)]
        public ?int $totalMb = null,
        #[Min(0)]
        public ?int $freeMb = null,
        #[Regex(Grammar::DEVICE_NUMBER)]
        public ?string $device = null,
        public ?StorageMarker $marker = null,
        #[Max(Limits::STORAGE_FOLDERS)]
        public ?array $folders = null,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $foldersMeasuredAt = null,
        /** Every server's claims as last read, its own included; omitted while the storage can't be read. */
        #[Max(Limits::STORAGE_FOLDERS)]
        public ?array $claims = null,
        /** Of network storage launchroom mounts: the address in use. */
        #[Max(45)]
        public ?string $address = null,
        #[Regex(Report::TIME_PATTERN)]
        public ?string $addressSince = null,
        public ?StorageProblem $problem = null,
        public ?StorageAddressMove $moved = null,
    ) {}
}
