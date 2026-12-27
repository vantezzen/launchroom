<?php

declare(strict_types=1);

namespace App\Enums\Systems;

use App\Enums\StatusTone;

/**
 * The systems badge's state (D167): nothing waits for a person, something
 * does, or the team has nothing running yet (no approved server).
 */
enum SystemState: string
{
    case Ok = 'ok';
    case NeedsYou = 'needs_you';
    case Empty = 'empty';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'All systems ok',
            self::NeedsYou => 'Needs attention',
            self::Empty => 'Nothing running yet',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::Ok => StatusTone::Active,
            self::NeedsYou => StatusTone::Warning,
            self::Empty => StatusTone::Idle,
        };
    }
}
