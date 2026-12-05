<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A scope or role the token lacks, by the platform's own name, and what the
 * import needs it for ("read:sensitive: to read variable values").
 */
final class MissingScope extends Data
{
    public function __construct(
        public string $scope,
        public string $reason,
    ) {}
}
