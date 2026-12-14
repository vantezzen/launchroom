<?php

declare(strict_types=1);

namespace App\Policies\Buckets;

use App\Enums\Permission;
use App\Models\Buckets\BucketStandby;
use App\Models\User;

/**
 * A Bucket service's standby copy on another server (D160): anyone on the
 * team sees it; setting it up, removing it, confirming deletions and using
 * it need project management.
 */
final class BucketStandbyPolicy
{
    public function view(User $user, BucketStandby $standby): bool
    {
        return $user->hasTeamPermission($standby->team_id, Permission::View);
    }

    public function update(User $user, BucketStandby $standby): bool
    {
        return $user->hasTeamPermission($standby->team_id, Permission::ManageProjects);
    }

    public function delete(User $user, BucketStandby $standby): bool
    {
        return $this->update($user, $standby);
    }
}
