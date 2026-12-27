<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use Spatie\LaravelData\Data;

/**
 * A table by name (protocol TableRef). launchroomd looks it up in the
 * catalog; it never becomes SQL text.
 */
final class TableRef extends Data
{
    public function __construct(
        public string $name,
        public ?string $schema = null,
    ) {}
}
