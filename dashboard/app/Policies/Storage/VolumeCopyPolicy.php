<?php

declare(strict_types=1);

namespace App\Policies\Storage;

use App\Enums\Permission;
use App\Models\Storage\VolumeCopy;
use App\Models\User;

/** Old copies of service data (D170). */
final class VolumeCopyPolicy
{
    public function view(User $user, VolumeCopy $copy): bool
    {
        return $user->hasTeamPermission($copy->team_id, Permission::View);
    }

    public function delete(User $user, VolumeCopy $copy): bool
    {
        return $user->hasTeamPermission($copy->team_id, Permission::ManageServers);
    }
}
