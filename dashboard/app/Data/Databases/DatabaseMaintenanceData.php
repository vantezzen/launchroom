<?php

declare(strict_types=1);

namespace App\Data\Databases;

use Spatie\LaravelData\Data;

/**
 * A managed database's Maintenance settings page (D169, docs/08 §16.1).
 */
final class DatabaseMaintenanceData extends Data
{
    /**
     * @param  list<DatabaseTableData>  $tables
     */
    public function __construct(
        public string $engineLabel,
        public string $serverName,
        /** Why nothing can run now, null when it can. */
        public ?string $unavailable,
        /** Reading the tables needs no wake-up: the page may measure on its own. */
        public bool $awake,
        /** A measurement is on its way. */
        public bool $measuring,
        /** Why the last measurement failed. */
        public ?string $measureError,
        public ?string $measuredAt,
        public ?int $databaseBytes,
        public ?int $freeBytes,
        public ?int $diskBytes,
        public int $tableCount,
        public array $tables,
        public ?DatabaseMaintenanceRunData $run,
    ) {}
}
