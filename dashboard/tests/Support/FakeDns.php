<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\DnsZoneResolver;
use App\Contracts\PublicDnsResolver;
use App\Enums\Domains\DnsLookupStatus;
use App\Support\Network\DnsLookup;
use App\Support\Network\DnsZone;

/**
 * Public DNS for tests: every test starts with an empty zone (NXDOMAIN) so
 * nothing ever queries a real resolver. `FakeDns::set()` adds answers;
 * a name under a `*.` entry matches it like a wildcard record.
 * `FakeDns::setZone()` adds a DNS zone with its nameservers (none by default).
 */
final class FakeDns implements DnsZoneResolver, PublicDnsResolver
{
    /** @var array<string, DnsLookup> */
    private array $zone = [];

    /** @var array<string, list<string>> */
    private array $zones = [];

    /** @var list<string> */
    public array $queried = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(PublicDnsResolver::class, $fake);
        app()->instance(DnsZoneResolver::class, $fake);

        return $fake;
    }

    public static function current(): self
    {
        $fake = resolve(PublicDnsResolver::class);

        return $fake instanceof self ? $fake : self::install();
    }

    /**
     * @param  list<string>  $addresses
     * @param  list<string>  $cnames
     */
    public static function set(string $name, array $addresses, array $cnames = []): void
    {
        self::current()->zone[$name] = DnsLookup::found($addresses, $cnames);
    }

    /**
     * @param  list<string>  $nameservers
     */
    public static function setZone(string $name, array $nameservers): void
    {
        self::current()->zones[$name] = $nameservers;
    }

    public static function fail(string $name, string $error = 'timed out'): void
    {
        self::current()->zone[$name] = DnsLookup::failed($error);
    }

    public function lookup(string $hostname): DnsLookup
    {
        $this->queried[] = $hostname;

        if (isset($this->zone[$hostname])) {
            return $this->zone[$hostname];
        }

        $parent = substr($hostname, (int) strpos($hostname, '.') + 1);

        return $this->zone['*.'.$parent] ?? new DnsLookup(DnsLookupStatus::NxDomain);
    }

    public function zone(string $hostname): ?DnsZone
    {
        $labels = explode('.', $hostname);

        for ($i = 0, $n = count($labels); $i < $n - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));

            if (isset($this->zones[$name])) {
                return new DnsZone($name, $this->zones[$name]);
            }
        }

        return null;
    }
}
