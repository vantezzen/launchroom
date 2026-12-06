<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use Spatie\LaravelData\Data;

/**
 * A project at the source. `ref` is what choices and `leaveOut` name.
 */
final class ImportInventoryProjectData extends Data
{
    /**
     * @param  list<ImportInventoryEnvironmentData>  $environments
     */
    public function __construct(
        public string $ref,
        public string $name,
        /** The choices include it (everything, or it is one of the chosen projects). */
        public bool $chosen,
        public array $environments,
    ) {}
}
