<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Data\Servers\DiskForecastData;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Volume;

/** A service that takes the most of a disk that is filling up (D170). */
final readonly class StorageSituation
{
    /**
     * @param  non-empty-list<Volume>  $volumes  what the service has on this disk
     */
    public function __construct(
        public ServiceInstance $instance,
        public Server $server,
        /** Null: the server's built-in disk. */
        public ?Storage $storage,
        public array $volumes,
        public int $dataBytes,
        public int $totalBytes,
        public int $freeBytes,
        public ?DiskForecastData $forecast,
    ) {}
}
