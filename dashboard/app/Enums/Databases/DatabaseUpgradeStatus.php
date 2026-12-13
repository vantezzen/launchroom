<?php

declare(strict_types=1);

namespace App\Enums\Databases;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Lifecycle of a major version upgrade of a managed database (D148,
 * docs/14 §15):
 *
 *     preparing → holding → copying → switching → succeeded → completed
 *         │          │         │          │            └──→ rolling_back → rolled_back
 *         └──────────┴─────────┴──────────┴──→ failed      (the old version keeps running)
 *         └──────────┴──→ cancelled                        (before the copy starts)
 *
 * - preparing: the safety backup runs and the new version starts next to
 *   the old one on a new volume (a staged deployment);
 * - holding: the apps that use the database stop;
 * - copying: launchroomd copies every database into the new version and
 *   compares exact row counts;
 * - switching: the old version stops, the service switches to the new
 *   version and volume, the apps start again;
 * - succeeded: the old volume is kept until `retain_until` for a roll back;
 * - rolling_back → rolled_back: the old version and volume run again;
 *   a roll back that fails returns to succeeded (the new version runs);
 * - completed: the old volume was retired (window over, or "Keep").
 */
enum DatabaseUpgradeStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Preparing = 'preparing';
    case Holding = 'holding';
    case Copying = 'copying';
    case Switching = 'switching';
    case Succeeded = 'succeeded';
    case RollingBack = 'rolling_back';
    case RolledBack = 'rolled_back';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Preparing => [self::Holding, self::Failed, self::Cancelled],
            self::Holding => [self::Copying, self::Failed, self::Cancelled],
            self::Copying => [self::Switching, self::Failed],
            self::Switching => [self::Succeeded, self::Failed],
            self::Succeeded => [self::RollingBack, self::Completed],
            self::RollingBack => [self::RolledBack, self::Succeeded],
            self::RolledBack, self::Completed, self::Failed, self::Cancelled => [],
        };
    }

    /** Still working towards the switch (the run's own steps). */
    public function inProgress(): bool
    {
        return in_array($this, [self::Preparing, self::Holding, self::Copying, self::Switching], true);
    }

    /** The database's apps are held: from holding until the switch, and during a roll back. */
    public function holds(): bool
    {
        return in_array($this, [self::Holding, self::Copying, self::Switching, self::RollingBack], true);
    }

    /** Before the copy starts, an upgrade can be cancelled. */
    public function cancellable(): bool
    {
        return in_array($this, [self::Preparing, self::Holding], true);
    }

    /**
     * Statuses that keep another upgrade of the instance from starting (the
     * partial unique index `database_upgrade_runs_one_open`).
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Preparing, self::Holding, self::Copying, self::Switching, self::Succeeded, self::RollingBack];
    }
}
