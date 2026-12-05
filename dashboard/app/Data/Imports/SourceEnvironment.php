<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * One environment of a source project. `sharedVariables` are the
 * variables the platform keeps above services (project, environment or
 * team scope, merged by the reader); services read them only through
 * references, like launchroom's shared variables.
 */
final class SourceEnvironment extends Data
{
    /**
     * @param  list<SourceService>  $services
     * @param  list<SourceDatabase>  $databases
     * @param  list<SourceVariable>  $sharedVariables
     */
    public function __construct(
        public string $ref,
        public string $name,
        public bool $isProduction = false,
        public array $services = [],
        public array $databases = [],
        public array $sharedVariables = [],
        /** A short-lived environment (a pull request's): it becomes preview settings, never a launchroom environment. */
        public bool $ephemeral = false,
    ) {}
}
