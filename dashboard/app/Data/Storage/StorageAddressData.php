<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\NfsVersion;
use Spatie\LaravelData\Data;

/** Where a network storage is (D170). */
final class StorageAddressData extends Data
{
    public function __construct(
        public string $host,
        public int $port,
        public string $path,
        public NfsVersion $version,
    ) {}
}
