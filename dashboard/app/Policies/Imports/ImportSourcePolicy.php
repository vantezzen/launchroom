<?php

declare(strict_types=1);

namespace App\Policies\Imports;

use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\AuthorizesImports;

/**
 * Connected import sources (D134, docs/09 R50): a source's token reads
 * every secret of the old platform, so only members who may create projects
 * and read secret values (owners and admins) see, connect or remove one.
 */
final class ImportSourcePolicy
{
    use AuthorizesImports;

    public function viewAny(User $user, Team $team): bool
    {
        return $this->mayImport($user, $team->id);
    }

    public function view(User $user, ImportSource $source): bool
    {
        return $this->mayImport($user, $source->team_id);
    }

    public function create(User $user, Team $team): bool
    {
        return $this->mayImport($user, $team->id);
    }

    public function update(User $user, ImportSource $source): bool
    {
        return $this->mayImport($user, $source->team_id);
    }

    public function delete(User $user, ImportSource $source): bool
    {
        return $this->mayImport($user, $source->team_id);
    }
}
