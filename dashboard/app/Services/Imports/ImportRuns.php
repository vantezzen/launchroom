<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\User;
use App\Support\PublicId;

/**
 * Opens import runs (docs/25 §6): one per reading of a source, with its
 * own data key, starting in `discovering`. The caller dispatches the
 * discovery after commit.
 */
final readonly class ImportRuns
{
    public function __construct(
        private ImportVault $vault,
    ) {}

    public function open(ImportSource $source, User $user): ImportRun
    {
        $run = new ImportRun([
            'team_id' => $source->team_id,
            'import_source_id' => $source->id,
            'source_kind' => $source->kind->value,
            'source_label' => $source->label,
            'started_by' => $user->id,
        ]);
        $run->public_id = PublicId::generate(ImportRun::publicIdPrefix());
        $run->status = ImportRunStatus::Discovering;
        $this->vault->prepareRun($run);
        $run->save();
        $run->setRelation('source', $source);
        ImportChanged::about($run);

        return $run;
    }
}
