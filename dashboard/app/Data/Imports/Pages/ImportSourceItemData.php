<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\SourceDatabaseEngine;
use Spatie\LaravelData\Data;

/**
 * One app or database on a source project card (docs/25 §6.3, Choose):
 * what the plan does with it. Keys and counts only, never a value.
 */
final class ImportSourceItemData extends Data
{
    public function __construct(
        public string $ref,
        public string $name,
        /** app | static | worker | cron | image | compose | template | database */
        public string $kind,
        public ?SourceDatabaseEngine $engine,
        public PlannedServiceStatus $status,
        public ?string $reason,
        /** The plan project key it goes into. */
        public ?string $project,
        public int $variables,
        /** Variables whose value the source doesn't hand out. */
        public int $unknownValues,
        public int $domains,
        /** Kind `template`: the launchroom template it becomes (`supabase`). */
        public ?string $template = null,
    ) {}
}
