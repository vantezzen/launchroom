<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A project at the source and its environments.
 */
final class SourceProject extends Data
{
    /**
     * @param  list<SourceEnvironment>  $environments
     */
    public function __construct(
        public string $ref,
        public string $name,
        public array $environments = [],
    ) {}

    /** The environment that becomes launchroom's production one: the one marked production, else the first. */
    public function production(): ?SourceEnvironment
    {
        foreach ($this->environments as $environment) {
            if ($environment->isProduction) {
                return $environment;
            }
        }

        return $this->environments[0] ?? null;
    }
}
