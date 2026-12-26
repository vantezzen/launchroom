<?php

declare(strict_types=1);

namespace App\Enums\Recoveries;

/**
 * What a recovery story is about (D167): a restart after failing health
 * checks or a crash (stored, RecoveryKind), an automatic rollback (D89,
 * from the deployments) or launchroom's own watchdog restarting one of its
 * services (D90, from the dashboard server's report). Not stored.
 */
enum RecoveryStoryKind: string
{
    case Unresponsive = 'unresponsive';
    case Crashed = 'crashed';
    case RolledBack = 'rolled_back';
    case Watchdog = 'watchdog';
}
