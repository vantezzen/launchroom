<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\Pages\ImportSidebarData;
use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;

/**
 * The sidebar entry of a running import (docs/25 §6.3): the current team's
 * newest run that is importing or waits on the user, for people who may import.
 */
final class ImportSidebar
{
    public function for(?User $user, ?Team $team): ?ImportSidebarData
    {
        if (! $user instanceof User || ! $team instanceof Team || ! Gate::forUser($user)->allows('viewAny', [ImportRun::class, $team])) {
            return null;
        }

        try {
            $run = ImportRun::query()
                ->where('team_id', $team->id)
                ->advancing()
                ->latest('id')
                ->first(['id', 'public_id', 'status', 'source_kind', 'source_label', 'projects_ready', 'projects_total']);
        } catch (QueryException $e) {
            // A shared prop of every page: a missing table (migrations not run yet) must not break them all.
            report($e);

            return null;
        }

        if (! $run instanceof ImportRun) {
            return null;
        }

        return new ImportSidebarData(
            id: $run->public_id,
            status: $run->status,
            label: $run->status === ImportRunStatus::NeedsYou ? "Import from {$run->source_label} needs input" : "Importing from {$run->source_label}",
            projectsReady: $run->projects_ready,
            projectsTotal: $run->projects_total,
            href: route('imports.show', $run),
        );
    }
}
