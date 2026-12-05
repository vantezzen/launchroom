<?php

declare(strict_types=1);

namespace App\Policies\Imports;

use App\Models\Imports\ImportRunItem;
use App\Models\User;
use App\Policies\Concerns\AuthorizesImports;

/**
 * One item of an import run: the same rule as its run (D134).
 */
final class ImportRunItemPolicy
{
    use AuthorizesImports;

    public function view(User $user, ImportRunItem $item): bool
    {
        return $this->mayImport($user, $item->team_id);
    }

    /** Retry and skip. */
    public function update(User $user, ImportRunItem $item): bool
    {
        return $this->mayImport($user, $item->team_id);
    }
}
