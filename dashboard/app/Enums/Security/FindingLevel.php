<?php

declare(strict_types=1);

namespace App\Enums\Security;

/**
 * The three outcomes of a finding (docs/22 §5, D140): "Act now" (stored as
 * `action_needed`) notifies and leads the Security page; "Fixing
 * automatically" is covered by an automatic security fix and shows in the
 * calm "Fixed for you" card; "Worth knowing" is listed quietly. Only "Act
 * now" notifies and counts. Values are stored: never rename them.
 */
enum FindingLevel: string
{
    case ActionNeeded = 'action_needed';
    case Fixing = 'fixing';
    case WorthKnowing = 'worth_knowing';

    public function label(): string
    {
        return match ($this) {
            self::ActionNeeded => 'Act now',
            self::Fixing => 'Fixing automatically',
            self::WorthKnowing => 'Worth knowing',
        };
    }

    /** Higher is more urgent. */
    public function rank(): int
    {
        return match ($this) {
            self::ActionNeeded => 2,
            self::Fixing => 1,
            self::WorthKnowing => 0,
        };
    }
}
