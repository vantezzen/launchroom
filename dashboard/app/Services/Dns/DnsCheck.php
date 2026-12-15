<?php

declare(strict_types=1);

namespace App\Services\Dns;

use App\Contracts\PublicDnsResolver;
use App\Data\Domains\DnsCheckData;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\Domains\DnsLookupStatus;
use App\Support\Hostname;

/**
 * Live DNS checks (docs/05 §5, docs/08 §3.1): does a hostname, or a random
 * name under a wildcard, resolve to the edge servers' addresses? When it
 * resolves elsewhere (a proxy such as Cloudflare, a NAT port forward), an
 * HTTP check ({@see EdgeReachability}) decides whether requests still
 * arrive at one of our servers.
 */
final readonly class DnsCheck
{
    public function __construct(
        private PublicDnsResolver $resolver,
        private EdgeReachability $reachability,
    ) {}

    /**
     * Checks `*.domain` through a name nobody has a record for
     * (`lr-check-<random>.<domain>`), so only a wildcard can answer.
     *
     * @param  list<string>  $expected
     */
    public function wildcard(string $domain, array $expected): DnsCheckData
    {
        return $this->check('lr-check-'.bin2hex(random_bytes(4)).'.'.$domain, $expected, wildcard: true, teamId: null);
    }

    /**
     * A team's domain passes the HTTP check only through one of that
     * team's servers ($teamId); null for install-wide names.
     *
     * @param  list<string>  $expected
     */
    public function hostname(string $hostname, array $expected, ?int $teamId = null): DnsCheckData
    {
        return $this->check($hostname, $expected, wildcard: false, teamId: $teamId);
    }

    /**
     * @param  list<string>  $expected
     */
    private function check(string $hostname, array $expected, bool $wildcard, ?int $teamId): DnsCheckData
    {
        $hostname = Hostname::normalize($hostname);
        $lookup = $this->resolver->lookup($hostname);
        $subject = $wildcard ? 'The wildcard record' : $hostname;
        $expected = array_values(array_unique(array_map($this->canonical(...), $expected)));
        $addresses = array_values(array_unique(array_map($this->canonical(...), $lookup->addresses)));
        $ours = array_values(array_intersect($addresses, $expected));
        $foreign = array_values(array_diff($addresses, $expected));
        $resolved = implode(', ', $addresses);
        $servers = implode(', ', $expected);
        $matching = implode(', ', $ours);
        $others = implode(', ', $foreign);
        $proxy = $ours === [] ? ProxyRanges::provider($addresses) : null;
        // Only when nothing points at us directly: a mix stays a mismatch
        // (some visitors would land on the other address).
        $reach = $lookup->status !== DnsLookupStatus::Error && $addresses !== [] && $ours === []
            ? $this->reachability->check($hostname, $addresses, $teamId)
            : null;
        $via = $proxy === null ? $resolved : "{$proxy}’s proxy";

        [$status, $message] = match (true) {
            $reach?->reached === true => [DnsCheckStatus::Ok, "{$subject} points at {$via}, which forwards to your server {$reach->serverName} (checked over HTTP)."],
            $proxy !== null => [DnsCheckStatus::Proxied, "{$subject} points at {$proxy}’s proxy ({$resolved}). launchroom couldn’t confirm that it forwards to your server: ".($reach->error ?? 'no answer').'.'],
            $lookup->status === DnsLookupStatus::Error => [DnsCheckStatus::Error, 'DNS lookup failed: '.($lookup->error ?? 'no resolver answered').' Try again in a moment.'],
            $addresses === [] => [DnsCheckStatus::Missing, $wildcard
                ? 'No wildcard record yet. DNS changes can take a few minutes (sometimes hours) to show up.'
                : "No A or AAAA record for {$hostname} yet. DNS changes can take a few minutes (sometimes hours) to show up."],
            $expected === [] => [DnsCheckStatus::Unknown, "{$subject} points at {$resolved}, but no edge server has a public address to compare it with."],
            $foreign === [] => [DnsCheckStatus::Ok, "{$subject} points at your server ({$matching})."],
            $ours === [] => [DnsCheckStatus::Mismatch, "{$subject} points at {$others}, not at your server ({$servers})."],
            default => [DnsCheckStatus::Mismatch, "{$subject} also points at {$others}, which is not one of your servers. Remove that record."],
        };

        return new DnsCheckData(
            status: $status,
            hostname: $hostname,
            addresses: $addresses,
            expected: $expected,
            cname: $lookup->cnames[0] ?? null,
            message: $message,
            checkedAt: now()->toIso8601ZuluString(),
            proxy: $proxy,
            reachedOverHttp: $reach?->reached === true,
        );
    }

    private function canonical(string $ip): string
    {
        $packed = @inet_pton($ip);

        return $packed === false ? strtolower($ip) : (string) inet_ntop($packed);
    }
}
