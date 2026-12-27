<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\NfsVersion;
use App\Support\Protocol\NfsAddress;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * Where a network storage is, as typed (D170): PUT storage/{storage}/address.
 * App\Services\Storage\NetworkStorages checks it.
 */
final class NetworkAddressInput extends Data
{
    public function __construct(
        #[Max(255)]
        public string $host,
        #[Max(255)]
        public string $path,
        #[Min(1), Max(65535)]
        public int $port = NfsAddress::PORT,
        public NfsVersion $version = NfsVersion::V42,
    ) {}
}
