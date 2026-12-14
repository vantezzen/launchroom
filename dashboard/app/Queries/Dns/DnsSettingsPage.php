<?php

declare(strict_types=1);

namespace App\Queries\Dns;

use App\Data\Dns\DnsConnectionData;
use App\Data\Dns\DnsSettingsPageData;
use App\Enums\DnsProvider;
use App\Models\Dns\DnsConnection;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Services\Dns\Cloudflare\CloudflareDnsApi;
use Illuminate\Support\Facades\Gate;

/**
 * Props of Settings → DNS (D156): the team's Cloudflare connection without
 * its token, and whether this user may change it.
 */
final readonly class DnsSettingsPage
{
    public function for(Team $team, User $user): DnsSettingsPageData
    {
        $connection = DnsConnection::query()
            ->where('team_id', $team->id)
            ->where('provider', DnsProvider::Cloudflare->value)
            ->first();
        $canManage = Gate::forUser($user)->allows('create', [DnsConnection::class, $team]);

        return new DnsSettingsPageData(
            cloudflare: $connection instanceof DnsConnection ? DnsConnectionData::fromConnection($connection) : null,
            canManage: $canManage,
            tokenUrl: CloudflareDnsApi::tokenUrl(),
            certificateTokenAvailable: $canManage && $user->is_instance_owner && InstanceSettings::current()->dns_provider === DnsProvider::Cloudflare,
        );
    }
}
