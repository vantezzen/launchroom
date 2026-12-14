<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * Which found outside service to put on the canvas or dismiss (D162): its
 * id only. The values are found again from the stored variables.
 */
final class ExternalSuggestionInput extends Data
{
    public function __construct(
        #[Max(600)]
        public string $suggestion,
    ) {}
}
