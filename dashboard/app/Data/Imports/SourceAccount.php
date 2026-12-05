<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * What verifying a token found (docs/25 §2.2): whose it is and what it may
 * read. `missing` lists the scopes the import needs and didn't get.
 */
final class SourceAccount extends Data
{
    /**
     * @param  list<string>  $scopes
     * @param  list<MissingScope>  $missing
     */
    public function __construct(
        public string $name,
        public ?string $scope = null,
        public array $scopes = [],
        public array $missing = [],
    ) {}
}
