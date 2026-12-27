<?php

declare(strict_types=1);

namespace App\Enums\Databases;

/**
 * What a `db_maintenance` task does (protocol DBMaintenanceAction, D169).
 */
enum MaintenanceAction: string
{
    /** Measures table sizes, changes nothing. */
    case Inspect = 'inspect';
    /** "Clean up": VACUUM (ANALYZE). */
    case Vacuum = 'vacuum';
    /** "Free up disk space": VACUUM FULL of one table. */
    case VacuumFull = 'vacuum_full';

    /**
     * The task's deadline. A vacuum reads the whole table, a rewrite also
     * writes it: hours for hundreds of GB on a slow disk.
     */
    public function timeoutSeconds(): int
    {
        return match ($this) {
            self::Inspect => 180,
            self::Vacuum => 6 * 3600,
            self::VacuumFull => 12 * 3600,
        };
    }
}
