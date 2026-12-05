<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A Compose stack at the source: the file the user wrote (never the one the
 * platform rewrote with its labels), translated by launchroom's Compose
 * import (D44). The service's variables are its `.env` values.
 */
final class SourceCompose extends Data
{
    public function __construct(
        /** Vault ref of the Compose YAML. */
        public string $file,
        /** Where it lives at the source (display). */
        public ?string $path = null,
    ) {}
}
