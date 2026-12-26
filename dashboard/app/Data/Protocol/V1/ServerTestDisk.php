<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * The disk part of a server test (protocol ServerTestDisk), on the
 * filesystem of launchroomd's data directory: sequential write (with
 * fsync) and read in MB/s, 4 KiB random reads per second, and the latency
 * of a 4 KiB write plus fsync.
 */
final class ServerTestDisk extends Data
{
    public function __construct(
        #[Min(0)]
        public ?float $writeMbps = null,
        #[Min(0)]
        public ?float $readMbps = null,
        #[Min(0)]
        public ?float $randomReadIops = null,
        #[Min(0)]
        public ?float $fsyncP50Ms = null,
        #[Min(0)]
        public ?float $fsyncP99Ms = null,
    ) {}
}
