<?php

declare(strict_types=1);

namespace App\Actions\Domains;

use App\Contracts\DnsZoneResolver;
use App\Data\Domains\DnsCheckData;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsCheckStatus;
use App\Models\Domain;
use App\Services\Dns\DnsCheck;
use App\Services\Dns\EdgeAddresses;
use App\Support\Network\DnsZone;

/**
 * Live verification of a custom domain (docs/05 §5): resolves it publicly
 * and compares with the team's edge servers. The result is cached on the
 * domain (`verification`) for the Networking section; it never changes
 * routing (on-demand TLS only issues for names that reach us anyway).
 * The zone and its DNS provider are looked up once and kept: they tell the
 * UI the record's relative name and which provider's steps to show.
 */
final readonly class VerifyDomain
{
    public function __construct(
        private DnsCheck $check,
        private EdgeAddresses $edges,
        private DnsZoneResolver $zones,
    ) {}

    public function handle(Domain $domain): ?DnsCheckData
    {
        if ($domain->kind !== DomainKind::Custom) {
            return null;
        }

        $result = $this->check->hostname($domain->hostname, $this->edges->addresses($domain->team_id), $domain->team_id);
        $previous = $domain->verification;

        if ($previous instanceof DnsCheckData && $previous->zone !== null) {
            $result->zone = $previous->zone;
            $result->provider = $previous->provider;
        } else {
            $zone = $this->zones->zone($domain->hostname);
            $result->zone = $zone?->name;
            $result->provider = $zone instanceof DnsZone ? $zone->provider() : null;
        }

        $result->nextCheckAt = ($result->status === DnsCheckStatus::Ok
            ? now()->addHours(config()->integer('launchroom.dns.recheck_verified_hours'))
            : now()->addMinutes(max(5, config()->integer('launchroom.dns.recheck_pending_minutes'))))->toIso8601ZuluString();

        $domain->forceFill(['verification' => $result])->save();

        return $result;
    }
}
