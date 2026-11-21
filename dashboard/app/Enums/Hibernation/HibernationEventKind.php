<?php

declare(strict_types=1);

namespace App\Enums\Hibernation;

/**
 * What happened to a hibernation group (Report.hibernationEvents[].kind).
 */
enum HibernationEventKind: string
{
    case Hibernated = 'hibernated';
    case Woke = 'woke';
    case WakeRefused = 'wake_refused';
    case WakeFailed = 'wake_failed';
}
