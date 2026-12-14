<?php

declare(strict_types=1);

namespace App\Policies\Dns;

use App\Enums\Permission;
use App\Models\Dns\DnsConnection;
use App\Models\Team;
use App\Models\User;

/**
 * DNS connections for Set up DNS (D156): members see which provider is
 * connected and the zones it reaches (never the token); owners and admins
 * (Permission::ManageServers, like registry and network settings) connect,
 * verify, remove and use it.
 */
final class DnsConnectionPolicy
{
    public function viewAny(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::View);
    }

    public function create(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::ManageServers);
    }

    public function update(User $user, DnsConnection $connection): bool
    {
        return $user->hasTeamPermission($connection->team_id, Permission::ManageServers);
    }

    public function delete(User $user, DnsConnection $connection): bool
    {
        return $this->update($user, $connection);
    }

    /**
     * Write records with the connection's token (each domain is authorized
     * on its own as well: DomainPolicy::update).
     */
    public function use(User $user, DnsConnection $connection): bool
    {
        return $this->update($user, $connection);
    }
}
