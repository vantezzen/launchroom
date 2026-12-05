<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * Where a service's code lives: the provider (`github`, `gitlab`, `gitea`,
 * `bitbucket`, `git`), the repository (`owner/name`, or the clone URL for
 * plain git), the branch and the root directory ('' = the repository root).
 */
final class SourceGit extends Data
{
    public function __construct(
        public string $provider,
        public string $repository,
        public ?string $branch = null,
        public string $rootDirectory = '',
    ) {}

    /** The key App\Support\Imports\PlannerContext::$repositories is looked up by. */
    public function lookupKey(): string
    {
        return strtolower($this->provider.':'.$this->repository);
    }
}
