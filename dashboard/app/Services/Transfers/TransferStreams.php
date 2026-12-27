<?php

declare(strict_types=1);

namespace App\Services\Transfers;

use App\Data\Protocol\V1\DataExportResult;
use App\Data\Protocol\V1\DataImportResult;
use App\Data\Protocol\V1\FileDetails;
use App\Enums\Backups\FileDetailsMissing;
use App\Enums\HoldKind;
use App\Enums\Transfers\ExportRunStatus;
use App\Enums\Transfers\ImportRunStatus;
use App\Enums\Transfers\StreamRefusal;
use App\Enums\Transfers\TransferMode;
use App\Enums\Transfers\TransferStatus;
use App\Models\DaemonTask;
use App\Models\Transfers\DataExportRun;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Services\Holds\Holds;
use App\Services\Holds\ImportHolds;
use App\Services\Tasks\TaskCancellation;
use App\Support\Backups\FileDetailsWords;
use Illuminate\Support\Facades\DB;

/**
 * Files on their way from one server to another in order, while both work
 * (D170, docs/14 §13.5): the dashboard keeps only the chunks the target
 * hasn't confirmed. Callers of the changing methods own the transaction.
 */
final readonly class TransferStreams
{
    public function __construct(
        private TransferStore $store,
        private TaskCancellation $tasks,
    ) {}

    /** The digest of chunk $n as it was received, or null. */
    public static function digestOf(DataTransfer $transfer, int $n): ?string
    {
        $digest = DB::table('transfer_chunk_digests')->where('transfer_id', $transfer->id)->where('n', $n)->value('sha256');

        return is_string($digest) ? $digest : null;
    }

    /** Why the chunks that passed through aren't what the source says it sent, or null. */
    public static function received(DataTransfer $transfer, DataExportResult $result): ?string
    {
        if ($result->chunks < 1 || $result->chunks !== $transfer->next_chunk || $result->sizeBytes !== $transfer->size_bytes) {
            return 'The copy arrived incomplete.';
        }

        $hash = hash_init('sha256');
        $count = 0;

        foreach (DB::table('transfer_chunk_digests')->where('transfer_id', $transfer->id)->orderBy('n')->select(['n', 'sha256'])->cursor() as $row) {
            if (! is_string($row->sha256) || ! is_numeric($row->n) || (int) $row->n !== $count) {
                return 'The copy arrived incomplete.';
            }

            hash_update($hash, (string) hex2bin($row->sha256));
            $count++;
        }

        return $count === $result->chunks && hash_equals(hash_final($hash), strtolower($result->sha256)) ? null : 'The copy arrived damaged.';
    }

    /**
     * Why the data on the target doesn't count as copied, or null. Fails
     * closed: the target must have read back what it wrote and compared it,
     * and both servers must name the same data.
     */
    public static function unproven(DataImportRun $run, ?DataImportResult $written): ?string
    {
        $export = DataExportRun::query()->where('transfer_id', $run->transfer_id)->where('status', ExportRunStatus::Ready->value)->with('daemonTask')->latest('id')->first();
        $sent = $export?->daemonTask?->result?->dataExport;

        if (! $written instanceof DataImportResult || ! $sent instanceof DataExportResult || $written->verified !== true) {
            return 'The copy couldn’t be confirmed on the new server’s disk.';
        }

        $same = $written->sizeBytes === $sent->sizeBytes
            && $written->chunks === $sent->chunks
            && is_string($written->sha256) && hash_equals(strtolower($sent->sha256), strtolower($written->sha256))
            // launchroomd leaves out a zero: an empty volume has no files.
            && self::count($written->files) === self::count($sent->files)
            && self::count($written->contentBytes) === self::count($sent->contentBytes);

        if (! $same) {
            return 'What arrived isn’t what was sent.';
        }

        // A Bucket without its files' content types isn't the same Bucket.
        if (FileDetailsWords::matters($run->serviceInstance) && (! self::detailsKept($sent->fileDetails) || ! self::detailsKept($written->fileDetails))) {
            return 'Some files’ details, such as their content types, couldn’t be copied.';
        }

        return null;
    }

    private static function count(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private static function detailsKept(mixed $details): bool
    {
        return $details instanceof FileDetails && ! FileDetails::missing($details) instanceof FileDetailsMissing && (! is_int($details->skipped) || $details->skipped === 0);
    }

    /** What stopped the stream, as one of its servers said. */
    public static function refusal(DataTransfer $transfer): ?StreamRefusal
    {
        $tasks = DaemonTask::query()
            ->whereIn('id', [
                ...DataExportRun::query()->where('transfer_id', $transfer->id)->whereNotNull('daemon_task_id')->pluck('daemon_task_id')->all(),
                ...DataImportRun::query()->where('transfer_id', $transfer->id)->whereNotNull('daemon_task_id')->pluck('daemon_task_id')->all(),
            ])
            ->latest('id')
            ->get();

        foreach ($tasks as $task) {
            if ($task->result?->streamRefusal instanceof StreamRefusal) {
                return $task->result->streamRefusal;
            }
        }

        return null;
    }

    /**
     * Forgets everything sent so far: the target reads from the start.
     * The export that sent it ends without failing the stream, and the move
     * creates a new one.
     */
    public function startOver(DataTransfer $transfer): void
    {
        $this->endExports($transfer, 'The other server started over.');

        if ($transfer->status === TransferStatus::Ready) {
            $transfer->forceFill(['chunk_count' => 0, 'digest' => null, 'completed_at' => null]);
            $transfer->transitionTo(TransferStatus::Receiving);
        }

        DB::table('transfer_chunk_digests')->where('transfer_id', $transfer->id)->delete();
        $transfer->forceFill(['next_chunk' => 0, 'acked_chunk' => 0, 'size_bytes' => 0])->save();
        $this->store->delete($transfer);
    }

    /**
     * Ends a stream and both of its tasks, and deletes what it left on the
     * dashboard's disk. Nothing happens to one that ended.
     */
    public function end(DataTransfer $transfer, string $note): void
    {
        if ($transfer->mode !== TransferMode::Stream) {
            return;
        }

        $this->endExports($transfer, $note);

        foreach (DataImportRun::query()->where('transfer_id', $transfer->id)->whereIn('status', ImportRunStatus::nonTerminal())->with(['daemonTask', 'volume'])->get() as $run) {
            $held = ImportHolds::heldBy($run);
            $run->transitionTo($run->status->isWaiting() ? ImportRunStatus::Cancelled : ImportRunStatus::Failed, $note);

            if ($run->daemonTask instanceof DaemonTask) {
                $this->tasks->cancel($run->daemonTask);
            }

            Holds::changed(HoldKind::Import, $held, ImportHolds::alsoServers($run));
        }

        $transfer->refresh();

        if (! $transfer->status->isTerminal()) {
            $transfer->transitionTo(TransferStatus::Failed, $note);
        }

        DB::table('transfer_chunk_digests')->where('transfer_id', $transfer->id)->delete();
        $this->store->delete($transfer);
    }

    /** Whether a server may still be writing an earlier copy of the volume. */
    public static function writing(int $volumeId): bool
    {
        return DaemonTask::query()
            ->open()
            ->whereIn('id', DataImportRun::query()->select('daemon_task_id')->where('volume_id', $volumeId)->whereNotNull('daemon_task_id'))
            ->exists();
    }

    private function endExports(DataTransfer $transfer, string $note): void
    {
        foreach (DataExportRun::query()->where('transfer_id', $transfer->id)->whereIn('status', ExportRunStatus::nonTerminal())->with('daemonTask')->get() as $run) {
            // Its task's end is no news any more (SyncTransferTasks only looks at a running export).
            $run->transitionTo($run->status === ExportRunStatus::Ready ? ExportRunStatus::Expired : ExportRunStatus::Failed, $note);

            if ($run->daemonTask instanceof DaemonTask) {
                $this->tasks->cancel($run->daemonTask);
            }
        }
    }
}
