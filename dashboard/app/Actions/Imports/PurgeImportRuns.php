<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Imports\ImportRunStatus;
use App\Models\Imports\ImportRun;
use App\Services\Imports\ImportVault;
use Illuminate\Support\Facades\DB;

/**
 * Deletes what runs read from their sources (inventory, value vault,
 * checkpoint) 7 days after they ended (docs/25 §7, R50); the runs, their
 * items and the frozen value-free plan stay as history.
 */
final readonly class PurgeImportRuns
{
    public function __construct(
        private ImportVault $vault,
    ) {}

    public function handle(): int
    {
        $ids = ImportRun::query()
            ->whereIn('status', array_map(static fn (ImportRunStatus $status): string => $status->value, [ImportRunStatus::Finished, ImportRunStatus::FinishedWithIssues, ImportRunStatus::Cancelled]))
            ->whereNull('purged_at')
            ->where('finished_at', '<=', now()->subDays(config()->integer('launchroom.imports.purge_after_days')))
            ->pluck('id');
        $purged = 0;

        foreach ($ids as $id) {
            $purged += DB::transaction(function () use ($id): int {
                $run = ImportRun::query()->whereKey($id)->lockForUpdate()->first();

                // A retried run is open again; a copy of the latest data still needs the vault.
                if (! $run instanceof ImportRun || $run->status->isOpen() || $run->items()->where('state->copyAgain', true)->exists()) {
                    return 0;
                }

                $this->vault->purge($run);
                $run->save();

                return 1;
            });
        }

        return $purged;
    }
}
