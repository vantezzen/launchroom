<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Imports\ImportServerData;
use App\Drivers\DatabaseEngines\DatabaseEngines;

/**
 * What the planner knows about the team, read from the database by the
 * caller so the planner stays pure (docs/25 §3.4).
 */
final readonly class PlannerContext
{
    /**
     * @param  list<ImportServerData>  $servers  the team's servers that run apps
     * @param  array<string, string>  $repositories  SourceGit::lookupKey() => picker repository id the team's connections reach
     * @param  list<string>  $registries  registry hosts the team has sign-in details for (D91)
     * @param  list<string>  $projectNames  names of the team's projects
     * @param  list<string>  $hostnames  custom domains in use on the install
     * @param  list<string>  $imported  source refs an earlier import from this source created (`services.imported_from`)
     */
    public function __construct(
        public DatabaseEngines $engines,
        public array $servers = [],
        public int $replicaMemoryMb = 128,
        public array $repositories = [],
        public array $registries = [],
        public array $projectNames = [],
        public array $hostnames = [],
        public array $imported = [],
        /** The account or panel address the source was read from (`imported_from.scope`). */
        public ?string $scope = null,
    ) {}
}
