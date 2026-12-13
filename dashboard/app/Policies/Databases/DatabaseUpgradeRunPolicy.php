<?php

declare(strict_types=1);

namespace App\Policies\Databases;

use App\Enums\Permission;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\ServiceInstance;
use App\Models\User;

/**
 * A major version upgrade replaces a database's data directory, the same
 * power as a restore in place (docs/14 §15, docs/09 R46): ManageBackups for
 * starting, cancelling, rolling back and keeping it. Members who can see
 * the service see its upgrades.
 */
final class DatabaseUpgradeRunPolicy
{
    public function view(User $user, DatabaseUpgradeRun $run): bool
    {
        return $user->hasTeamPermission($run->team_id, Permission::View);
    }

    public function viewFor(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::View);
    }

    public function create(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageBackups);
    }

    public function manage(User $user, DatabaseUpgradeRun $run): bool
    {
        return $user->hasTeamPermission($run->team_id, Permission::ManageBackups);
    }
}
