<?php

declare(strict_types=1);

namespace App\Enums\Databases;

/**
 * Why a maintenance action didn't run or was stopped (protocol
 * DBMaintenanceRefusal, D169).
 */
enum MaintenanceRefusal: string
{
    case NoSpace = 'no_space';
    case SpaceRanOut = 'space_ran_out';
    case FreeUnknown = 'free_unknown';
    case TableMissing = 'table_missing';
    case Locked = 'locked';
    case Busy = 'busy';
}
