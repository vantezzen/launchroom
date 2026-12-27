<?php

declare(strict_types=1);

namespace App\Enums\Imports;

use App\Enums\Attributes\SharedFacts;
use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * State of one import item (docs/25 §5.2), next to its step:
 *
 * pending (queued, or waiting for the items it depends on) → running (its
 * step works) ⇄ waiting (a Needs-you answer or the user's upload) → done;
 * running | waiting → failed (Retry puts it back to pending at the failed
 * step); pending | waiting | failed → skipped; open items → cancelled
 * when the run is.
 */
#[SharedFacts('isSettled')]
enum ImportItemStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Pending = 'pending';
    case Running = 'running';
    case Waiting = 'waiting';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Running, self::Waiting, self::Skipped, self::Cancelled],
            self::Running => [self::Waiting, self::Done, self::Failed, self::Cancelled],
            self::Waiting => [self::Running, self::Failed, self::Skipped, self::Cancelled],
            self::Failed => [self::Pending, self::Skipped, self::Cancelled],
            self::Done, self::Skipped, self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Up next',
            self::Running => 'Importing',
            self::Waiting => 'Needs input',
            self::Done => 'Done',
            self::Failed => 'Failed',
            self::Skipped => 'Skipped',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Nothing more happens to it unless it is retried: the run can finish around it. */
    public function isSettled(): bool
    {
        return in_array($this, [self::Done, self::Failed, self::Skipped, self::Cancelled], true);
    }
}
