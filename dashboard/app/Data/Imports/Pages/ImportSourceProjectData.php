<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use Spatie\LaravelData\Data;

/**
 * A source project card of the Choose step (docs/25 §6.3).
 */
final class ImportSourceProjectData extends Data
{
    /**
     * @param  list<ImportSourceEnvironmentData>  $environments
     * @param  list<ImportSourceItemData>  $items  its production environment's apps and databases
     */
    public function __construct(
        public string $ref,
        public string $name,
        public bool $chosen,
        public array $environments,
        public array $items,
    ) {}
}
