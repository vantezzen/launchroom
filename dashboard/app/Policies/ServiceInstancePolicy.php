<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ServiceInstance;
use App\Models\User;

final class ServiceInstancePolicy
{
    public function view(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::View);
    }

    /**
     * Settings, domains, enable/disable (staged).
     */
    public function update(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageProjects);
    }

    /**
     * Where a Bucket service's files live (D150): writes the provider's keys
     * into the environment's variables, so it needs both permissions.
     */
    public function manageStorage(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageProjects)
            && $user->hasTeamPermission($instance->team_id, Permission::WriteVariables);
    }

    /**
     * An external service's values, check and previews choice (D159): its
     * values are variables, so writing them needs variable access too.
     */
    public function manageExternal(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageProjects)
            && $user->hasTeamPermission($instance->team_id, Permission::WriteVariables);
    }

    public function delete(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageProjects);
    }
}
