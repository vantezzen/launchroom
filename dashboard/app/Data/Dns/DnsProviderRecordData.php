<?php

declare(strict_types=1);

namespace App\Data\Dns;

use Spatie\LaravelData\Data;

/**
 * One record as the DNS provider holds it (D156), read before a change.
 * `content` is the record's value as the provider shows it (an address,
 * a target name, `10 mail.example.com` for MX).
 */
final class DnsProviderRecordData extends Data
{
    public function __construct(
        public string $id,
        public string $type,
        public string $name,
        public string $content,
        public bool $proxied = false,
        /** The provider won't let it be changed through the API. */
        public bool $locked = false,
        public ?string $comment = null,
    ) {}
}
