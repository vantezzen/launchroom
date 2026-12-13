<?php

declare(strict_types=1);

namespace App\Actions\Buckets;

use App\Data\Protocol\V1\ObjectCopyResult;
use App\Enums\Buckets\BucketBackingStatus;
use App\Enums\DaemonTaskStatus;
use App\Enums\DeploymentStatus;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Placement;
use App\Services\Buckets\BackingCopyTasks;
use App\Services\Buckets\BucketBackings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

/**
 * Moves the copies of Bucket service files along (D150): when every copy
 * task to the provider succeeded the environment switches to it (staged);
 * a move back starts its copies once the bucket on the server runs again,
 * and switches apps back when they are done. A failed copy stops the move
 * with the task's error; a retry continues where it stopped. Idempotent:
 * runs on every finished copy task and on the transfers tick.
 */
final readonly class AdvanceBucketBackings
{
    public function __construct(
        private BucketBackings $backings,
        private BackingCopyTasks $copies,
    ) {}

    /**
     * @return int moves that changed
     */
    public function handle(?int $backingId = null): int
    {
        $ids = BucketBacking::query()
            ->whereIn('status', [BucketBackingStatus::Copying->value, BucketBackingStatus::Returning->value])
            ->when($backingId !== null, static fn ($query) => $query->whereKey($backingId))
            ->orderBy('id')
            ->pluck('id');
        $changed = 0;

        foreach ($ids as $id) {
            if (is_int($id) && $this->advance($id)) {
                $changed++;
            }
        }

        return $changed;
    }

    private function advance(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $backing = BucketBacking::query()->whereKey($id)->with('serviceInstance.environment.project', 'serviceInstance.service')->lockForUpdate()->first();

            if (! $backing instanceof BucketBacking || ! $backing->status->copying()) {
                return false;
            }

            if ($backing->status === BucketBackingStatus::Returning && ($backing->copy_task_ids ?? []) === []) {
                return $this->startReturnCopy($backing);
            }

            $tasks = BackingCopyTasks::tasks($backing->copy_task_ids);

            if ($tasks === [] || array_any($tasks, static fn (DaemonTask $task): bool => ! $task->status->isTerminal())) {
                return false;
            }

            $failed = array_find($tasks, static fn (DaemonTask $task): bool => $task->status !== DaemonTaskStatus::Succeeded);

            if ($failed instanceof DaemonTask) {
                $backing->transitionTo(
                    $backing->status === BucketBackingStatus::Copying ? BucketBackingStatus::CopyFailed : BucketBackingStatus::ReturnFailed,
                    $failed->status === DaemonTaskStatus::Cancelled ? 'The copy was cancelled.' : ($failed->error ?? 'The copy failed.'),
                );

                return true;
            }

            $backing->copy_result = $this->totals($tasks);
            $backing->save();

            if ($backing->status === BucketBackingStatus::Copying) {
                $this->backings->activate($backing);
            } else {
                $environment = $backing->serviceInstance->environment->public_id;
                $this->backings->finishReturn($backing);
                event(new CanvasChanged($environment));
            }

            return true;
        });
    }

    /**
     * A move back copies once the bucket on the server runs again (its
     * deploy); until then it waits.
     */
    private function startReturnCopy(BucketBacking $backing): bool
    {
        $instance = $backing->serviceInstance;
        $active = $instance->active_deployment_id === null ? null : Deployment::query()->find($instance->active_deployment_id);

        if (! $active instanceof Deployment || $active->status !== DeploymentStatus::Active || ! BackingCopyTasks::placement($instance) instanceof Placement) {
            return false;
        }

        try {
            $backing->copy_task_ids = $this->copies->fromProvider($backing);
            $backing->save();
        } catch (DomainRuleViolation $e) {
            $backing->transitionTo(BucketBackingStatus::ReturnFailed, $e->getMessage());
        }

        return true;
    }

    /**
     * @param  list<DaemonTask>  $tasks
     * @return array{objects: int, bytes: int, copied: int, copiedBytes: int, present: int}
     */
    private function totals(array $tasks): array
    {
        $totals = ['objects' => 0, 'bytes' => 0, 'copied' => 0, 'copiedBytes' => 0, 'present' => 0];

        foreach ($tasks as $task) {
            $result = $task->result?->objectCopy;

            if (! $result instanceof ObjectCopyResult) {
                continue;
            }

            foreach (array_keys($totals) as $field) {
                $value = $result->{$field};
                $totals[$field] += $value instanceof Optional ? 0 : $value;
            }
        }

        return $totals;
    }
}
