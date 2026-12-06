<?php

declare(strict_types=1);

namespace App\Policies\Concerns;

use App\Enums\Permission;
use App\Models\User;

/**
 * The one rule of imports (docs/09 R50): `projects.import`, which the role
 * matrix gives the roles that may create projects and read secret values
 * (owners and admins). A token needs `projects:import` (D134, docs/16 §1.2).
 */
trait AuthorizesImports
{
    private function mayImport(User $user, int $teamId): bool
    {
        return $user->hasTeamPermission($teamId, Permission::ImportProjects);
    }
}
