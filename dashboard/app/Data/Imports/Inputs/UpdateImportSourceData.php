<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use Spatie\LaravelData\Data;

/**
 * PUT imports/sources/{importSource}: keep the source connected after its run, or not.
 */
final class UpdateImportSourceData extends Data
{
    public function __construct(
        public bool $keep,
    ) {}
}
