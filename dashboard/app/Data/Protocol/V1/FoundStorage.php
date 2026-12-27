<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StorageKind;
use App\Enums\Storage\StorageSharing;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A disk or mount of a server that isn't one of its storages (Report
 * `storage.found[]`, D170). `temporary` null: it can't be told, so the
 * interface asks.
 */
final class FoundStorage extends Data
{
    public function __construct(
        public StorageKind $kind,
        #[Min(0)]
        public int $sizeBytes,
        public StorageSharing $sharing,
        #[Regex(Grammar::LABEL)]
        public ?string $name = null,
        #[Regex(Grammar::DEVICE_NUMBER)]
        public ?string $device = null,
        #[Max(128)]
        public ?string $model = null,
        #[Max(128)]
        public ?string $serial = null,
        /** The filesystem's label, as someone named it. Display only. */
        #[Max(128)]
        public ?string $label = null,
        #[Min(0)]
        public ?int $freeMb = null,
        #[Regex(Grammar::FILESYSTEM_UUID)]
        public ?string $uuid = null,
        #[Regex(Grammar::FILESYSTEM_TYPE)]
        public ?string $filesystem = null,
        #[Max(Limits::STORAGE_MOUNT_PATH_BYTES), Regex(Grammar::CONTAINER_PATH)]
        public ?string $mountPoint = null,
        /** A network share's address, never its mount options. */
        #[Max(512)]
        public ?string $source = null,
        public ?StorageMarker $marker = null,
        public ?bool $temporary = null,
        public ?StorageBlock $blocked = null,
    ) {}
}
