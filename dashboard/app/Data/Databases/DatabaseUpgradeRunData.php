<?php

declare(strict_types=1);

namespace App\Data\Databases;

use App\Enums\Databases\DatabaseUpgradeStatus;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * An upgrade of the database (D148): its steps while it runs, its outcome
 * and, after it succeeded, until when it can be rolled back.
 */
final class DatabaseUpgradeRunData extends Data
{
    /**
     * @param  list<DatabaseUpgradeStepData>  $steps
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $id,
        public DatabaseUpgradeStatus $status,
        public string $from,
        public string $to,
        public array $steps,
        public ?string $error,
        public ?int $tables,
        public ?int $rows,
        public ?int $databases,
        public ?int $durationSeconds,
        public array $warnings,
        public ?string $safetyNote,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public ?CarbonImmutable $retainUntil,
        public bool $canCancel,
        public bool $canRollBack,
        public bool $canKeep,
    ) {}
}
