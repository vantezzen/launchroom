<?php

declare(strict_types=1);

namespace App\Enums\Domains;

/**
 * How a domain's bot protection acts (D158). Off is no bot protection at
 * all (RouteSpec.botCheck omitted); log and on are the protocol's modes.
 */
enum BotCheckMode: string
{
    case Log = 'log';
    case On = 'on';

    public function label(): string
    {
        return match ($this) {
            self::Log => 'Log only',
            self::On => 'On',
        };
    }
}
