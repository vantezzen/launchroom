<?php

declare(strict_types=1);

namespace App\Policies\Buckets;

use App\Enums\Permission;
use App\Models\Buckets\BucketBacking;
use App\Models\User;

/**
 * A Bucket service's files at a provider (D150): anyone on the team sees
 * where they live; changing it writes keys into variables.
 */
final class BucketBackingPolicy
{
    public function view(User $user, BucketBacking $backing): bool
    {
        return $user->hasTeamPermission($backing->team_id, Permission::View);
    }

    public function update(User $user, BucketBacking $backing): bool
    {
        return $user->hasTeamPermission($backing->team_id, Permission::ManageProjects)
            && $user->hasTeamPermission($backing->team_id, Permission::WriteVariables);
    }

    public function delete(User $user, BucketBacking $backing): bool
    {
        return $this->update($user, $backing);
    }
}
