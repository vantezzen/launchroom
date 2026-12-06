<?php

declare(strict_types=1);

namespace App\Policies\Security;

use App\Enums\Permission;
use App\Models\Security\SecurityPatch;
use App\Models\User;

/**
 * Automatic security fixes (D140, docs/22 §5.7, §12): every member of the
 * team sees them; only the build side writes them.
 */
final class SecurityPatchPolicy
{
    public function view(User $user, SecurityPatch $patch): bool
    {
        return $user->hasTeamPermission($patch->team_id, Permission::View);
    }
}
