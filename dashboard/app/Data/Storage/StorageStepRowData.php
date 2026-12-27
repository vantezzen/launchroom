<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageType;
use Spatie\LaravelData\Data;

/** An old place in the Storage step, with the services that kept data there (D170). */
final class StorageStepRowData extends Data
{
    /**
     * @param  list<StorageStepServiceData>  $services
     */
    public function __construct(
        /** `own`, or the storage's public id. */
        public string $key,
        public string $name,
        public StorageType $type,
        public array $services,
        /** The disk can be attached to the new server instead of copying it. */
        public bool $canBring,
    ) {}
}
