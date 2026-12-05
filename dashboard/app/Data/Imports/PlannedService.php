<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\PlannedServiceStatus;
use Spatie\LaravelData\Data;

/**
 * What became of one source service or database (the Choose cards and
 * Review, docs/25 §6): where it goes (`project`, `key` in that project's
 * blueprint), or why it doesn't.
 */
final class PlannedService extends Data
{
    public function __construct(
        public string $ref,
        public string $name,
        public string $sourceProject,
        public PlannedServiceStatus $status,
        public bool $database = false,
        public ?string $project = null,
        public ?string $key = null,
        public ?string $reason = null,
    ) {}
}
