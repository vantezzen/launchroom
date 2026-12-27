<?php

declare(strict_types=1);

namespace App\Policies\Storage;

use App\Enums\Permission;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Team;
use App\Models\User;

/**
 * Storage belongs to servers (D170): members see it, who manages servers
 * changes it. Formatting also needs the disk's name typed (AddStorage).
 */
final class StoragePolicy
{
    public function viewAny(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::View);
    }

    public function view(User $user, Storage $storage): bool
    {
        return $user->hasTeamPermission($storage->team_id, Permission::View);
    }

    /** Set up, use again or format a disk of $server. */
    public function create(User $user, Server $server): bool
    {
        return $user->hasTeamPermission($server->team_id, Permission::ManageServers);
    }

    /** Rename, try again, test, confirm that it is shared, disconnect, connect, remove. */
    public function update(User $user, Storage $storage): bool
    {
        return $user->hasTeamPermission($storage->team_id, Permission::ManageServers);
    }
}
