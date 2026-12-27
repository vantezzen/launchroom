<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * POST storage/{storage}/servers/{server} (D170): another server uses a
 * network storage. `found` is the failed setup that found it there, which goes.
 */
final class ConnectStorageInput extends Data
{
    public function __construct(
        #[Max(40)]
        public ?string $found = null,
    ) {}
}
