<?php

declare(strict_types=1);

namespace App\Data\Domains;

use Spatie\LaravelData\Data;

/**
 * One rule of a domain's rate limit (D147): `requests` per `windowSeconds`
 * from one visitor (an IPv4 address or an IPv6 /64) under `prefix`, or
 * every request of the domain when `prefix` is null. A burst of up to
 * `requests` at once, then one request every window/requests.
 */
final class DomainRateLimitRuleData extends Data
{
    /** The windows the editor offers (seconds); the protocol allows 1 to 3600. */
    public const array WINDOWS = [10, 60, 600, 3600];

    public function __construct(
        public int $requests,
        public int $windowSeconds,
        public ?string $prefix = null,
    ) {}
}
