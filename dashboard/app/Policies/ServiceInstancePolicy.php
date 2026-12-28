<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ApiToken;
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

    /**
     * Table sizes and cleanup of a managed database (D169): what the Data
     * tab shows and writes, so its permission and, like it, no API token.
     */
    public function maintainDatabase(User $user, ServiceInstance $instance): bool
    {
        return $instance->removed_at === null
            && ! $user->currentApiToken() instanceof ApiToken
            && $user->hasTeamPermission($instance->team_id, Permission::QueryDatabases);
    }

    /**
     * Another password for a managed database (D180): writes its variable
     * and restarts the services that use it, so it needs both permissions.
     */
    public function changeDatabasePassword(User $user, ServiceInstance $instance): bool
    {
        return $instance->removed_at === null
            && $user->hasTeamPermission($instance->team_id, Permission::WriteVariables)
            && $user->hasTeamPermission($instance->team_id, Permission::Deploy);
    }

    /**
     * Moving its data to another storage of its server (D170): downtime for
     * the service and disk space of the server, so it needs both.
     */
    public function moveData(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageServers)
            && $user->hasTeamPermission($instance->team_id, Permission::ManageProjects);
    }

    public function delete(User $user, ServiceInstance $instance): bool
    {
        return $user->hasTeamPermission($instance->team_id, Permission::ManageProjects);
    }
}
