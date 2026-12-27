<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\RescueKind;
use Spatie\LaravelData\Data;

/**
 * How services whose server is down can run again with their data as it is
 * (D170, docs/14 §13.8): `id` opens the dialog that moves the service or the disk.
 */
final class DataRescueData extends Data
{
    /**
     * @param  list<string>  $services
     */
    public function __construct(
        public RescueKind $kind,
        /** The service instance on network storage, or the disk. */
        public string $id,
        /** Its name: the service's or the disk's. */
        public string $name,
        public string $storage,
        /** A server that sees the storage now; null for a disk. */
        public ?string $server,
        public array $services,
    ) {}
}
