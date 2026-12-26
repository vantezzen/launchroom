<?php

declare(strict_types=1);

namespace App\Enums\Recoveries;

/**
 * What went wrong before launchroom restarted a live container (D167).
 * Stored: never rename a case value.
 */
enum RecoveryKind: string
{
    /** Its health check kept failing; launchroomd restarted it (D89 liveness). */
    case Unresponsive = 'unresponsive';
    /** It exited with an error; it was started again by itself. */
    case Crashed = 'crashed';
}
