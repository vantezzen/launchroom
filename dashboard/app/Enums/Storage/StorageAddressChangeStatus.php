<?php

declare(strict_types=1);

namespace App\Enums\Storage;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * A network storage getting another address by hand (D170, docs/14 §19.8).
 * Nothing changes before the same storage was found at the new one.
 *
 *     checking → stopping → done
 *         └→ failed | cancelled ←┘
 */
enum StorageAddressChangeStatus: string implements HasTransitionTable
{
    use HasTransitions;

    /** A server looks for the storage at the new address. Services run. */
    case Checking = 'checking';
    /** Every service with data on it is held until none runs. */
    case Stopping = 'stopping';
    case Done = 'done';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Checking => [self::Stopping, self::Failed, self::Cancelled],
            self::Stopping => [self::Done, self::Failed, self::Cancelled],
            self::Done, self::Failed, self::Cancelled => [],
        };
    }
}
