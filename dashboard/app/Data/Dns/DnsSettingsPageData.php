<?php

declare(strict_types=1);

namespace App\Data\Dns;

use Spatie\LaravelData\Data;

/**
 * Props of `settings/dns` (D156).
 */
final class DnsSettingsPageData extends Data
{
    public function __construct(
        public ?DnsConnectionData $cloudflare,
        public bool $canManage,
        /** Cloudflare's create-token page with Zone Read and DNS Edit filled in. */
        public string $tokenUrl,
        /** The instance's certificate token is a Cloudflare token this user may copy (instance owners). */
        public bool $certificateTokenAvailable,
    ) {}
}
