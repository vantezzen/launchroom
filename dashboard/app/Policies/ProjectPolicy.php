<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;

final class ProjectPolicy
{
    public function viewAny(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::View);
    }

    public function view(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::View);
    }

    public function create(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::ManageProjects);
    }

    public function update(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::ManageProjects);
    }

    /** Its services' data between disks and servers, like {@see ServiceInstancePolicy::moveData()}. */
    public function moveData(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::ManageServers)
            && $user->hasTeamPermission($project->team_id, Permission::ManageProjects);
    }

    /**
     * See and act on outside services found in variables (D162): it moves
     * variables, so it needs both permissions, like `manageExternal`.
     */
    public function moveExternal(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::ManageProjects)
            && $user->hasTeamPermission($project->team_id, Permission::WriteVariables);
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->hasTeamPermission($project->team_id, Permission::ManageProjects);
    }
}
