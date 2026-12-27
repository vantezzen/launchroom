<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Protocol\V1\ServerTestDisk;
use App\Support\Storage\StorageSpeed;
use Spatie\LaravelData\Data;

/**
 * `storages.speed`: the last speed test of a storage and the server that ran
 * it (D170). {@see StorageSpeed} rates it.
 */
final class StorageSpeedData extends Data
{
    public function __construct(
        public string $serverId,
        public ServerTestDisk $disk,
    ) {}
}
