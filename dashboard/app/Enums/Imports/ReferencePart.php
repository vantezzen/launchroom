<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What a source reference reads from its target (docs/25 §3.3), named
 * neutrally by the reader so the planner never parses platform syntax:
 * a database's connection parts, a service's private or public host and
 * port, or another variable by its key (`value`).
 */
enum ReferencePart: string
{
    case Url = 'url';
    case Host = 'host';
    case Port = 'port';
    case User = 'user';
    case Password = 'password';
    case Database = 'database';
    case PrivateHost = 'private_host';
    case PublicHost = 'public_host';
    case Value = 'value';
}
