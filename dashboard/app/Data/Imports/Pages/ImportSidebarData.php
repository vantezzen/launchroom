<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\ImportRunStatus;
use Spatie\LaravelData\Data;

/**
 * The sidebar entry of the current team's newest running import (shared prop `import`).
 */
final class ImportSidebarData extends Data
{
    public function __construct(
        public string $id,
        public ImportRunStatus $status,
        public string $label,
        public int $projectsReady,
        public int $projectsTotal,
        public string $href,
    ) {}
}
