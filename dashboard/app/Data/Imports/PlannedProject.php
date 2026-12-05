<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\ProjectBlueprint;
use Spatie\LaravelData\Data;

/**
 * One launchroom project the import creates (docs/25 §3.4): its blueprint
 * (values replaced by `literals`), the source projects it joins and why,
 * notes about the project as a whole and whether it fits a server.
 */
final class PlannedProject extends Data
{
    /**
     * @param  list<string>  $sourceProjects  refs, the largest (whose name it takes) first
     * @param  list<PlannedLiteral>  $literals
     * @param  list<BlueprintNote>  $notes
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProjectBlueprint $blueprint,
        public array $sourceProjects,
        public PlanFit $fit,
        public array $literals = [],
        /** Why source projects were joined ("api and blog both use postgres-main"); null when it is one source project. */
        public ?string $joinedBecause = null,
        public array $notes = [],
    ) {}
}
