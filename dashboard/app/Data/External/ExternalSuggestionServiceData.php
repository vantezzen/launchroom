<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Data;

/**
 * A service whose variables name an outside service (D162): which of its
 * variables would become references. Names only, never values.
 *
 * @param  list<string>  $keys
 */
final class ExternalSuggestionServiceData extends Data
{
    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $logo,
        public array $keys,
    ) {}
}
