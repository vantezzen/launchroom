<?php

declare(strict_types=1);

namespace App\Services\Moves;

use App\Data\Moves\MovePlaceData;
use App\Data\Moves\MoveTransferData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\Transfers\DataSubject;
use App\Enums\Transfers\ExportRunStatus;
use App\Enums\Transfers\ExportSource;
use App\Enums\Transfers\ImportRunStatus;
use App\Enums\Transfers\StreamRefusal;
use App\Enums\Transfers\TransferPurpose;
use App\Enums\Transfers\TransferStatus;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataExportRun;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Models\Volume;
use App\Services\Transfers\TransferRuns;
use App\Services\Transfers\TransferStreams;
use App\Services\Transfers\TransferTasks;

/**
 * The volumes of a moving service on their way from one server to the other
 * (D170, docs/14 §13.5): one stream each. The target's import comes first;
 * the source sends once it is there. A copy that differs starts over, three
 * attempts in all.
 */
final readonly class MoveStreams
{
    public function __construct(
        private TransferRuns $runs,
        private TransferTasks $tasks,
        private TransferStreams $streams,
    ) {}

    /** Whether files go from $source to $target like this. */
    public static function between(Server $source, Server $target): bool
    {
        return $source->supportsDaemonFeature(DaemonFeature::StreamTransfer) && $target->supportsDaemonFeature(DaemonFeature::StreamTransfer);
    }

    /**
     * Starts the import of every volume that moved to the target. Not while
     * an earlier copy may still be written there.
     */
    public function start(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): bool
    {
        $volumes = $this->volumes($move, $item, $instance);

        if (array_any($volumes, static fn (Volume $volume): bool => TransferStreams::writing($volume->id))) {
            return false;
        }

        $attempts = config()->integer('launchroom.transfers.stream_attempts');
        $item->forceFill(['copied_bytes' => 0, 'transfers' => array_map(fn (Volume $volume): MoveTransferData => $this->open($move, $item, $instance, $volume, $attempts), $volumes)]);

        return true;
    }

    public function advance(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): StreamStep
    {
        $entries = [];
        $changed = false;
        $done = true;

        foreach ($item->transfers->items() as $entry) {
            $run = $entry->import === null ? null : DataImportRun::query()->where('public_id', $entry->import)->with(['transfer', 'daemonTask'])->first();
            $transfer = $run?->transfer;
            $volume = $run?->volume_id === null ? null : $instance->volumes->firstWhere('id', $run->volume_id);

            if (! $run instanceof DataImportRun || ! $transfer instanceof DataTransfer || ! $volume instanceof Volume) {
                return new StreamStep(changed: true, failure: 'The copy of its data is gone.');
            }

            if ($run->status === ImportRunStatus::Succeeded) {
                $entries[] = $entry;

                continue;
            }

            $done = false;

            if ($transfer->status->isTerminal() || ! in_array($run->status, ImportRunStatus::nonTerminal(), true)) {
                $refusal = TransferStreams::refusal($transfer);
                $left = ($transfer->attempts_left ?? 1) - max(1, $run->daemonTask->attempt ?? 0);

                if ($refusal !== StreamRefusal::StreamDiffers || $left < 1) {
                    return new StreamStep(changed: true, failure: $this->failure($move, $refusal, $run, $transfer));
                }

                $this->streams->end($transfer, 'The copy starts over.');

                if (TransferStreams::writing($volume->id)) {
                    // The next tick: the old import still has to let go.
                    $entries[] = $entry;

                    continue;
                }

                $entries[] = $this->open($move, $item, $instance, $volume, $left);
                $changed = true;

                continue;
            }

            if ($this->needsExport($run, $transfer)) {
                $task = $this->tasks->exportStream($move->source, $instance->team_id, $volume->public_id, $transfer);
                $export = $this->runs->export($instance, DataSubject::Volume, $volume, ExportSource::Live, null, $transfer, $task->id, null);
                $entries[] = new MoveTransferData(volume: $entry->volume, backup: $entry->backup, export: $export->public_id, import: $entry->import);
                $changed = true;

                continue;
            }

            $entries[] = $entry;
        }

        $item->forceFill(['transfers' => $entries]);

        if ($done) {
            $item->copied_bytes = $item->transferredBytes();
        }

        $item->save();

        return new StreamStep(done: $done, changed: $changed);
    }

    /** Ends what still runs and frees the dashboard's disk. The volume on the source was only read. */
    public function end(ServerMoveItem $item, string $note): void
    {
        foreach ($item->streams() as $transfer) {
            $this->streams->end($transfer, $note);
        }
    }

    /** The source sends once the target reads: nothing piles up for a server that isn't there. */
    private function needsExport(DataImportRun $run, DataTransfer $transfer): bool
    {
        return $transfer->status === TransferStatus::Receiving
            && $run->status === ImportRunStatus::Importing
            && $run->daemonTask?->status === DaemonTaskStatus::Leased
            && ! DataExportRun::query()->where('transfer_id', $transfer->id)->where('status', ExportRunStatus::Preparing->value)->exists();
    }

    private function open(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, Volume $volume, int $attempts): MoveTransferData
    {
        $place = array_find($item->places->items(), static fn (MovePlaceData $place): bool => $place->volume === $volume->public_id);
        $transfer = $this->runs->outgoing(
            $instance,
            $volume,
            TransferPurpose::VolumeExport,
            $instance->service->slug.'-'.substr($volume->public_id, 4, 8).'.tar',
            null,
            now()->addSeconds(config()->integer('launchroom.transfers.stream_timeout_seconds'))->addHours(2),
            $place->bytes ?? $volume->size_bytes ?? 0,
            $attempts,
        );
        $run = $this->runs->import($instance, DataSubject::Volume, $volume, $transfer, "Moved from {$move->source->name}", $move->target_server_id, replace: true, stopDependents: true, user: null);

        return new MoveTransferData(volume: $volume->public_id, import: $run->public_id);
    }

    private function failure(ServerMove $move, ?StreamRefusal $refusal, DataImportRun $run, DataTransfer $transfer): string
    {
        [$source, $target] = [$move->source->name, $move->target->name];

        return match ($refusal) {
            StreamRefusal::SourceInUse => "Something on {$source} still used its data, so it couldn’t be copied.",
            StreamRefusal::NoSpace => "Its data doesn’t fit on {$target}.",
            StreamRefusal::StreamDiffers => 'The copy arrived differently each time, so it was given up after '.config()->integer('launchroom.transfers.stream_attempts').' attempts.',
            StreamRefusal::TargetDiffers => "{$target} didn’t keep the data as it was written. Check the disk of {$target} for errors before you try again.",
            null => 'Copying it to '.$target.' failed: '.rtrim($run->error ?? $transfer->error ?? 'the copy ended early', '.').'.',
        };
    }

    /**
     * @return list<Volume>
     */
    private function volumes(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): array
    {
        $moved = array_map(static fn (MovePlaceData $place): string => $place->volume, $item->places->items());

        return array_values($instance->volumes->filter(static fn (Volume $volume): bool => $volume->server_id === $move->target_server_id && in_array($volume->public_id, $moved, true))->all());
    }
}
