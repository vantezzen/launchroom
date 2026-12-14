<?php

declare(strict_types=1);

namespace App\Enums\Buckets;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * A Bucket service's standby copy on another server (D160, docs/14 §17).
 *
 *     copying ──→ active ──→ rejoining ──→ active
 *
 * - copying: the first complete pass hasn't finished yet; the copy can't
 *   be used.
 * - active: a pass completed; the copy is at most "now − last synced" behind
 *   and can take over when the primary's server is offline.
 * - rejoining: the copy took over (failover); the old primary's server holds
 *   the copy now and joins once it is back: files only it holds are copied
 *   to the new primary first (reclaim), then it is kept in sync.
 */
enum BucketStandbyStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Copying = 'copying';
    case Active = 'active';
    case Rejoining = 'rejoining';

    public function label(): string
    {
        return match ($this) {
            self::Copying => 'Copying the files',
            self::Active => 'Kept in sync',
            self::Rejoining => 'Waiting for the old server',
        };
    }

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Copying => [self::Active],
            self::Active => [self::Rejoining],
            self::Rejoining => [self::Active],
        };
    }
}
