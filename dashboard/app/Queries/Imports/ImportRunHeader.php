<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\Pages\ImportRunHeaderData;
use App\Data\Imports\Pages\ImportSourceData;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The header every page of one import shows (docs/25 §6.3): source, status
 * and what the viewer may do.
 */
final class ImportRunHeader
{
    public function for(ImportRun $run, User $user): ImportRunHeaderData
    {
        $run->loadMissing('source');
        $source = $run->source;
        $gate = Gate::forUser($user);

        return new ImportRunHeaderData(
            id: $run->public_id,
            status: $run->status,
            sourceKind: ImportSourceKind::from($run->source_kind),
            sourceLabel: $run->source_label,
            account: $source?->account,
            source: $source instanceof ImportSource ? ImportSourceData::fromModel($source) : null,
            canUpdate: $gate->allows('update', $run),
            canCancel: $gate->allows('cancel', $run),
            createdAt: $run->created_at?->toIso8601ZuluString() ?? '',
            startedAt: $run->started_at?->toIso8601ZuluString(),
            finishedAt: $run->finished_at?->toIso8601ZuluString(),
            error: $run->error,
        );
    }
}
