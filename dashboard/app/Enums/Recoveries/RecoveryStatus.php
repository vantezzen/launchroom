<?php

declare(strict_types=1);

namespace App\Enums\Recoveries;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Where a recovery story stands (D167). Only `recovered` is ever shown:
 * a watch that heals without a restart is deleted, and a container that
 * fails again within minutes is `relapsed` (its status says Crashed or
 * Unhealthy instead, so it isn't a story).
 */
enum RecoveryStatus: string implements HasTransitionTable
{
    use HasTransitions;

    /** Failing; nothing done yet. */
    case Watching = 'watching';
    /** Restarted; waiting for the health check (or the next minutes) to say it runs. */
    case Restarting = 'restarting';
    case Recovered = 'recovered';
    case Relapsed = 'relapsed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Watching => [self::Restarting, self::Relapsed],
            self::Restarting => [self::Recovered, self::Relapsed],
            self::Recovered => [self::Relapsed],
            self::Relapsed => [],
        };
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Watching, self::Restarting];
    }
}
