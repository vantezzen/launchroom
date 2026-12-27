<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageSpeedRating;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** How fast a storage is, from its last test (D170). */
final class StorageTestData extends Data
{
    public function __construct(
        public ?StorageSpeedRating $rating,
        public ?float $writeMbps,
        public ?float $readMbps,
        public ?float $readIops,
        public ?float $fsyncMs,
        public ?CarbonInterface $testedAt,
        public ?string $server,
    ) {}
}
