<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Enums\DaemonTaskStatus;
use App\Enums\HoldKind;
use App\Events\Broadcasts\ImportChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Queries\Imports\ImportCopyProgress;
use App\Queries\Imports\ImportSlots;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Holds\Holds;
use App\Services\Holds\LatestCopyHolds;
use App\Services\Imports\ImportDataTasks;
use App\Services\Imports\ImportVault;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Follows the copies Copy latest data asked for (docs/25 §6.5), also on
 * runs that ended: once the launchroom apps that use the database stopped
 * ({@see LatestCopyHolds}), the copy with replace starts; the transfer bar
 * moves with its progress; when it ended, the hold ends and the apps start
 * again with the fresh data. Apps that don't stop within
 * `transfers.hold_timeout_seconds` end the wait with nothing copied. A
 * failed copy says why; the first copy's data is gone only when the
 * restore started, which the message says.
 */
final readonly class FollowLatestCopies
{
    public function __construct(
        private ImportCopyProgress $progress,
        private ImportDataTasks $tasks,
        private ImportVault $vault,
        private ImportSlots $slots,
    ) {}

    public function handle(?int $runId): int
    {
        $ids = ImportRunItem::query()
            ->where('state->copyAgain', true)
            ->when($runId !== null, static fn ($query) => $query->where('import_run_id', $runId))
            ->pluck('id');
        $followed = 0;

        foreach ($ids as $id) {
            try {
                $followed += is_int($id) && $this->follow($id) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $followed;
    }

    private function follow(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $item = ImportRunItem::query()->whereKey($id)->with('run')->lockForUpdate()->first();

            if (! $item instanceof ImportRunItem || ! $item->state->copyAgain) {
                return false;
            }

            if ($item->daemon_task_id === null) {
                return $this->start($item);
            }

            $task = DaemonTask::query()->find($item->daemon_task_id);

            if ($task instanceof DaemonTask && ! in_array($task->status, [DaemonTaskStatus::Succeeded, DaemonTaskStatus::Failed, DaemonTaskStatus::Cancelled], true)) {
                $bytes = $this->progress->bytes([$task->id])[$task->id] ?? null;

                if ($bytes === null || $bytes === $item->copied_bytes) {
                    return false;
                }

                $item->copied_bytes = $bytes;
                $item->save();
                ImportChanged::about($item->run);

                return true;
            }

            $succeeded = $task?->status === DaemonTaskStatus::Succeeded;
            $result = $task?->result?->dataImport;
            $item->copied_bytes = $succeeded && is_int($result?->sizeBytes) ? $result->sizeBytes : $item->copied_bytes;

            return $this->end($item, $succeeded
                ? 'The latest data is in. The apps that use it start again.'
                : 'Copying the latest data failed: '.rtrim($task->error ?? 'the task didn’t finish', '.').'. Check the database before you switch the domain.', $succeeded);
        });
    }

    /**
     * Starts the copy once the held apps stopped, or ends the wait when
     * they didn't stop in time.
     */
    private function start(ImportRunItem $item): bool
    {
        $held = LatestCopyHolds::heldBy($item);
        $database = LatestCopyHolds::database($item);
        $planned = $item->run->plan?->dataItem($item->key);

        if (! $database instanceof ServiceInstance || ! $planned instanceof PlannedDataItem) {
            return $this->end($item, 'The database was removed. Nothing was copied.', false);
        }

        if (! Holds::released($held)) {
            $since = $item->state->holdingSince === null ? null : CarbonImmutable::parse($item->state->holdingSince);

            if (! $since instanceof CarbonImmutable || $since->addSeconds(config()->integer('launchroom.transfers.hold_timeout_seconds'))->isPast()) {
                return $this->end($item, 'The apps that use it didn’t stop in time, so nothing was copied and the data is unchanged. Try again.', false);
            }

            return false;
        }

        $placement = DatabaseWorkloads::servingPlacement($database);

        if (! $placement instanceof Placement) {
            return $this->end($item, "{$database->service->name} isn’t running, so nothing was copied. Start it, then copy again.", false);
        }

        if ($this->slots->copying($placement->server_id, $item->id)) {
            return false;
        }

        try {
            $task = $this->tasks->copy($item->run->team_id, $planned, $placement, $this->vault->values($item->run), $item->state->sourceBytes ?? $item->state->firstCopyBytes);
        } catch (DomainRuleViolation $e) {
            return $this->end($item, $e->getMessage(), false);
        }

        $item->daemon_task_id = $task->id;
        $item->state = $item->state->changed(['serverId' => $placement->server_id, 'task' => 'import']);
        $item->message = 'Copying the latest data.';
        $item->save();
        ImportChanged::about($item->run);

        return true;
    }

    /** Ends the copy and its hold: the held apps start again. */
    private function end(ImportRunItem $item, string $message, bool $succeeded): bool
    {
        $held = LatestCopyHolds::heldBy($item);
        $item->daemon_task_id = null;
        $item->state = $item->state->changed([
            'task' => null,
            'copyAgain' => false,
            'databaseInstanceId' => null,
            'holdingSince' => null,
            'copiedAt' => $succeeded ? CarbonImmutable::now()->toIso8601ZuluString() : $item->state->copiedAt,
        ]);
        $item->message = $message;
        $item->save();
        DB::afterCommit(static fn () => Holds::changed(HoldKind::Import, $held));
        ImportChanged::about($item->run);

        return true;
    }
}
