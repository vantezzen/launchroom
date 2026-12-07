<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Data\Protocol\V1\DataImportResult;
use App\Enums\DaemonTaskStatus;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Transfers\ImportRunStatus as DataImportRunStatus;
use App\Enums\Transfers\TransferPurpose;
use App\Enums\Transfers\TransferStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Queries\Imports\ImportCopyProgress;
use App\Queries\Imports\ImportDataTarget;
use App\Queries\Imports\ImportSlots;
use App\Services\Imports\ImportDatabaseLogins;
use App\Services\Imports\ImportDataTasks;
use App\Services\Imports\ImportVault;
use App\Support\Imports\ItemFlow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

/**
 * One step of a database item (docs/25 §4, §6.2): reach (db_import inspect
 * of the source and the prepared target) → copy (db_import with replace,
 * from the sealed connection URL or a presigned link to the source's
 * backup file; one copy per server at a time) → verify (the target's
 * tables against what the copy reported) → done. Each step's task id is
 * recorded before anything else happens, so a restart waits for the same
 * task. A database that starts empty is done at once; one the user
 * uploads waits for a dump uploaded to the service (from the run page) and
 * copies it into its target database like a copy from the source.
 */
final readonly class AdvanceDatabaseItem
{
    public function __construct(
        private ImportDataTasks $tasks,
        private ImportVault $vault,
        private ImportSlots $slots,
        private ImportCopyProgress $progress,
    ) {}

    public function handle(ImportRun $run, ImportRunItem $item): bool
    {
        if ($item->status->isSettled()) {
            return false;
        }

        $planned = $run->plan?->dataItem($item->key);
        $owner = ImportDataTarget::owner($run, $item);

        if (! $planned instanceof PlannedDataItem || ! $owner instanceof ImportRunItem) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'This copy isn’t in the plan anymore.');
        }

        if (in_array($owner->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped with its project.');
        }

        $question = $planned->question === null ? null : $run->plan->question($planned->question);
        $choice = $question?->choice();

        // A link to a dump pasted while the run waited: the copy reads it instead.
        if ($choice === NeedsYouChoice::BackupLink && $question->answer?->valueRef !== null) {
            $planned = PlannedDataItem::from([...$planned->toArray(), 'path' => DataPath::BackupLink, 'urlRef' => $question->answer->valueRef, 'backup' => null]);
        }

        if ($planned->path === DataPath::Empty || $choice === NeedsYouChoice::StartEmpty) {
            // An answered question leaves the planned item without it: look it up by the database.
            $chosen = $choice === NeedsYouChoice::StartEmpty || $run->plan->question(NeedsYouType::ReachDatabase->value.':'.$planned->source)?->choice() === NeedsYouChoice::StartEmpty;

            return $this->empty($item, $chosen);
        }

        if ($question !== null && ! $question->isSettled()) {
            $changed = $item->state->question !== $question->id;
            $item->state = $item->state->changed(['question' => $question->id]);

            return ItemFlow::to($item, ImportItemStatus::Waiting, $question->title) || $changed;
        }

        // The database runs alone (prepare) once its environment got there; a
        // Supabase restore waits until the whole template is deployed (its
        // services migrate the auth and storage schemas first).
        if (! ItemFlow::reached($owner, $planned->afterDeploy() ? ImportItemStep::Ready : ImportItemStep::WaitForData)) {
            return $planned->afterDeploy() && ItemFlow::to($item, ImportItemStatus::Pending, 'Waits for the project to deploy.');
        }

        $instance = ImportDataTarget::instance($owner, $planned);

        if (! $instance instanceof ServiceInstance) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'The database service was removed from the project.');
        }

        if (($planned->path === DataPath::Upload || $choice === NeedsYouChoice::Upload) && $item->state->transferId === null && $item->daemon_task_id === null) {
            return $this->upload($item, $instance, $planned);
        }

        try {
            return $item->daemon_task_id !== null ? $this->follow($item, $planned) : $this->start($run, $item, $planned, $instance);
        } catch (DomainRuleViolation $e) {
            $item->daemon_task_id = null;

            return ItemFlow::to($item, ImportItemStatus::Failed, $e->getMessage());
        }
    }

    private function start(ImportRun $run, ImportRunItem $item, PlannedDataItem $planned, ServiceInstance $instance): bool
    {
        $placement = $this->tasks->placement($instance);

        if (! $placement instanceof Placement) {
            return ItemFlow::to($item, ImportItemStatus::Pending, "Waits for {$instance->service->name} to start.");
        }

        if ($item->step === ImportItemStep::Copy && $this->slots->copying($placement->server_id, $item->id)) {
            return ItemFlow::to($item, ImportItemStatus::Pending, "Waits for another copy on {$placement->server->name}.");
        }

        // A login that expires (Supabase) is opened before each step, outside the lock.
        if (ImportDatabaseLogins::needsLogin($run, $item, $planned)) {
            return ItemFlow::to($item, ImportItemStatus::Pending, "Opening a database login at {$run->source_label}.");
        }

        [$task, $purpose] = match ($item->step) {
            ImportItemStep::Reach => [$this->tasks->reach($run->team_id, $planned, $placement, $this->vault->values($run)), 'inspect'],
            ImportItemStep::Copy => [$item->state->transferId !== null
                ? $this->tasks->copyUpload($run->team_id, $planned, $placement, $this->uploaded($item))
                : $this->tasks->copy($run->team_id, $planned, $placement, $this->vault->values($run), $item->state->sourceBytes), 'import'],
            ImportItemStep::Verify => [$this->tasks->verify($run->team_id, $planned, $placement), 'verify'],
            default => [null, null],
        };

        if (! $task instanceof DaemonTask) {
            return false;
        }

        $item->daemon_task_id = $task->id;
        $item->state = $item->state->changed(['serverId' => $placement->server_id, 'task' => $purpose, 'question' => null]);
        ItemFlow::to($item, ImportItemStatus::Running, match ($purpose) {
            'inspect' => "Connecting to {$planned->source} from {$placement->server->name}.",
            'import' => 'Copying.',
            default => 'Comparing what arrived.',
        });
        $item->save();

        return true;
    }

    private function follow(ImportRunItem $item, PlannedDataItem $planned): bool
    {
        $task = DaemonTask::query()->find($item->daemon_task_id);

        if (! $task instanceof DaemonTask) {
            $item->daemon_task_id = null;
            $item->save();

            return true;
        }

        if (! in_array($task->status, [DaemonTaskStatus::Succeeded, DaemonTaskStatus::Failed, DaemonTaskStatus::Cancelled], true)) {
            return $item->state->task === 'import' && $this->copied($item, $this->progress->bytes([$task->id])[$task->id] ?? null);
        }

        $purpose = $item->state->task;
        $item->daemon_task_id = null;
        $item->state = $item->state->changed(['task' => null]);

        if ($task->status !== DaemonTaskStatus::Succeeded) {
            $item->state = $item->state->changed(['question' => $purpose === 'inspect' ? $planned->question : null]);

            // A failed copy of an upload waits for a new upload on retry.
            if ($purpose === 'import' && $item->state->transferId !== null) {
                $item->state = $item->state->changed(['transferId' => null, 'waitingSince' => CarbonImmutable::now()->toIso8601ZuluString()]);
            }

            return ItemFlow::to($item, ImportItemStatus::Failed, $this->failure($purpose, $task->error));
        }

        $result = $task->result?->dataImport;

        match ($purpose) {
            'inspect' => $this->reached($item, $result),
            'import' => $this->imported($item, $result),
            default => $this->verified($item, $planned, $result),
        };
        $item->save();

        return true;
    }

    private function reached(ImportRunItem $item, ?DataImportResult $result): void
    {
        $bytes = is_int($result?->sourceBytes) ? $result->sourceBytes : null;
        $item->state = $item->state->changed(['sourceBytes' => $bytes]);

        if ($bytes !== null && $item->expected_bytes === null) {
            $item->expected_bytes = $bytes;
        }

        ItemFlow::through($item, ImportItemStep::Copy);
        ItemFlow::to($item, ImportItemStatus::Pending);
    }

    private function imported(ImportRunItem $item, ?DataImportResult $result): void
    {
        $tables = is_int($result?->tables) ? $result->tables : null;
        $keys = is_int($result?->keys) ? $result->keys : null;
        $bytes = is_int($result?->sizeBytes) ? $result->sizeBytes : (is_int($result?->sourceBytes) ? $result->sourceBytes : $item->copied_bytes);
        $item->copied_bytes = $bytes;
        $item->state = $item->state->changed(['importedTables' => $tables, 'importedKeys' => $keys, 'copiedAt' => CarbonImmutable::now()->toIso8601ZuluString()]);

        // The first copy's measurements: the cutover page says how long the final copy takes (D145).
        if ($item->state->firstCopyMs === null && is_int($result?->durationMs)) {
            $item->state = $item->state->changed([
                'firstCopyMs' => $result->durationMs,
                'firstCopyBytes' => $bytes,
                'firstCopyRows' => is_int($result->rows) ? $result->rows : null,
                'firstCopyKeys' => $keys,
                'firstCopyJobs' => is_int($result->jobs) ? $result->jobs : null,
            ]);
        }
        ItemFlow::through($item, ImportItemStep::Verify);
        ItemFlow::to($item, ImportItemStatus::Pending);
    }

    private function verified(ImportRunItem $item, PlannedDataItem $planned, ?DataImportResult $result): void
    {
        if ($this->keyValue($planned)) {
            $this->verifiedKeys($item, $result);

            return;
        }

        $tables = is_int($result?->tables) ? $result->tables : null;
        $imported = $item->state->importedTables;
        $item->state = $item->state->changed(['targetTables' => $tables]);

        if ($result?->empty === true && ($imported ?? 0) > 0) {
            ItemFlow::to($item, ImportItemStatus::Failed, 'The copy finished but the database is empty. Retry the copy.');

            return;
        }

        if ($imported !== null && $tables !== null && $tables < $imported) {
            ItemFlow::to($item, ImportItemStatus::Failed, "The copy brought {$imported} ".($imported === 1 ? 'table' : 'tables').", but the database here has {$tables}. Retry the copy.");

            return;
        }

        ItemFlow::through($item, ImportItemStep::Done);
        ItemFlow::to($item, ImportItemStatus::Done, $tables === null ? 'Copied.' : "{$tables} ".($tables === 1 ? 'table' : 'tables').' copied'.($item->copied_bytes !== null ? ', '.Number::fileSize($item->copied_bytes, 1).'.' : '.'));
    }

    /**
     * Redis and Valkey count keys, not tables: the target must hold at
     * least what the copy reported (launchroomd already compared each
     * database with the source, allowing for keys that expired meanwhile).
     */
    private function verifiedKeys(ImportRunItem $item, ?DataImportResult $result): void
    {
        $keys = is_int($result?->keys) ? $result->keys : null;
        $imported = $item->state->importedKeys;
        $item->state = $item->state->changed(['targetKeys' => $keys]);

        if (($result?->empty === true || $keys === 0) && ($imported ?? 0) > 0) {
            ItemFlow::to($item, ImportItemStatus::Failed, 'The copy finished but the database is empty. Retry the copy.');

            return;
        }

        if ($imported !== null && $keys !== null && $keys < $imported) {
            ItemFlow::to($item, ImportItemStatus::Failed, 'The copy brought '.Number::format($imported).' '.($imported === 1 ? 'key' : 'keys').', but the database here has '.Number::format($keys).'. Retry the copy.');

            return;
        }

        ItemFlow::through($item, ImportItemStep::Done);
        ItemFlow::to($item, ImportItemStatus::Done, $keys === null ? 'Copied.' : Number::format($keys).' '.($keys === 1 ? 'key' : 'keys').' copied.');
    }

    /** A Redis or Valkey copy (keys instead of tables, an RDB file instead of a dump). */
    private function keyValue(PlannedDataItem $planned): bool
    {
        return in_array($planned->dumpEngine, ['redis', 'valkey'], true);
    }

    private function upload(ImportRunItem $item, ServiceInstance $instance, PlannedDataItem $planned): bool
    {
        $since = $item->state->waitingSince ?? CarbonImmutable::now()->toIso8601ZuluString();
        $changed = $item->state->waitingSince === null;
        $item->state = $item->state->changed(['waitingSince' => $since]);

        // A dump uploaded for this item on the run page: copied into its
        // own logical database (a Data tab import knows only the default one).
        $file = DataTransfer::query()
            ->where('import_run_item_id', $item->id)
            ->where('service_instance_id', $instance->id)
            ->where('purpose', TransferPurpose::DatabaseImport)
            ->where('status', TransferStatus::Ready)
            ->where('created_at', '>=', CarbonImmutable::parse($since))
            ->latest('id')
            ->first();

        if ($file instanceof DataTransfer) {
            $file->forceFill(['last_used_at' => now()])->save();
            $item->state = $item->state->changed(['transferId' => $file->id]);
            $item->expected_bytes = $file->size_bytes;
            ItemFlow::through($item, ImportItemStep::Copy);
            ItemFlow::to($item, ImportItemStatus::Pending, 'Copying your upload.');
            $item->save();

            return true;
        }

        // A dump imported on the service's Data tab lands in its default
        // database, so it counts only for an item without a target database.
        $import = $planned->targetDatabase !== null ? null : DataImportRun::query()
            ->where('service_instance_id', $instance->id)
            ->where('created_at', '>=', CarbonImmutable::parse($since))
            ->latest('id')
            ->first();

        if ($import instanceof DataImportRun && $import->status === DataImportRunStatus::Succeeded) {
            $item->data_import_run_id = $import->id;
            $item->copied_bytes = is_int($import->result?->sizeBytes) ? $import->result->sizeBytes : null;
            ItemFlow::through($item, ImportItemStep::Done);
            ItemFlow::to($item, ImportItemStatus::Done, 'Copied from your upload.');
            $item->save();

            return true;
        }

        $message = match (true) {
            $import instanceof DataImportRun && $import->status === DataImportRunStatus::Failed => 'The upload’s import failed: '.($import->error ?? 'see the service’s Data tab.').' Upload again.',
            $import instanceof DataImportRun => 'Importing your upload.',
            default => ($this->keyValue($planned) ? 'Upload an RDB file of ' : 'Upload a dump of ').($planned->targetDatabase ?? $instance->service->name).'.',
        };
        $changed = ItemFlow::to($item, $import instanceof DataImportRun && ! $import->status->isTerminal() ? ImportItemStatus::Running : ImportItemStatus::Waiting, $message) || $changed;
        $item->save();

        return $changed;
    }

    private function uploaded(ImportRunItem $item): DataTransfer
    {
        $file = DataTransfer::query()->find($item->state->transferId);

        if (! $file instanceof DataTransfer || $file->status !== TransferStatus::Ready) {
            $item->state = $item->state->changed(['transferId' => null, 'waitingSince' => CarbonImmutable::now()->toIso8601ZuluString()]);

            throw DomainRuleViolation::on('transfer', 'The uploaded file is gone. Upload it again.');
        }

        return $file;
    }

    private function empty(ImportRunItem $item, bool $chosen): bool
    {
        ItemFlow::through($item, ImportItemStep::Done);
        ItemFlow::to($item, ImportItemStatus::Done, $chosen ? 'Starts empty, as you chose.' : 'Starts empty: its data isn’t reachable from outside the source. Import it on the database’s Data tab later.');
        $item->save();

        return true;
    }

    private function copied(ImportRunItem $item, ?int $bytes): bool
    {
        if ($bytes === null || $bytes === $item->copied_bytes) {
            return false;
        }

        $item->copied_bytes = $bytes;
        $item->save();

        return true;
    }

    private function failure(?string $purpose, ?string $error): string
    {
        $error = $error === null || $error === '' ? 'the task didn’t finish.' : rtrim($error, '.').'.';

        return match ($purpose) {
            'inspect' => "launchroom couldn’t reach the database: {$error} Open it to your server at the source, then check again.",
            'import' => ucfirst($error),
            default => "The check after the copy failed: {$error}",
        };
    }
}
