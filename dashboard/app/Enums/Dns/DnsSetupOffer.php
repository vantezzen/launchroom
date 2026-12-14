<?php

declare(strict_types=1);

namespace App\Enums\Dns;

/**
 * Whether a custom domain offers Set up DNS (D156): `ready` when the team's
 * connection can edit its zone, `connect` when its zone is at Cloudflare
 * and there is no connection yet, `not_covered` when the connection's token
 * doesn't reach the zone.
 */
enum DnsSetupOffer: string
{
    case Ready = 'ready';
    case Connect = 'connect';
    case NotCovered = 'not_covered';
}
