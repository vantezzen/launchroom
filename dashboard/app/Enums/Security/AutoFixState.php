<?php

declare(strict_types=1);

namespace App\Enums\Security;

/**
 * Whether an automatic security fix (D140, docs/22 §5.7) handles a finding:
 * `expected` (launchroom will patch it, no attempt recorded yet) and
 * `pending` (a patched build or deployment is on its way) cover it, so it
 * is "Fixing automatically"; `failed` (the attempt failed, rolled back or
 * didn't remove the version), `stalled` (expected or pending for too long)
 * and `none` (nothing will patch it) leave it to the urgency rules.
 */
enum AutoFixState: string
{
    case Expected = 'expected';
    case Pending = 'pending';
    case Failed = 'failed';
    case Stalled = 'stalled';
    case None = 'none';

    public function covers(): bool
    {
        return $this === self::Expected || $this === self::Pending;
    }
}
