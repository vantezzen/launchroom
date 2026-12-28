<?php

declare(strict_types=1);

namespace App\Data\Projects;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * "Import a repository" (`POST /projects/import`, flows.md §3): a new project
 * with one service per picked app, the picked databases connected to their
 * apps, and the first deploy started right away ("Create and deploy"), or
 * none with `deploy` false ("Create without deploying", to set variables
 * first).
 */
final class ImportRepositoryData extends Data
{
    /**
     * @param  list<ImportAppData>  $apps
     * @param  list<ImportDatabaseData>  $databases
     */
    public function __construct(
        #[Min(1), Max(100)]
        public string $name,
        public string $repository,
        #[Min(1), Max(255)]
        public string $branch,
        #[Min(1), Max(12)]
        public array $apps,
        #[Max(6)]
        public array $databases = [],
        public bool $deploy = true,
        /** Deploy every push to the branch; off: only when someone deploys. */
        public bool $deployOnPush = true,
        /** A preview for every pull request, with the default preview settings (docs/06 §5). Off unless asked for (D184). */
        public bool $previews = false,
    ) {}
}
