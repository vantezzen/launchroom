<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/** One piece of a service's data and where it is (D170). */
final class ServiceDataPlaceData extends Data
{
    public function __construct(
        public string $id,
        public string $mountPath,
        public ?int $bytes,
        public string $key,
        public string $place,
        public StorageType $type,
    ) {}
}
