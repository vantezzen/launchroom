<?php

declare(strict_types=1);

namespace App\Enums\Storage;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * One service moving to another storage of its server (D170, docs/14 §19).
 * Until `switching` the old location is untouched and current.
 *
 *     copying → stopping → finishing → switching → succeeded
 *        │          └──────────┴→ reverting → cancelled | failed
 *        ├→ waiting → copying (after a yes)
 *        └→ cancelled | failed      switching → unhealthy → succeeded
 *                                                  ⇅
 *                                             going_back → rolled_back
 */
enum StorageMoveStatus: string implements HasTransitionTable
{
    use HasTransitions;

    /** The service runs while its data is copied. */
    case Copying = 'copying';
    /** The last changes would stop the service for longer than agreed; it runs until someone decides. */
    case Waiting = 'waiting';
    /** Held; waits until no container of it runs. */
    case Stopping = 'stopping';
    /** Held; copies what changed and compares both sides. */
    case Finishing = 'finishing';
    /** The old location starts again. */
    case Reverting = 'reverting';
    /** The new location is current; waits until the service is healthy. */
    case Switching = 'switching';
    /** The service doesn't run on the new location; the user decides. */
    case Unhealthy = 'unhealthy';
    case GoingBack = 'going_back';
    case Succeeded = 'succeeded';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
    case RolledBack = 'rolled_back';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Copying => [self::Waiting, self::Stopping, self::Cancelled, self::Failed],
            self::Waiting => [self::Copying, self::Cancelled, self::Failed],
            self::Stopping => [self::Finishing, self::Reverting],
            self::Finishing => [self::Switching, self::Reverting],
            self::Reverting => [self::Cancelled, self::Failed],
            self::Switching => [self::Succeeded, self::Unhealthy],
            self::Unhealthy => [self::Succeeded, self::GoingBack],
            self::GoingBack => [self::RolledBack, self::Unhealthy],
            self::Succeeded, self::Cancelled, self::Failed, self::RolledBack => [],
        };
    }

    /**
     * Statuses that keep another move of the service from starting (the
     * partial unique index `storage_moves_one_open`).
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return self::nonTerminal();
    }

    /**
     * The service is stopped for the move or starts again after it, all as planned.
     *
     * @return list<self>
     */
    public static function underway(): array
    {
        return [self::Stopping, self::Finishing, self::Reverting, self::Switching, self::GoingBack];
    }

    public function cancellable(): bool
    {
        return in_array($this, [self::Copying, self::Waiting, self::Stopping, self::Finishing], true);
    }

    /** The service's workloads stay out of the desired state (`going_back` only until they stopped). */
    public function holds(): bool
    {
        return in_array($this, [self::Stopping, self::Finishing, self::GoingBack], true);
    }

    /** The unfinished target isn't current yet and nothing may use it. */
    public function beforeSwitch(): bool
    {
        return in_array($this, [self::Copying, self::Waiting, self::Stopping, self::Finishing, self::Reverting], true);
    }
}
