<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Enums\Imports\ImportItemKind;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportRunStatus;
use App\Events\Broadcasts\ImportChanged;
use App\Jobs\Imports\DiscoverImportSourceJob;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\User;
use App\Services\Imports\ImportDatabaseLogins;
use App\Support\Imports\ItemFlow;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves import runs forward (docs/25 §6.2), from `launchroom:imports:tick`
 * every 15 seconds and right after a task or deployment they wait for
 * finished. Each run is advanced under its row lock with its items locked
 * too; every step re-reads what it waits for and records the ids it
 * creates first, so a second tick (or a restart) continues instead of
 * creating twice. Readings of a source that paused or got lost are
 * dispatched again; copies of the latest data are followed even on runs
 * that ended.
 */
final readonly class AdvanceImportRuns
{
    public function __construct(
        private AdvanceProjectItem $projects,
        private AdvanceDatabaseItem $databases,
        private AdvanceVolumeItem $volumes,
        private AdvanceBucketItem $buckets,
        private AdvanceDomainItem $domains,
        private FinishImportRun $finish,
        private NotifyImportRun $notify,
        private FollowLatestCopies $latest,
        private ImportDatabaseLogins $logins,
    ) {}

    public function handle(?int $runId = null): int
    {
        if ($runId === null) {
            $this->resumeDiscoveries();
        }

        /** @var list<int> $ids */
        $ids = ImportRun::query()
            ->advancing()
            ->when($runId !== null, static fn ($query) => $query->whereKey($runId))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $advanced = 0;

        foreach ($ids as $id) {
            try {
                // Several steps can follow each other in one call; logins that
                // expire are opened at the source between them, outside the lock.
                for ($i = 0; $i < 8; $i++) {
                    $this->logins->beforeTick($id);

                    if (! $this->advance($id)) {
                        break;
                    }

                    $advanced++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $advanced + $this->latest->handle($runId);
    }

    private function advance(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $run = ImportRun::query()->whereKey($id)->lockForUpdate()->first();

            if (! $run instanceof ImportRun || ! $run->status->isAdvancing()) {
                return false;
            }

            $now = CarbonImmutable::now();

            if ($run->advanced_at !== null && $run->advanced_at->lt($now->subSeconds(config()->integer('launchroom.imports.resume_gap_seconds')))) {
                $run->resumed_from = $run->advanced_at;
            }

            $run->advanced_at = $now;
            $items = ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->lockForUpdate()->get();
            $run->setRelation('items', $items);
            $user = $run->started_by === null ? null : User::query()->find($run->started_by);
            $changed = false;

            foreach ($items as $item) {
                if ($item->status->isSettled() && ($item->kind !== ImportItemKind::Domain || $item->domain_id === null)) {
                    continue;
                }

                if (! $user instanceof User) {
                    $changed = ItemFlow::to($item, ImportItemStatus::Failed, 'The person who started this import is no longer a member. Start it again.') || $changed;

                    continue;
                }

                $changed = match ($item->kind) {
                    ImportItemKind::Project => $this->projects->handle($run, $item, $user),
                    ImportItemKind::Database => $this->databases->handle($run, $item),
                    ImportItemKind::Volume => $this->volumes->handle($run, $item),
                    ImportItemKind::Domain => $this->domains->handle($run, $item, $user),
                    ImportItemKind::Bucket => $this->buckets->handle($run, $item),
                } || $changed;

                // Steps change the item in memory; one save per item and tick.
                if ($item->isDirty()) {
                    $item->save();
                }
            }

            $changed = $this->settle($run) || $changed;
            $run->save();

            if ($changed) {
                ImportChanged::about($run);
            }

            return $changed;
        });
    }

    /**
     * The run's status and counters from its items: ended when every item
     * settled (with issues when one failed or was skipped), needs_you while
     * an item waits for the user or failed, else running.
     */
    private function settle(ImportRun $run): bool
    {
        $items = $run->items;
        $before = [$run->status, $run->projects_ready, $run->bytes_copied];

        $run->projects_ready = $items->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Project && $item->status === ImportItemStatus::Done)->count();
        $run->bytes_copied = (int) $items->filter(static fn (ImportRunItem $item): bool => $item->kind === ImportItemKind::Database)->sum(static fn (ImportRunItem $item): int => $item->copied_bytes ?? 0);

        $settled = $items->every(static fn (ImportRunItem $item): bool => $item->status->isSettled());
        $issues = $items->contains(static fn (ImportRunItem $item): bool => in_array($item->status, [ImportItemStatus::Failed, ImportItemStatus::Skipped], true));
        $attention = $items->contains(static fn (ImportRunItem $item): bool => in_array($item->status, [ImportItemStatus::Waiting, ImportItemStatus::Failed], true));

        $target = match (true) {
            $settled && $issues => ImportRunStatus::FinishedWithIssues,
            $settled => ImportRunStatus::Finished,
            $attention => ImportRunStatus::NeedsYou,
            default => ImportRunStatus::Running,
        };

        if ($target !== $run->status && ! $run->status->canTransitionTo($target) && $run->status->canTransitionTo(ImportRunStatus::Running)) {
            // needs_you → finished and finished_with_issues → … go through running.
            $run->transitionTo(ImportRunStatus::Running);
        }

        if ($target !== $run->status && $run->status->canTransitionTo($target)) {
            $run->transitionTo($target);

            if (! $target->isOpen()) {
                $this->finish->handle($run);
            }

            if ($target !== ImportRunStatus::Running) {
                $this->notify->handle($run);
            }
        }

        return [$run->status, $run->projects_ready, $run->bytes_copied] !== $before;
    }

    /**
     * Readings that paused for a rate limit whose time came, or whose job
     * went missing (a restart): dispatched again (one per run at a time).
     */
    private function resumeDiscoveries(): void
    {
        $ids = ImportRun::query()
            ->where('status', ImportRunStatus::Discovering->value)
            ->whereNull('error')
            ->where(static fn (Builder $query) => $query->whereNull('resume_at')->orWhere('resume_at', '<=', now()))
            ->pluck('id');

        foreach ($ids as $id) {
            if (is_int($id)) {
                dispatch(new DiscoverImportSourceJob($id));
            }
        }
    }
}
