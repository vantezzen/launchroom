<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Data;

final class ContinueDatabasePasswordInput extends Data
{
    public function __construct(
        /** Turn around to the old password instead of trying again. */
        public bool $putBack,
    ) {}
}
