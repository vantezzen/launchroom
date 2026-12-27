<?php

declare(strict_types=1);

namespace App\Enums\Imports;

use App\Enums\Attributes\SharedFacts;
use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;

/**
 * Lifecycle of an import (docs/25 §5):
 *
 * discovering (the reader reads the source, resumable) → planning (the user
 * chooses and reviews; the plan is recomputed on every change) → running
 * (items advance) ⇄ needs_you (an item waits for an answer) → finished, or
 * finished_with_issues when an item failed or was skipped. A retried item
 * puts a finished_with_issues run back to running. Cancelled from any open
 * state: queued items stop, created projects stay.
 */
#[SharedFacts('isOpen')]
enum ImportRunStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Discovering = 'discovering';
    case Planning = 'planning';
    case Running = 'running';
    case NeedsYou = 'needs_you';
    case Finished = 'finished';
    case FinishedWithIssues = 'finished_with_issues';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Discovering => [self::Planning, self::Cancelled],
            self::Planning => [self::Running, self::Cancelled],
            self::Running => [self::NeedsYou, self::Finished, self::FinishedWithIssues, self::Cancelled],
            self::NeedsYou => [self::Running, self::FinishedWithIssues, self::Cancelled],
            self::FinishedWithIssues => [self::Running],
            self::Finished, self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Discovering => 'Reading',
            self::Planning => 'Review',
            self::Running => 'Importing',
            self::NeedsYou => 'Needs input',
            self::Finished => 'Imported',
            self::FinishedWithIssues => 'Imported with issues',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * Not ended: the source's token is still needed.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Discovering, self::Planning, self::Running, self::NeedsYou];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * Items advance (the tick works on it).
     *
     * @return list<self>
     */
    public static function advancing(): array
    {
        return [self::Running, self::NeedsYou];
    }

    public function isAdvancing(): bool
    {
        return in_array($this, self::advancing(), true);
    }
}
