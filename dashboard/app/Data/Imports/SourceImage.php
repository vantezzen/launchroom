<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A prebuilt image a service runs. `private`: the source pulls it with
 * registry credentials (they are never read, D91 asks the user again).
 */
final class SourceImage extends Data
{
    public function __construct(
        public string $reference,
        public bool $private = false,
    ) {}
}
