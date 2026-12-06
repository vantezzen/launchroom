<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use Spatie\LaravelData\Data;

/**
 * A lasting environment (staging) the import creates next to production.
 */
final class ImportPlanEnvironmentData extends Data
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public string $key,
        /** The planned project's key. */
        public string $project,
        public string $name,
        /** The source environment's ref (for `leaveOut`). */
        public string $source,
        public array $notes,
    ) {}
}
