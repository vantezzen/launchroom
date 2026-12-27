<?php

declare(strict_types=1);

namespace App\Policies\Storage;

use App\Enums\Permission;
use App\Models\Storage\StorageMove;
use App\Models\User;

/** A move of service data (D170): cancelling and going back need what starting it needs. */
final class StorageMovePolicy
{
    public function view(User $user, StorageMove $move): bool
    {
        return $user->hasTeamPermission($move->team_id, Permission::View);
    }

    public function cancel(User $user, StorageMove $move): bool
    {
        return $user->hasTeamPermission($move->team_id, Permission::ManageServers)
            && $user->hasTeamPermission($move->team_id, Permission::ManageProjects);
    }

    /** Agreeing to a longer downtime. */
    public function confirmDowntime(User $user, StorageMove $move): bool
    {
        return $this->cancel($user, $move);
    }

    public function goBack(User $user, StorageMove $move): bool
    {
        return $this->cancel($user, $move);
    }
}
