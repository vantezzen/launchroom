<?php

declare(strict_types=1);

namespace App\Policies\Imports;

use App\Models\Imports\ImportRun;
use App\Models\Team;
use App\Models\User;
use App\Policies\Concerns\AuthorizesImports;

/**
 * Import runs (D134, docs/09 R50): starting one, answering its questions,
 * retrying, skipping and cancelling its items need the same as connecting
 * a source (owners and admins). The run's page shows names and counts only.
 */
final class ImportRunPolicy
{
    use AuthorizesImports;

    public function viewAny(User $user, Team $team): bool
    {
        return $this->mayImport($user, $team->id);
    }

    public function view(User $user, ImportRun $run): bool
    {
        return $this->mayImport($user, $run->team_id);
    }

    public function create(User $user, Team $team): bool
    {
        return $this->mayImport($user, $team->id);
    }

    /** Choices, answers, retry, skip. */
    public function update(User $user, ImportRun $run): bool
    {
        return $this->mayImport($user, $run->team_id);
    }

    public function cancel(User $user, ImportRun $run): bool
    {
        return $run->status->isOpen() && $this->mayImport($user, $run->team_id);
    }
}
