<?php

declare(strict_types=1);

namespace App\Enums\Security;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Outcome of an automatic security fix (D140, docs/22 §5.7): pending while
 * the patched build and deployment run, then deployed (live) or failed (the
 * build or the deploy failed, or it rolled back). A new attempt is a new
 * row, so both ends are terminal.
 */
enum SecurityPatchStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Pending = 'pending';
    case Deployed = 'deployed';
    case Failed = 'failed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Deployed, self::Failed],
            self::Deployed, self::Failed => [],
        };
    }
}
