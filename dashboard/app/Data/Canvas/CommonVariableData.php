<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Support\Variables\CommonVariables;
use Spatie\LaravelData\Data;

/**
 * A common setting the code reads and the service doesn't set
 * ({@see CommonVariables}): its key, a value that
 * works for most setups (or null), and whether the code has a fallback.
 */
final class CommonVariableData extends Data
{
    public function __construct(
        public string $key,
        public ?string $value,
        public bool $hasDefault,
    ) {}
}
