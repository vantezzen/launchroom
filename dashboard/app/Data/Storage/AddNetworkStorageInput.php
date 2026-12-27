<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\NfsVersion;
use App\Models\Storage\Storage;
use App\Support\Protocol\NfsAddress;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * POST servers/{server}/network-storage (D170). `replaces` is the failed try
 * before this one, which goes; `adopt` uses the data of an earlier launchroom
 * storage that try found there.
 */
final class AddNetworkStorageInput extends Data
{
    public function __construct(
        #[Max(Storage::NAME_LENGTH)]
        public string $name,
        #[Max(255)]
        public string $host,
        #[Max(255)]
        public string $path,
        #[Min(1), Max(65535)]
        public int $port = NfsAddress::PORT,
        public NfsVersion $version = NfsVersion::V42,
        #[Max(40)]
        public ?string $replaces = null,
        public bool $adopt = false,
    ) {}

    public function address(): NetworkAddressInput
    {
        return new NetworkAddressInput($this->host, $this->path, $this->port, $this->version);
    }
}
