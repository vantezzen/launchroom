<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SitePreview;
use App\Models\User;

/**
 * Site previews are seen by whoever may see their deployment (D166).
 */
final class SitePreviewPolicy
{
    public function view(User $user, SitePreview $preview): bool
    {
        return $user->hasTeamPermission($preview->team_id, Permission::View);
    }
}
