<?php

declare(strict_types=1);

namespace App\Enums\Dns;

/**
 * What Set up DNS does to one record (D156, docs/05 §5.1).
 */
enum DnsRecordChange: string
{
    /** A new record. */
    case Add = 'add';
    /** An existing A, AAAA or CNAME record of the same type gets a new value. */
    case Replace = 'replace';
    /** An A, AAAA or CNAME record of the domain's own name that would send visitors elsewhere. */
    case Remove = 'remove';
    /** Only Cloudflare's proxy changes (DNS only ↔ through Cloudflare). */
    case Proxy = 'proxy';
    /** Already right. */
    case Keep = 'keep';

    public function changes(): bool
    {
        return $this !== self::Keep;
    }
}
