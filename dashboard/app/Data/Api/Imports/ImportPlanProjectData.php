<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use Spatie\LaravelData\Data;

/**
 * One launchroom project the import creates: its services, the source
 * projects it joins and why, and whether it fits a server.
 */
final class ImportPlanProjectData extends Data
{
    /**
     * @param  list<string>  $sourceProjects  refs, the largest first
     * @param  list<ImportPlanServiceData>  $services
     * @param  list<string>  $notes
     * @param  list<string>  $problems  why it doesn't fit a server
     */
    public function __construct(
        public string $key,
        public string $name,
        public array $sourceProjects,
        /** Why source projects were joined ("api and blog both use postgres-main"); null for one source project. */
        public ?string $joinedBecause,
        public array $services,
        public array $notes,
        public bool $fits,
        /** The server it is placed on. */
        public ?string $serverName,
        public int $memoryMb,
        public int $diskMb,
        public array $problems,
    ) {}
}
