<?php

declare(strict_types=1);

namespace App\Enums\Alerts;

/**
 * What exactly an alert of a rule with more than one cause is about, stored
 * with the alert so the chip's word never comes from parsing its title.
 */
enum AlertKind: string
{
    case Unhealthy = 'unhealthy';
    case Restarting = 'restarting';
    /** `deploy_failed` raised by a probation rollback: the new version went live, then launchroom put the old one back. */
    case RolledBack = 'rolled_back';

    public function label(): string
    {
        return match ($this) {
            self::Unhealthy => 'Unhealthy',
            self::Restarting => 'Restarting',
            self::RolledBack => 'Rolled back',
        };
    }
}
