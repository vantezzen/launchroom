<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use App\Enums\Databases\MaintenanceAction;
use App\Enums\Databases\MaintenanceRefusal;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * TaskCompletion `dbMaintenance` of a `db_maintenance` task (protocol
 * DbMaintenanceResult, D169): the database's sizes after the action, also
 * with a failed task that carries a refusal.
 */
final class DbMaintenanceResult extends Data
{
    /**
     * @param  list<DbTableStat>  $tables  the largest, by size
     */
    public function __construct(
        public MaintenanceAction $action,
        #[Regex(Report::TIME_PATTERN)]
        public string $measuredAt,
        #[Min(0)]
        public int $serverVersion,
        #[Min(0)]
        public int $databaseBytes,
        #[Max(50)]
        public array $tables,
        #[Min(0)]
        public int $tableCount,
        #[Min(0)]
        public int $durationMs,
        #[Min(0)]
        public ?int $freeBytes = null,
        #[Min(0)]
        public ?int $diskBytes = null,
        #[Min(0)]
        public ?int $beforeBytes = null,
        #[Min(0)]
        public ?int $afterBytes = null,
        public ?MaintenanceRefusal $refusal = null,
        #[Min(0)]
        public ?int $neededBytes = null,
    ) {}
}
