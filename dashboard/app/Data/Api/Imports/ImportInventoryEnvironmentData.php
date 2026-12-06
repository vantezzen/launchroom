<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use Spatie\LaravelData\Data;

/**
 * An environment of a source project with what runs in it.
 */
final class ImportInventoryEnvironmentData extends Data
{
    /**
     * @param  list<ImportInventoryServiceData>  $services
     * @param  list<ImportInventoryDatabaseData>  $databases
     * @param  list<ImportInventoryVariableData>  $sharedVariables
     */
    public function __construct(
        public string $ref,
        public string $name,
        public bool $production,
        /** A pull request's environment: it becomes preview settings, never a launchroom environment. */
        public bool $ephemeral,
        public array $services,
        public array $databases,
        public array $sharedVariables,
    ) {}
}
