<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * How a wake ended (Report.hibernation[].lastWake.outcome).
 */
enum HibernationOutcome: string
{
    case Ready = 'ready';
    case Refused = 'refused';
    case Failed = 'failed';
}
