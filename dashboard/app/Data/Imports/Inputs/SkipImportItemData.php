<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use Spatie\LaravelData\Data;

/**
 * POST imports/{importRun}/items/{importItem}/skip. Skipping a database
 * needs `confirmed` (its apps then deploy against an empty database).
 */
final class SkipImportItemData extends Data
{
    public function __construct(
        public bool $confirmed = false,
    ) {}
}
