<?php

declare(strict_types=1);

namespace App\Data\Domains;

use App\Support\Protocol\Limits;
use Spatie\LaravelData\Data;

/**
 * How many routing rules a domain may have (the protocol limits, docs/05 §5).
 */
final class RoutingLimitsData extends Data
{
    public function __construct(
        public int $headers = Limits::ROUTE_HEADERS,
        public int $paths = Limits::ROUTE_PATHS,
        public int $allowFrom = Limits::ROUTE_ALLOW_FROM,
        public int $exceptions = Limits::PROTECTION_EXCEPTIONS,
        public int $rateLimitRules = Limits::RATE_LIMIT_RULES,
        public int $rateLimitExcept = Limits::RATE_LIMIT_EXCEPT,
        public int $rateLimitRequests = Limits::RATE_LIMIT_REQUESTS,
        public int $botCheckExcept = Limits::BOT_CHECK_EXCEPT,
    ) {}
}
