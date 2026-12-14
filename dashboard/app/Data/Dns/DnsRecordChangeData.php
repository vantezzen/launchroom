<?php

declare(strict_types=1);

namespace App\Data\Dns;

use App\Enums\Dns\DnsRecordChange;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;

/**
 * One line of the Set up DNS diff (D156): "Replace A @ 203.0.113.9 with
 * 198.51.100.4". `name` is the full hostname; the UI shows it relative to
 * the zone.
 */
final class DnsRecordChangeData extends Data
{
    public function __construct(
        public DnsRecordChange $change,
        /** A, AAAA or CNAME: the only types launchroom writes. */
        public string $type,
        public string $name,
        /** The value now (Replace, Remove, Proxy, Keep). */
        public ?string $from,
        /** The value after (Add, Replace, Proxy, Keep). */
        public ?string $to,
        /** Through Cloudflare's proxy after the change (Cloudflare only). */
        public bool $proxied = false,
        /** The provider's record id (Replace, Remove, Proxy); not shown. */
        #[Hidden]
        public ?string $recordId = null,
    ) {}
}
