<?php

declare(strict_types=1);

namespace App\Enums\Servers;

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasTransitionTable;
use App\Enums\StatusTone;

/**
 * A server added with "Put a public server in front" (D151, docs/05 §4.4):
 *
 *     checking → moved
 *        ↓        ↑
 *     unreachable
 *
 * checking: joined, the dashboard checks that the internet reaches it on
 * port 80. unreachable: the check keeps failing (a provider firewall closes
 * ports 80 and 443); it retries. moved: the check passed and the edge role
 * of the team's servers behind NAT moved here (terminal).
 */
enum PublicEntryStatus: string implements HasTransitionTable
{
    use HasTransitions;

    case Checking = 'checking';
    case Unreachable = 'unreachable';
    case Moved = 'moved';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Checking => [self::Unreachable, self::Moved],
            self::Unreachable => [self::Moved],
            self::Moved => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Checking that the internet reaches it',
            self::Unreachable => 'The internet can’t reach it yet',
            self::Moved => 'Receives public traffic',
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::Checking => StatusTone::Progress,
            self::Unreachable => StatusTone::Warning,
            self::Moved => StatusTone::Active,
        };
    }
}
