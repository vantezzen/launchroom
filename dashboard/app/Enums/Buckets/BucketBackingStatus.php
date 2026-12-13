<?php

declare(strict_types=1);

namespace App\Enums\Buckets;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Where a Bucket service's files are in an environment that uses (or moves
 * to or from) an external provider (D150, docs/14 §16). The row exists only
 * while a provider is involved; "on this server" is no row.
 *
 *     copying ──→ active ──→ returning ──→ (row deleted: on this server)
 *        │  ↑                 │    ↑ │
 *        ↓  │                 ↓    │ └──→ active   (cancel: stay at the provider)
 *     copy_failed          return_failed ──→ active
 *
 * - copying: the files are copied to the provider; apps still use the
 *   bucket on this server. Without a copy the row starts active.
 * - active: the files live at the provider; nothing runs on the server for
 *   the service and apps get the provider's address and keys.
 * - returning: the bucket on this server starts again (a deploy) and the
 *   files are copied back from the provider; apps keep the provider until
 *   the copy is done.
 * - copy_failed / return_failed: the copy stopped; a retry continues where
 *   it stopped (objects already there are skipped).
 */
enum BucketBackingStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Copying = 'copying';
    case CopyFailed = 'copy_failed';
    case Active = 'active';
    case Returning = 'returning';
    case ReturnFailed = 'return_failed';

    public function label(): string
    {
        return match ($this) {
            self::Copying => 'Copying files to the provider',
            self::CopyFailed => 'Copy to the provider stopped',
            self::Active => 'At the provider',
            self::Returning => 'Copying files back',
            self::ReturnFailed => 'Copy back stopped',
        };
    }

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Copying => [self::Active, self::CopyFailed],
            self::CopyFailed => [self::Copying],
            self::Active => [self::Returning],
            self::Returning => [self::ReturnFailed, self::Active],
            self::ReturnFailed => [self::Returning, self::Active],
        };
    }

    /** Apps use the provider (its address and keys are in the variables). */
    public function appsUseProvider(): bool
    {
        return in_array($this, [self::Active, self::Returning, self::ReturnFailed], true);
    }

    /** The bucket on this server runs (before the switch, or to receive the files back). */
    public function runsOnServer(): bool
    {
        return $this !== self::Active;
    }

    /** A copy is running (or waits for the bucket on this server to run). */
    public function copying(): bool
    {
        return $this === self::Copying || $this === self::Returning;
    }
}
