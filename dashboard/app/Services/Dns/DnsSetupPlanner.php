<?php

declare(strict_types=1);

namespace App\Services\Dns;

use App\Data\Dns\DnsHostPlanData;
use App\Data\Dns\DnsProviderRecordData;
use App\Data\Dns\DnsRecordChangeData;
use App\Data\Dns\DnsSetupPlanData;
use App\Data\Dns\DnsZoneData;
use App\Enums\DnsProvider;
use App\Enums\DomainKind;
use App\Exceptions\DecryptionFailed;
use App\Exceptions\DnsProviderFailed;
use App\Exceptions\DomainRuleViolation;
use App\Models\Dns\DnsConnection;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Services\Crypto\SealedColumns;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use App\Support\Dns\DnsRecordDiff;
use Illuminate\Support\Collection;

/**
 * Computes what Set up DNS would change (D156, docs/05 §5.1): for each
 * domain, and the www name that redirects to it, the records the team's
 * connection reads from the provider and the diff to the records that send
 * visitors to the team's servers (the CNAME to the service's generated
 * name below a zone apex, else A/AAAA to the edges, as the domain card
 * recommends). Reads only; the caller authorized every domain.
 */
final readonly class DnsSetupPlanner
{
    public function __construct(
        private CloudflareDnsApi $cloudflare,
        private SealedColumns $sealed,
        private EdgeAddresses $edges,
    ) {}

    /**
     * @param  Collection<int, Domain>  $domains  custom domains of the connection's team
     *
     * @throws DomainRuleViolation
     */
    public function plan(DnsConnection $connection, Collection $domains, ?bool $proxied): DnsSetupPlanData
    {
        $token = $this->token($connection);
        $hosts = $this->hosts($connection, $domains);
        $addresses = $this->edges->records($connection->team_id);
        $targets = $this->cnameTargets($hosts);
        $existing = [];
        $usedBy = [];

        try {
            foreach ($hosts as $hostname => $domain) {
                $zone = $connection->zoneFor($hostname);

                if (! $zone instanceof DnsZoneData || ! $zone->active) {
                    continue;
                }

                $usedBy[$zone->id] ??= [
                    ...$this->cloudflare->recordsOfType($token, $zone->id, 'MX'),
                    ...$this->cloudflare->recordsOfType($token, $zone->id, 'SRV'),
                ];
                $existing[$hostname] = $this->cloudflare->records($token, $zone->id, $hostname);
            }
        } catch (DnsProviderFailed $failed) {
            throw DomainRuleViolation::on('general', $failed->getMessage());
        }

        $proxied ??= $this->proxiedNow($existing, $domains);
        $plans = [];

        foreach ($hosts as $hostname => $domain) {
            $zone = $connection->zoneFor($hostname);

            if (! $zone instanceof DnsZoneData || ! $zone->active) {
                $plans[] = new DnsHostPlanData($hostname, $domain->public_id, $zone?->name, refusal: $zone instanceof DnsZoneData
                    ? "Cloudflare doesn’t serve {$zone->name} yet (the zone isn’t active). Finish adding it in Cloudflare first."
                    : "The token can’t change DNS for {$hostname}. Add its zone to the token in Cloudflare, then verify it again in Settings → DNS.");

                continue;
            }

            $plan = DnsRecordDiff::plan(
                hostname: $hostname,
                domainId: $domain->public_id,
                zone: $zone->name,
                cnameTarget: $hostname === $zone->name ? null : ($targets[$domain->service_instance_id] ?? null),
                addresses: $addresses,
                existing: $existing[$hostname] ?? [],
                usedBy: $this->usedBy($usedBy[$zone->id] ?? [], $hostname),
                proxied: $proxied,
                proxyMatters: $connection->provider === DnsProvider::Cloudflare,
            );
            $plan->zoneId = $zone->id;
            $plans[] = $plan;
        }

        return new DnsSetupPlanData(
            provider: $connection->provider,
            hosts: $plans,
            proxied: $proxied,
            changeCount: array_sum(array_map(static fn (DnsHostPlanData $plan): int => $plan->changeCount(), $plans)),
            fingerprint: $this->fingerprint($plans, $proxied),
        );
    }

    /**
     * @throws DomainRuleViolation
     */
    private function token(DnsConnection $connection): string
    {
        try {
            $token = $this->sealed->reveal($connection, 'token');
        } catch (DecryptionFailed) {
            $token = null;
        }

        if ($token === null || $token === '') {
            throw DomainRuleViolation::on('general', 'The Cloudflare token can’t be read. Connect Cloudflare again in Settings → DNS.');
        }

        return $token;
    }

    /**
     * Each domain's name, plus the www name that redirects to it (it needs
     * records too), keyed by hostname.
     *
     * @param  Collection<int, Domain>  $domains
     * @return array<string, Domain>
     */
    private function hosts(DnsConnection $connection, Collection $domains): array
    {
        $hosts = [];

        foreach ($domains as $domain) {
            if ($domain->kind !== DomainKind::Custom || $domain->team_id !== $connection->team_id) {
                throw DomainRuleViolation::on('domains', 'Only the team’s own domains can be set up.');
            }

            $hosts[$domain->hostname] = $domain;
        }

        $redirects = Domain::query()
            ->where('team_id', $connection->team_id)
            ->where('kind', DomainKind::Custom->value)
            ->whereIn('service_instance_id', $domains->pluck('service_instance_id')->unique()->values()->all())
            ->whereIn('hostname', $domains->map(static fn (Domain $domain): string => 'www.'.$domain->hostname)->all())
            ->get();

        foreach ($redirects as $redirect) {
            if ($redirect->redirect_to !== null && 'www.'.$redirect->redirect_to === $redirect->hostname) {
                $hosts[$redirect->hostname] ??= $redirect;
            }
        }

        ksort($hosts);

        return $hosts;
    }

    /**
     * The generated name under the platform domain per service instance:
     * a CNAME to it follows added or replaced edges (docs/05 §5).
     *
     * @param  array<string, Domain>  $hosts
     * @return array<int, string>
     */
    private function cnameTargets(array $hosts): array
    {
        $appsDomain = InstanceSettings::current()->apps_domain;

        if (! is_string($appsDomain) || $appsDomain === '') {
            return [];
        }

        $targets = [];
        $generated = Domain::query()
            ->whereIn('service_instance_id', array_values(array_unique(array_map(static fn (Domain $domain): int => $domain->service_instance_id, $hosts))))
            ->where('kind', DomainKind::Generated->value)
            ->orderBy('id')
            ->get(['service_instance_id', 'hostname']);

        foreach ($generated as $domain) {
            if (str_ends_with($domain->hostname, '.'.$appsDomain)) {
                $targets[$domain->service_instance_id] ??= $domain->hostname;
            }
        }

        return $targets;
    }

    /**
     * Through Cloudflare unless told otherwise when a record of these names
     * is proxied now or the DNS check already sees Cloudflare (D147);
     * otherwise DNS only.
     *
     * @param  array<string, list<DnsProviderRecordData>>  $existing
     * @param  Collection<int, Domain>  $domains
     */
    private function proxiedNow(array $existing, Collection $domains): bool
    {
        foreach ($existing as $records) {
            foreach ($records as $record) {
                if ($record->proxied && in_array($record->type, DnsRecordDiff::TYPES, true)) {
                    return true;
                }
            }
        }

        return $domains->contains(static fn (Domain $domain): bool => $domain->verification?->proxy === 'Cloudflare');
    }

    /**
     * MX and SRV records whose target is $hostname, as "MX <name>".
     *
     * @param  list<DnsProviderRecordData>  $records
     * @return list<string>
     */
    private function usedBy(array $records, string $hostname): array
    {
        $out = [];

        foreach ($records as $record) {
            $parts = preg_split('/\s+/', trim($record->content)) ?: [];
            $target = strtolower(rtrim((string) end($parts), '.'));

            if ($target === $hostname) {
                $out[] = "The {$record->type} record of {$record->name}";
            }
        }

        return $out;
    }

    /**
     * @param  list<DnsHostPlanData>  $plans
     */
    private function fingerprint(array $plans, bool $proxied): string
    {
        return hash('sha256', json_encode([
            'proxied' => $proxied,
            'hosts' => array_map(static fn (DnsHostPlanData $plan): array => [
                $plan->hostname,
                $plan->zoneId,
                $plan->refusal,
                $plan->untouched,
                array_map(static fn (DnsRecordChangeData $change): array => [$change->change->value, $change->type, $change->from, $change->to, $change->proxied, $change->recordId], $plan->changes),
            ], $plans),
        ], JSON_THROW_ON_ERROR));
    }
}
