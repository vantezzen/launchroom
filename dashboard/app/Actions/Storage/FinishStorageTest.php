<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Storage\StorageSpeedData;
use App\Enums\DaemonTaskStatus;
use App\Events\Broadcasts\StorageUpdated;
use App\Models\DaemonTask;
use App\Models\Storage\Storage;
use Illuminate\Support\Facades\DB;

/**
 * A speed test of a storage ended (D170): keeps its numbers. A failed one
 * leaves them as they are. The first one after a setup is tried again quietly.
 */
final readonly class FinishStorageTest
{
    /** The test after a setup is tried this often before the page says that it didn't work. */
    private const int FIRST_TRIES = 3;

    public function handle(DaemonTask $task): void
    {
        DB::transaction(static function () use ($task): void {
            $storage = Storage::query()->where('test_task_id', $task->id)->lockForUpdate()->first();

            if (! $storage instanceof Storage) {
                return;
            }

            $disk = $task->result?->serverTest?->disk;

            if ($task->status === DaemonTaskStatus::Succeeded && $disk instanceof ServerTestDisk && $task->server !== null) {
                $storage->forceFill([
                    'speed' => new StorageSpeedData($task->server->public_id, $disk),
                    'speed_tested_at' => $task->finished_at ?? now(),
                    'first_test_due_at' => null,
                ])->save();
            } elseif ($storage->first_test_due_at !== null) {
                $tries = $storage->first_test_tries + 1;
                $storage->forceFill([
                    'first_test_tries' => $tries,
                    'first_test_due_at' => $tries < self::FIRST_TRIES ? now()->addMinutes($tries) : null,
                ])->save();
            }

            StorageUpdated::about($storage);
        });
    }
}
