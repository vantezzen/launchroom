<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Data\Blueprints\BlueprintNote;
use Spatie\LaravelData\Data;

/**
 * A lasting non-production environment of a source project (a staging
 * environment, docs/25 §3.5) that becomes a launchroom persistent
 * environment of the planned project: created from production (settings,
 * fresh database credentials, empty volumes), then given the values that
 * differ from production (`literals`, by ref) and its own data items.
 * References in production's values are environment-relative, so they
 * point at this environment's databases by themselves.
 */
final class PlannedEnvironment extends Data
{
    /**
     * @param  list<PlannedLiteral>  $literals  values targeted at this environment (service key + variable key)
     * @param  list<BlueprintNote>  $notes
     */
    public function __construct(
        /** `env:<project key>:<slug>`. */
        public string $key,
        public string $project,
        /** The launchroom environment's name. */
        public string $name,
        /** The source environment's ref. */
        public string $source,
        public array $literals = [],
        public array $notes = [],
    ) {}
}
