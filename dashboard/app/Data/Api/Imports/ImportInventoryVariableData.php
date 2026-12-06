<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use Spatie\LaravelData\Data;

/**
 * A variable by its key. The value never leaves the vault.
 */
final class ImportInventoryVariableData extends Data
{
    public function __construct(
        public string $key,
        /** The source hands out its value (false: it asks for one before the deploy). */
        public bool $readable,
        public bool $secret,
        /** It points at another service or database there (a reference). */
        public bool $reference,
        /** Only for preview deployments at the source. */
        public bool $preview,
    ) {}
}
