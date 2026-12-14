<?php

declare(strict_types=1);

namespace App\Data\Dns;

use App\Enums\DnsProvider;
use Spatie\LaravelData\Data;

/**
 * What Set up DNS would change (D156, docs/05 §5.1), shown before the one
 * confirm. `fingerprint` covers the records read and the changes: applying
 * re-reads the provider and refuses when it differs.
 */
final class DnsSetupPlanData extends Data
{
    /**
     * @param  list<DnsHostPlanData>  $hosts
     */
    public function __construct(
        public DnsProvider $provider,
        public array $hosts,
        /** Through Cloudflare's proxy (the toggle's value). */
        public bool $proxied,
        public int $changeCount,
        public string $fingerprint,
    ) {}
}
