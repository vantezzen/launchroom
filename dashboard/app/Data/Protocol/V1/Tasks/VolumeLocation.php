<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/** Where a volume's data is: a Docker volume, on a storage or (null) on Docker's built-in disk (D170). */
final class VolumeLocation extends Data
{
    public function __construct(
        public string $name,
        public ?string $storage = null,
    ) {}
}
