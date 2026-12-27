<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DeviceData;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\StorageType;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** A move of a service's data for its panel and the Storage page (D170). */
final class StorageMoveData extends Data
{
    /**
     * @param  list<StorageMoveVolumeData>  $volumes
     * @param  list<StorageCopyData>  $copies  the old copies it left
     */
    public function __construct(
        public string $id,
        public string $instanceId,
        public string $service,
        public string $href,
        public StorageMoveStatus $status,
        public string $server,
        /** The server's picture stands for its built-in disk. */
        public DeviceData $device,
        public string $from,
        public StorageType $fromType,
        public string $to,
        public StorageType $toType,
        public array $volumes,
        /** Of the running copy, 0 to 100; null while nothing is copied. */
        public ?int $percent,
        public bool $cancelling,
        public ?string $message,
        public ?CarbonInterface $startedAt,
        public ?CarbonInterface $stoppedAt,
        public ?CarbonInterface $finishedAt,
        public ?int $downtimeSeconds,
        /** Before it stopped: about how long it will be down, from the last round. */
        public ?int $estimatedDowntimeSeconds,
        /** What the last round copied again. */
        public ?int $changedBytes,
        public array $copies,
        public bool $canCancel,
        public bool $canConfirm,
        public bool $canGoBack,
        /** It moved, but the new place can't be used now: "data-disk isn't connected to server-1". */
        public ?string $lost,
        public ?string $toId,
    ) {}
}
