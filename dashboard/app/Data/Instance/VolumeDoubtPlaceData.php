<?php

declare(strict_types=1);

namespace App\Data\Instance;

use App\Data\Servers\DeviceData;
use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/** One of the places a service's data was found in after a restore of the dashboard (D170). */
final class VolumeDoubtPlaceData extends Data
{
    public function __construct(
        /** Null is the place the records name. */
        public ?string $id,
        public string $name,
        public string $server,
        public StorageType $type,
        /** Its server's, for its built-in disk. */
        public ?DeviceData $device,
        public ?int $bytes,
        /** The newest file in it; servers only know that for a storage. */
        public ?string $lastChangedAt = null,
    ) {}
}
