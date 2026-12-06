<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use Spatie\LaravelData\Data;

/**
 * One logical database whose data comes across, and how.
 */
final class ImportPlanDataItemData extends Data
{
    public function __construct(
        public string $key,
        public string $project,
        /** The database service's key in the project. */
        public string $service,
        /** The source database's ref. */
        public string $source,
        public DataPath $path,
        public ?string $sourceDatabase,
        public ?string $targetDatabase,
        public ?DataUnlock $unlock,
        public ?int $expectedBytes,
        /** The question it waits for. */
        public ?string $question,
        /** The planned environment it fills; null: production. */
        public ?string $environment,
    ) {}
}
