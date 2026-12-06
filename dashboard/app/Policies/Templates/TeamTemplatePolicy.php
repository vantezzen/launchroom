<?php

declare(strict_types=1);

namespace App\Policies\Templates;

use App\Enums\Permission;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Models\User;

/**
 * A team's own templates (D136): everyone who may create projects sees and
 * uses them (through ProjectPolicy::create and ServicePolicy::create);
 * owners and admins add, update and remove them, because the shelf is the
 * team's and everyone deploys from it (Permission::ManageServers covers the
 * team's shared settings, like private registries).
 */
final class TeamTemplatePolicy
{
    public function viewAny(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::View);
    }

    public function view(User $user, TeamTemplate $template): bool
    {
        return $user->hasTeamPermission($template->team_id, Permission::View);
    }

    public function create(User $user, Team $team): bool
    {
        return $user->hasTeamPermission($team, Permission::ManageServers);
    }

    public function update(User $user, TeamTemplate $template): bool
    {
        return $user->hasTeamPermission($template->team_id, Permission::ManageServers);
    }

    public function delete(User $user, TeamTemplate $template): bool
    {
        return $this->update($user, $template);
    }
}
