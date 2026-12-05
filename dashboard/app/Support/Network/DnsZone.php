<?php

declare(strict_types=1);

namespace App\Support\Network;

use App\Enums\Domains\DnsProvider;

/**
 * The zone a hostname lives in ("example.co.uk") and its nameservers.
 */
final readonly class DnsZone
{
    /**
     * @param  list<string>  $nameservers
     */
    public function __construct(
        public string $name,
        public array $nameservers,
    ) {}

    /**
     * The provider the nameservers belong to, when we know it.
     */
    public function provider(): ?DnsProvider
    {
        foreach ($this->nameservers as $nameserver) {
            $provider = DnsProvider::fromNameserver($nameserver);

            if ($provider instanceof DnsProvider) {
                return $provider;
            }
        }

        return null;
    }
}
