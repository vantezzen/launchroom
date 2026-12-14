<?php

declare(strict_types=1);

namespace App\Queries\Dns;

use App\Data\Dns\DnsZoneData;
use App\Enums\Dns\DnsSetupOffer;
use App\Enums\DnsProvider;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsProvider as DetectedDnsProvider;
use App\Enums\Permission;
use App\Models\Dns\DnsConnection;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Which custom domains offer Set up DNS (D156): loads the team's connection
 * once per page and answers per domain. Only for users who may use the
 * connection (owners and admins); everyone else sees the records to copy.
 */
final class DnsSetupOffers
{
    private bool $loaded = false;

    private ?DnsConnection $connection = null;

    private bool $allowed = false;

    private function __construct(
        private readonly int $teamId,
        private readonly User $user,
    ) {}

    /**
     * Nothing is queried until a custom domain asks.
     */
    public static function for(int $teamId, User $user): self
    {
        return new self($teamId, $user);
    }

    public function offer(Domain $domain): ?DnsSetupOffer
    {
        if ($domain->kind !== DomainKind::Custom) {
            return null;
        }

        $this->load();

        if (! $this->allowed) {
            return null;
        }

        $zone = $this->connection?->zoneFor($domain->hostname);

        if ($zone instanceof DnsZoneData && $zone->active) {
            return DnsSetupOffer::Ready;
        }

        if ($domain->verification?->provider !== DetectedDnsProvider::Cloudflare) {
            return null;
        }

        return $this->connection instanceof DnsConnection ? DnsSetupOffer::NotCovered : DnsSetupOffer::Connect;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->connection = DnsConnection::query()
            ->where('team_id', $this->teamId)
            ->where('provider', DnsProvider::Cloudflare->value)
            ->first();
        // DnsConnectionPolicy::create's rule, without loading the team.
        $this->allowed = $this->connection instanceof DnsConnection
            ? Gate::forUser($this->user)->allows('use', $this->connection)
            : $this->user->hasTeamPermission($this->teamId, Permission::ManageServers);
    }
}
