<?php

declare(strict_types=1);

namespace App\Enums\Domains;

/**
 * How a domain's rate limit acts (D147). Off is no rate limit at all
 * (RouteSpec.rateLimit omitted); log and block are the protocol's modes.
 */
enum RateLimitMode: string
{
    case Log = 'log';
    case Block = 'block';

    public function label(): string
    {
        return match ($this) {
            self::Log => 'Log only',
            self::Block => 'Block',
        };
    }
}
