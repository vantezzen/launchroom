<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Data\Imports\PlannedBucketItem;
use App\Data\Imports\PlannedDataItem;
use App\Data\Protocol\V1\ObjectCopyResult;
use App\Enums\DaemonTaskStatus;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\SourceBucketKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Queries\Imports\ImportDataTarget;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Imports\ImportObjectTasks;
use App\Services\Imports\ImportVault;
use App\Support\Imports\BucketUrls;
use App\Support\Imports\ItemFlow;
use Illuminate\Support\Number;
use Spatie\LaravelData\Optional;

/**
 * One step of a bucket item (D144, docs/25 §4.5): once its project runs
 * (and, for Supabase Storage or files found by URL, once the database
 * arrived), list_files (object_copy inspect: count and size, refused above
 * the cap) → copy_files (object_copy copy: what the target doesn't hold
 * yet; a retry continues) → files_copied, then the read-only scan of the
 * imported database for links to the old files. Each task id is recorded
 * first, so a restart waits for the same task. Nothing is deleted at the
 * source or the target.
 */
final readonly class AdvanceBucketItem
{
    public function __construct(
        private ImportObjectTasks $tasks,
        private ImportVault $vault,
    ) {}

    public function handle(ImportRun $run, ImportRunItem $item): bool
    {
        if ($item->status->isSettled()) {
            return false;
        }

        $planned = $run->plan?->bucket($item->key);
        $project = $run->items->firstWhere('key', $item->project_key);

        if (! $planned instanceof PlannedBucketItem || ! $project instanceof ImportRunItem) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'This bucket isn’t in the plan anymore.');
        }

        if (in_array($project->status, [ImportItemStatus::Skipped, ImportItemStatus::Cancelled], true)) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped with its project.');
        }

        $question = $planned->question === null ? null : $run->plan->question($planned->question);

        if ($question !== null && ! $question->isSettled()) {
            $changed = $item->state->question !== $question->id;
            $item->state = $item->state->changed(['question' => $question->id]);

            return ItemFlow::to($item, ImportItemStatus::Waiting, $question->title) || $changed;
        }

        if ($question?->choice() === NeedsYouChoice::KeepAtSource) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, "The files stay at {$run->source_label}, as you chose.");
        }

        if ($project->status !== ImportItemStatus::Done) {
            return ItemFlow::to($item, ImportItemStatus::Pending, 'Waits for the project to deploy.');
        }

        // The files stayed at the provider (D150): production uses them from there.
        if ($planned->atProvider) {
            return ItemFlow::to($item, ImportItemStatus::Done, 'The files stay where they are. Production uses them from there.');
        }

        $data = $planned->dataItem === null ? null : $run->items->firstWhere('key', $planned->dataItem);

        if ($data instanceof ImportRunItem && ! $data->status->isSettled()) {
            return ItemFlow::to($item, ImportItemStatus::Pending, $planned->kind === SourceBucketKind::Urls ? 'Waits for the database, which holds the links.' : 'Waits for the database, which holds the file records.');
        }

        if ($data instanceof ImportRunItem && $data->status !== ImportItemStatus::Done) {
            return ItemFlow::to($item, ImportItemStatus::Skipped, 'Skipped: the database wasn’t copied, so the files have nothing to belong to.');
        }

        $target = $this->instance($project, $planned->service);
        $placement = $target instanceof ServiceInstance ? DatabaseWorkloads::servingPlacement($target) : null;

        if (! $target instanceof ServiceInstance) {
            return ItemFlow::to($item, ImportItemStatus::Failed, 'The service the files go into was removed from the project.');
        }

        if (! $placement instanceof Placement) {
            return ItemFlow::to($item, ImportItemStatus::Pending, "Waits for {$target->service->name} to start.");
        }

        try {
            return $item->daemon_task_id !== null
                ? $this->follow($item, $planned)
                : $this->start($run, $item, $planned, $placement);
        } catch (DomainRuleViolation $e) {
            $item->daemon_task_id = null;

            return ItemFlow::to($item, ImportItemStatus::Failed, $e->getMessage());
        }
    }

    private function start(ImportRun $run, ImportRunItem $item, PlannedBucketItem $planned, Placement $placement): bool
    {
        $keys = $planned->question === null ? null : $run->plan?->question($planned->question)?->answer?->valueRef;

        [$task, $purpose, $message] = match ($item->step) {
            ImportItemStep::ListFiles => [$this->tasks->list($run->team_id, $planned, $placement, $this->databasePlacement($run, $planned), $this->vault->values($run), $keys), 'list', "Listing the files of {$planned->name}."],
            ImportItemStep::CopyFiles => [$this->tasks->copy($run->team_id, $planned, $placement, $this->databasePlacement($run, $planned), $this->vault->values($run), $keys), 'copy', 'Copying files.'],
            ImportItemStep::FilesCopied => $this->scan($run, $planned),
            default => [null, null, null],
        };

        if (! $task instanceof DaemonTask) {
            ItemFlow::to($item, ImportItemStatus::Done, $this->summary($item));
            $item->save();

            return true;
        }

        $item->daemon_task_id = $task->id;
        $item->state = $item->state->changed(['serverId' => $task->server_id, 'task' => $purpose, 'question' => null]);
        ItemFlow::to($item, ImportItemStatus::Running, $message);
        $item->save();

        return true;
    }

    /**
     * The scan after the copy, when a copied relational database is there
     * to read.
     *
     * @return array{DaemonTask|null, string|null, string|null}
     */
    private function scan(ImportRun $run, PlannedBucketItem $planned): array
    {
        $prefixes = BucketUrls::oldPrefixes($planned);
        $data = $this->relationalData($run, $planned);
        $placement = $data instanceof PlannedDataItem ? $this->dataPlacement($run, $data) : null;

        if ($prefixes === [] || ! $data instanceof PlannedDataItem || ! $placement instanceof Placement) {
            return [null, null, null];
        }

        return [$this->tasks->scan($run->team_id, $placement, $data->dumpEngine, $data->targetDatabase, $prefixes), 'scan', 'Looking for links to the old files in the database.'];
    }

    private function follow(ImportRunItem $item, PlannedBucketItem $planned): bool
    {
        $task = DaemonTask::query()->find($item->daemon_task_id);

        if (! $task instanceof DaemonTask) {
            $item->daemon_task_id = null;
            $item->save();

            return true;
        }

        if (! in_array($task->status, [DaemonTaskStatus::Succeeded, DaemonTaskStatus::Failed, DaemonTaskStatus::Cancelled], true)) {
            return false;
        }

        $purpose = $item->state->task;
        $item->daemon_task_id = null;
        $item->state = $item->state->changed(['task' => null]);
        $result = $task->result?->objectCopy;

        if ($task->status !== DaemonTaskStatus::Succeeded || ! $result instanceof ObjectCopyResult) {
            // The scan only helps: the files are copied either way.
            if ($purpose === 'scan') {
                $item->state = $item->state->changed(['urlColumns' => []]);
                ItemFlow::to($item, ImportItemStatus::Done, $this->summary($item));
                $item->save();

                return true;
            }

            $error = $task->error === null || $task->error === '' ? 'the task didn’t finish.' : rtrim($task->error, '.').'.';

            return ItemFlow::to($item, ImportItemStatus::Failed, $purpose === 'list'
                ? "launchroom couldn’t list {$planned->name}: {$error} Check the keys and that the bucket exists, then retry."
                : ucfirst($error).' Retry: what was copied stays and isn’t copied again.');
        }

        match ($purpose) {
            'list' => $this->listed($item, $planned, $result),
            'copy' => $this->copied($item, $result),
            default => $this->scanned($item, $result),
        };
        $item->save();

        return true;
    }

    private function listed(ImportRunItem $item, PlannedBucketItem $planned, ObjectCopyResult $result): void
    {
        $objects = $this->int($result->objects);
        $bytes = $this->int($result->bytes);
        $item->state = $item->state->changed(['objects' => $objects, 'sourceBytes' => $bytes, 'presentObjects' => $this->int($result->present)]);
        $item->expected_bytes = $bytes;

        if ($result->overLimit === true) {
            ItemFlow::to($item, ImportItemStatus::Failed, "{$planned->name} holds more than an import copies (".Number::format($objects).' files, '.Number::fileSize($bytes, 1).'). Raise LAUNCHROOM_IMPORT_OBJECT_COPY_MAX_BYTES or copy it yourself.');

            return;
        }

        ItemFlow::through($item, ImportItemStep::CopyFiles);
        ItemFlow::to($item, ImportItemStatus::Pending);
    }

    private function copied(ImportRunItem $item, ObjectCopyResult $result): void
    {
        $bytes = $this->int($result->copiedBytes);
        $item->copied_bytes = ($item->copied_bytes ?? 0) + $bytes;
        $item->state = $item->state->changed([
            'copiedObjects' => $this->int($result->copied),
            'presentObjects' => $this->int($result->present),
            'failedObjects' => $this->int($result->failed),
            'objects' => is_int($result->objects) ? $result->objects : $item->state->objects,
        ]);
        ItemFlow::through($item, ImportItemStep::FilesCopied);
        ItemFlow::to($item, ImportItemStatus::Pending, $this->summary($item));
    }

    private function scanned(ImportRunItem $item, ObjectCopyResult $result): void
    {
        $columns = [];

        foreach (is_array($result->columns) ? $result->columns : [] as $column) {
            $key = $column['table'].'.'.$column['column'];
            $columns[$key] = [
                'table' => $column['table'],
                'column' => $column['column'],
                'rows' => ($columns[$key]['rows'] ?? 0) + $column['rows'],
                'capped' => ($columns[$key]['capped'] ?? false) || ($column['capped'] ?? false),
            ];
        }

        usort($columns, static fn (array $a, array $b): int => $b['rows'] <=> $a['rows']);
        $item->state = $item->state->changed(['urlColumns' => $columns]);
        ItemFlow::to($item, ImportItemStatus::Done, $this->summary($item));
    }

    private function summary(ImportRunItem $item): string
    {
        $state = $item->state;
        $total = ($state->copiedObjects ?? 0) + ($state->presentObjects ?? 0);
        $text = Number::format($total).' '.($total === 1 ? 'file' : 'files').' copied'.($item->copied_bytes ? ', '.Number::fileSize($item->copied_bytes, 1) : '').'.';

        if (($state->failedObjects ?? 0) > 0) {
            $text .= ' '.Number::format((int) $state->failedObjects).' linked '.($state->failedObjects === 1 ? 'file wasn’t' : 'files weren’t').' there anymore.';
        }

        return $text;
    }

    private function instance(ImportRunItem $project, string $key): ?ServiceInstance
    {
        $serviceId = $project->state->services[$key] ?? null;

        return $serviceId === null || $project->state->environmentId === null ? null : ServiceInstance::query()
            ->where('environment_id', $project->state->environmentId)
            ->where('service_id', $serviceId)
            ->with('service')
            ->first();
    }

    /**
     * The database a by-URL copy reads its links from.
     *
     * @return array{placement: Placement, engine: string, database: string|null}|null
     */
    private function databasePlacement(ImportRun $run, PlannedBucketItem $planned): ?array
    {
        if ($planned->kind !== SourceBucketKind::Urls) {
            return null;
        }

        $data = $planned->dataItem === null ? null : $run->plan?->dataItem($planned->dataItem);
        $placement = $data instanceof PlannedDataItem ? $this->dataPlacement($run, $data) : null;

        if (! $data instanceof PlannedDataItem || ! $placement instanceof Placement) {
            throw DomainRuleViolation::on('database', 'The database that holds the links isn’t running.');
        }

        return ['placement' => $placement, 'engine' => $data->dumpEngine, 'database' => $data->targetDatabase];
    }

    /** The project's copied relational database the scan reads. */
    private function relationalData(ImportRun $run, PlannedBucketItem $planned): ?PlannedDataItem
    {
        foreach ($run->plan->data ?? [] as $data) {
            $item = $run->items->firstWhere('key', $data->key);

            if ($data->project === $planned->project && in_array($data->dumpEngine, ['postgres', 'mysql', 'mariadb'], true)
                && $item instanceof ImportRunItem && $item->status === ImportItemStatus::Done && $item->step === ImportItemStep::Done) {
                return $data;
            }
        }

        return null;
    }

    private function dataPlacement(ImportRun $run, PlannedDataItem $data): ?Placement
    {
        $item = $run->items->firstWhere('key', $data->key);
        $owner = $item instanceof ImportRunItem ? ImportDataTarget::owner($run, $item) : null;
        $instance = $owner instanceof ImportRunItem ? ImportDataTarget::instance($owner, $data) : null;

        return $instance instanceof ServiceInstance ? DatabaseWorkloads::servingPlacement($instance) : null;
    }

    private function int(int|Optional $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
