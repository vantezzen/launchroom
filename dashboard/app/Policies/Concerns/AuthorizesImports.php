<?php

declare(strict_types=1);

namespace App\Policies\Concerns;

use App\Enums\Permission;
use App\Models\User;

/**
 * The one rule of imports (docs/09 R50): a member who may create projects
 * and read secret values, which the role matrix gives owners and admins.
 */
trait AuthorizesImports
{
    private function mayImport(User $user, int $teamId): bool
    {
        return $user->hasTeamPermission($teamId, Permission::ManageProjects)
            && $user->hasTeamPermission($teamId, Permission::RevealSecrets);
    }
}
