<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Backups\TakeSafetySnapshot;
use App\Actions\Deployments\AttemptRedeploy;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Transfers\AdvanceImports;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Moves\MovePlaceData;
use App\Data\Moves\MoveTransferData;
use App\Data\Storage\StoragePlaceData;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\DeploymentStatus;
use App\Enums\HoldKind;
use App\Enums\Moves\HandoverStep;
use App\Enums\Moves\MoveImagePlatform;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveScope;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServiceKind;
use App\Enums\Storage\VolumeCopyReason;
use App\Enums\Transfers\DataSubject;
use App\Enums\Transfers\ExportRunStatus;
use App\Enums\Transfers\ExportSource;
use App\Enums\Transfers\ImportRunStatus;
use App\Enums\Transfers\TransferPurpose;
use App\Enums\WorkloadRole;
use App\Events\NodeStateInvalidated;
use App\Jobs\Moves\AdvanceServerMovesJob;
use App\Models\Backups\BackupRun;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Transfers\DataExportRun;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Models\User;
use App\Models\Volume;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Holds\Holds;
use App\Services\Holds\MoveHolds;
use App\Services\Moves\HandoverPlanner;
use App\Services\Moves\MoveImages;
use App\Services\Moves\MovePlanner;
use App\Services\Moves\MoveStreams;
use App\Services\Storage\VolumePlaces;
use App\Services\Tasks\TaskCancellation;
use App\Services\Transfers\ImportTarget;
use App\Services\Transfers\TransferRuns;
use App\Services\Transfers\TransferTasks;
use App\Support\Backups\FileDetailsWords;
use App\Support\Network\MeshMembership;
use App\Support\Refusal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves server moves forward (docs/14 §13.2), right after one starts, after
 * each change, and from `launchroom:moves:tick` every minute. Idempotent:
 * every step re-reads what it waits for.
 *
 * - Stateless services are redeployed all at once while the source drains:
 *   rolling updates, so the old replica serves until the new one is healthy.
 * - Stateful services move one at a time (one copy through the dashboard's
 *   disk at a time, a short downtime per service). While all still run: build
 *   for the target's platform when it differs, and load every image there.
 *   Then per service: [fresh backup] → stop the writers → export from the source
 *   (D55 db_export / volume_export, live) → **cutover**: its source
 *   placements go, its volumes now belong to the target (the source's
 *   Docker volume is kept untouched) → the database starts empty on the
 *   target / its volumes are created there → import (db_import /
 *   volume_import from the same transfer) → [files: start on the target] →
 *   done, the writers start again.
 * - Files go from one server to the other in one step when both can (D170,
 *   docs/14 §13.5): stop → cutover → import and export together
 *   ({@see MoveStreams}). The source keeps its volume and its declaration
 *   until the copy was compared on the target's disk.
 * - Moves of a disk or of one service on shared storage (D170, docs/14
 *   §13.8) copy nothing: all their services are prepared, stop together, the
 *   data changes its server ({@see AdvanceHandover}), and they start there.
 *   After that only a new move goes back.
 * - A failure (or a cancel) after the cutover rolls the service back: its
 *   volumes return to the source and it is redeployed there, on the data it
 *   had when it stopped.
 */
final readonly class AdvanceServerMoves
{
    private const int IMAGE_FRESH_MINUTES = 10;

    private const int NETWORK_WAIT_MINUTES = 5;

    public function __construct(
        private AttemptRedeploy $redeploy,
        private PrebuildForPlatform $prebuild,
        private TakeSafetySnapshot $safety,
        private TransferRuns $runs,
        private TransferTasks $tasks,
        private RenderNodeState $render,
        private MovePlanner $planner,
        private RecordAuditEvent $audit,
        private AdvanceImports $imports,
        private MoveStreams $streams,
        private MoveImages $images,
        private TaskCancellation $cancellation,
        private AdvanceHandover $handover,
        private StartBroughtDisks $disks,
    ) {}

    public function handle(?int $moveId = null): int
    {
        /** @var list<int> $ids */
        $ids = ServerMove::query()
            ->advancing()
            ->when($moveId !== null, static fn ($query) => $query->whereKey($moveId))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $advanced = 0;

        foreach ($ids as $id) {
            try {
                // Several steps can follow each other in one call.
                for ($i = 0; $i < 6 && $this->advance($id); $i++) {
                    $advanced++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $advanced;
    }

    private function advance(int $id): bool
    {
        $changed = DB::transaction(function () use ($id): bool {
            $move = ServerMove::query()->whereKey($id)->with(['source', 'target'])->lockForUpdate()->first();

            if (! $move instanceof ServerMove || ! in_array($move->status, ServerMoveStatus::advancing(), true)) {
                return false;
            }

            $user = $move->created_by === null ? null : User::query()->find($move->created_by);
            /** @var list<ServerMoveItem> $items */
            $items = array_values(ServerMoveItem::query()->where('server_move_id', $move->id)->orderBy('position')->lockForUpdate()->get()->all());
            $changed = match (true) {
                $move->scope !== ServerMoveScope::Server => $move->status === ServerMoveStatus::Cancelling ? $this->cancelTogether($move, $items) : $this->together($move, $items, $user),
                $move->status === ServerMoveStatus::Cancelling => $this->cancelItems($move, $items, $user),
                default => $this->runItems($move, $items, $user),
            };

            return $this->settle($move, $items) || $changed;
        });

        if ($changed) {
            // Imports created in this step get their task without waiting for the tick.
            $this->imports->handle();
        }

        return $changed;
    }

    /**
     * @param  list<ServerMoveItem>  $items
     */
    private function runItems(ServerMove $move, array $items, ?User $user): bool
    {
        $changed = false;

        foreach ($items as $item) {
            if ($item->kind === MoveItemKind::Stateless && in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Starting], true)) {
                $changed = $this->stateless($move, $item, $user) || $changed;
            }
        }

        $current = array_find($items, static fn (ServerMoveItem $item): bool => $item->kind->isStateful() && $item->status->isActive() && $item->status !== MoveItemStatus::Building);

        if ($current instanceof ServerMoveItem) {
            return $this->stateful($move, $current, $user) || $changed;
        }

        // Stateless services move first (no downtime); a database stops its
        // apps only once they run on the target.
        if (array_any($items, static fn (ServerMoveItem $item): bool => $item->kind === MoveItemKind::Stateless && in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Starting], true))) {
            return $changed;
        }

        // Every image is on the target before the first service stops.
        $ready = [];
        $waiting = false;

        foreach ($items as $item) {
            if (! $item->kind->isStateful() || ! in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Building], true)) {
                continue;
            }

            if ($this->prepared($move, $item, $user, $ready === [])) {
                $ready[] = $item;
            } else {
                $waiting = $waiting || in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Building], true);
            }

            $changed = $item->wasChanged() || $changed;
        }

        $next = $waiting ? null : ($ready[0] ?? null);

        if ($next instanceof ServerMoveItem) {
            return $this->stateful($move, $next, $user) || $changed;
        }

        return $changed;
    }

    /**
     * A disk or one service on shared storage: nothing is copied, so every
     * service waits for the others at each step.
     *
     * @param  list<ServerMoveItem>  $items
     */
    private function together(ServerMove $move, array $items, ?User $user): bool
    {
        $changed = false;

        foreach ($items as $item) {
            if ($item->cutover_at instanceof CarbonInterface && in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Starting, MoveItemStatus::Failed], true)) {
                $changed = $this->startInPlace($move, $item, $user) || $changed;
            }
        }

        $open = array_values(array_filter($items, static fn (ServerMoveItem $item): bool => ! $item->cutover_at instanceof CarbonInterface && ! $item->status->isSettled()));

        // One that couldn't be prepared keeps the others running too.
        if ($open === [] || array_any($open, static fn (ServerMoveItem $item): bool => $item->status === MoveItemStatus::Failed)) {
            return $changed;
        }

        $running = array_values(array_filter($open, static fn (ServerMoveItem $item): bool => in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Building, MoveItemStatus::BackingUp], true)));

        if ($running !== []) {
            return $this->stopTogether($move, $running, $user) || $changed;
        }

        $stopping = array_values(array_filter($open, static fn (ServerMoveItem $item): bool => $item->status === MoveItemStatus::Stopping));

        if ($stopping !== []) {
            // A source that is off, or lost the disk, can't say that they stopped.
            if (! $this->sourceIsOut($move) && ! Holds::released($this->heldTogether($stopping))) {
                return $changed;
            }

            foreach ($stopping as $item) {
                $item->transitionTo(MoveItemStatus::Preparing, 'Stopped.');
            }

            return true;
        }

        return match ($this->handover->handle($move)) {
            HandoverStep::Changed => true,
            HandoverStep::Switched => $this->switched($move, $open, $user),
            HandoverStep::Waiting, HandoverStep::GivenBack => $changed,
        };
    }

    private function sourceIsOut(ServerMove $move): bool
    {
        return $move->takeover_confirmed_at !== null || ($move->storage instanceof Storage && HandoverPlanner::gone($move->storage, $move->source));
    }

    /**
     * @param  non-empty-list<ServerMoveItem>  $items
     */
    private function stopTogether(ServerMove $move, array $items, ?User $user): bool
    {
        if (! $this->sourceIsOut($move)) {
            $before = array_map(static fn (ServerMoveItem $item): ?string => $item->updated_at?->toIso8601String(), $items);
            $ready = true;

            foreach ($items as $item) {
                $ready = $this->readyToStop($move, $item, $user) && $ready;
            }

            if (! $ready) {
                return $before !== array_map(static fn (ServerMoveItem $item): ?string => $item->updated_at?->toIso8601String(), $items);
            }
        }

        foreach ($items as $item) {
            $item->transitionTo(MoveItemStatus::Stopping, 'Stopping it.');
        }

        Holds::changed(HoldKind::Move, $this->heldTogether($items));

        return true;
    }

    /** Built or loaded on the target and backed up, while it still runs. */
    private function readyToStop(ServerMove $move, ServerMoveItem $item, ?User $user): bool
    {
        if ($item->status !== MoveItemStatus::BackingUp) {
            $instance = $this->instance($item);

            // Nothing of it runs, so there is nothing to prepare.
            if ($instance instanceof ServiceInstance && ($instance->stopped_at !== null || $instance->active_deployment_id === null)) {
                return true;
            }

            if (! $this->prepared($move, $item, $user, true) || ! $instance instanceof ServiceInstance) {
                return false;
            }

            if (! $move->backupFirst()) {
                return true;
            }

            $runs = array_map(static fn (BackupRun $run): MoveTransferData => new MoveTransferData(volume: $run->volume?->public_id, backup: $run->public_id), $this->safety->handle($instance, BackupReason::PreMove, $user, AuditActor::system())->runs);

            if ($runs === []) {
                return true;
            }

            $item->forceFill(['transfers' => $runs]);
            $item->transitionTo(MoveItemStatus::BackingUp, 'Backing up before it stops.');

            return false;
        }

        $runs = BackupRun::query()->whereIn('public_id', $this->ids($item, 'backup'))->get();
        $failed = $runs->first(static fn (BackupRun $run): bool => $run->status === BackupRunStatus::Failed);

        if ($failed instanceof BackupRun) {
            $this->failBefore($item, 'The backup before the move failed. Nothing was changed. '.($failed->error ?? 'Unknown error'));

            return false;
        }

        return $runs->count() === count($this->ids($item, 'backup')) && $runs->every(static fn (BackupRun $run): bool => $run->status === BackupRunStatus::Succeeded);
    }

    /**
     * @param  list<ServerMoveItem>  $items
     * @return list<int>
     */
    private function heldTogether(array $items): array
    {
        return array_values(array_unique(array_merge(...array_map(MoveHolds::heldBy(...), $items))));
    }

    /**
     * @param  list<ServerMoveItem>  $items
     */
    private function switched(ServerMove $move, array $items, ?User $user): bool
    {
        foreach ($items as $item) {
            $item->forceFill(['cutover_at' => now()])->save();
        }

        foreach ($items as $item) {
            $this->startInPlace($move, $item, $user);
        }

        return true;
    }

    /** Its data belongs to the target already: it starts there, or keeps its place for another try. */
    private function startInPlace(ServerMove $move, ServerMoveItem $item, ?User $user): bool
    {
        $instance = $this->instance($item);

        if (! $instance instanceof ServiceInstance) {
            $item->transitionTo(MoveItemStatus::Skipped, 'The service no longer exists.');

            return true;
        }

        $latest = $item->deployment_id === null ? null : Deployment::query()->find($item->deployment_id);

        // Someone deployed it meanwhile: that one counts.
        if ($latest instanceof Deployment && in_array($latest->status, [DeploymentStatus::Superseded, DeploymentStatus::Failed, DeploymentStatus::Cancelled], true)) {
            $newer = Deployment::query()->where('service_instance_id', $instance->id)->where('id', '>', $latest->id)->latest('id')->first();

            if ($newer instanceof Deployment) {
                $latest = $newer;
                $item->forceFill(['deployment_id' => $newer->id])->save();
            }
        }

        if ($item->status === MoveItemStatus::Failed) {
            return $latest?->status === DeploymentStatus::Active && $this->finish($move, $item, "Runs on {$move->target->name}.");
        }

        if ($item->status === MoveItemStatus::Starting) {
            return match ($latest?->status) {
                DeploymentStatus::Active => $this->finish($move, $item, "Runs on {$move->target->name}."),
                DeploymentStatus::Failed, DeploymentStatus::Cancelled, DeploymentStatus::Superseded, null => $this->failInPlace($move, $item, $latest->failure_message ?? 'the deployment ended'),
                default => false,
            };
        }

        if ($instance->stopped_at !== null || $instance->active_deployment_id === null) {
            return $this->finish($move, $item, $instance->stopped_at === null ? 'It was never deployed.' : "It stays stopped. Its data is on {$move->target->name}.");
        }

        $deployment = $this->redeploy->handle($instance, null, $user, AuditActor::system());

        if ($item->status === MoveItemStatus::Pending || $item->status === MoveItemStatus::Preparing) {
            $held = MoveHolds::heldBy($item);
            $item->deployment_id = $deployment instanceof Deployment ? $deployment->id : null;
            $item->transitionTo(MoveItemStatus::Starting, "Starting on {$move->target->name}.");
            Holds::changed(HoldKind::Move, $held, [$move->target_server_id]);
        }

        if ($deployment instanceof Refusal) {
            return $this->failInPlace($move, $item, $deployment->message);
        }

        $this->keepImage($item, $instance, $deployment);

        return true;
    }

    private function failInPlace(ServerMove $move, ServerMoveItem $item, string $reason): bool
    {
        return $this->failBefore($item, "It didn’t start on {$move->target->name}: ".rtrim($reason, '.').'. Its data is there and unchanged.');
    }

    /**
     * Cancelled before the target got the data: once the source has it
     * again, everything starts there as it was.
     *
     * @param  list<ServerMoveItem>  $items
     */
    private function cancelTogether(ServerMove $move, array $items): bool
    {
        $changed = false;
        $preparing = array_values(array_filter($items, static fn (ServerMoveItem $item): bool => $item->status === MoveItemStatus::Preparing));

        foreach ($items as $item) {
            if (in_array($item->status, [MoveItemStatus::Pending, MoveItemStatus::Building, MoveItemStatus::BackingUp, MoveItemStatus::Stopping, MoveItemStatus::Failed], true)) {
                $held = MoveHolds::heldBy($item);
                $loading = $item->loadingImage() ? DaemonTask::query()->find($item->image_task_id) : null;
                $item->transitionTo(MoveItemStatus::Cancelled, "Stays on {$move->source->name}.");
                Holds::changed(HoldKind::Move, $held);
                $changed = true;

                if ($loading instanceof DaemonTask) {
                    $this->cancellation->cancel($loading);
                }
            }
        }

        if ($preparing === []) {
            return $changed;
        }

        $step = $this->handover->handle($move);

        if ($step !== HandoverStep::GivenBack) {
            return $step === HandoverStep::Changed || $changed;
        }

        $held = $this->heldTogether($preparing);

        foreach ($preparing as $item) {
            $item->transitionTo(MoveItemStatus::RollingBack);
            $item->transitionTo(MoveItemStatus::RolledBack, "Back on {$move->source->name}.");
        }

        Holds::changed(HoldKind::Move, $held, [$move->source_server_id]);

        return true;
    }

    /**
     * @param  list<ServerMoveItem>  $items
     */
    private function cancelItems(ServerMove $move, array $items, ?User $user): bool
    {
        $changed = false;

        foreach ($items as $item) {
            $status = $item->status;

            if ($status === MoveItemStatus::RollingBack || ($status === MoveItemStatus::Starting && $item->kind === MoveItemKind::Stateless)) {
                $changed = ($status === MoveItemStatus::RollingBack ? $this->rollingBack($move, $item) : $this->stateless($move, $item, $user)) || $changed;

                continue;
            }

            if ($status->isPastCutover()) {
                $this->rollback($move, $item, null, $user);
                $changed = true;

                continue;
            }

            if (in_array($status, [MoveItemStatus::Pending, MoveItemStatus::Building, MoveItemStatus::BackingUp, MoveItemStatus::Stopping, MoveItemStatus::Exporting, MoveItemStatus::Failed], true)) {
                $held = MoveHolds::heldBy($item);
                $loading = $item->loadingImage() ? DaemonTask::query()->find($item->image_task_id) : null;
                $item->transitionTo(MoveItemStatus::Cancelled, "Stays on {$move->source->name}.");
                Holds::changed(HoldKind::Move, $held);
                $changed = true;

                if ($loading instanceof DaemonTask) {
                    $this->cancellation->cancel($loading);
                }
            }
        }

        return $changed;
    }

    /**
     * @param  list<ServerMoveItem>  $items
     */
    private function settle(ServerMove $move, array $items): bool
    {
        if ($move->status === ServerMoveStatus::Running && array_all($items, static fn (ServerMoveItem $item): bool => $item->status->isSettled())) {
            if ($move->scope !== ServerMoveScope::Server) {
                return $this->complete($move);
            }

            // The disks it brings along come last, when everything else is there.
            if (! $this->disks->handle($move)) {
                return false;
            }

            $move->transitionTo(ServerMoveStatus::Ready);

            return true;
        }

        if ($move->status === ServerMoveStatus::Cancelling && ! $move->children()->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))->exists() && ! array_any($items, static fn (ServerMoveItem $item): bool => $item->status->isActive() || $item->status === MoveItemStatus::Pending)) {
            $move->transitionTo(ServerMoveStatus::Cancelled);
            $done = count(array_filter($items, static fn (ServerMoveItem $item): bool => $item->status === MoveItemStatus::Done));

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerMoveCancelled,
                actor: AuditActor::system(),
                teamId: $move->team_id,
                subjectType: 'server',
                subjectId: $move->source->public_id,
                meta: ['move' => $move->public_id, 'stage' => 'finished', 'movedAlready' => $done],
            ));

            if ($move->parent_id !== null) {
                dispatch(new AdvanceServerMovesJob)->afterCommit();
            }

            // The source no longer drains.
            event(new NodeStateInvalidated([$move->source_server_id, $move->target_server_id]));

            return true;
        }

        return false;
    }

    /** A disk or a service arrived: nothing is retired. */
    private function complete(ServerMove $move): bool
    {
        $move->forceFill(['error' => null]);
        $move->transitionTo(ServerMoveStatus::Completed);
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServerMoveCompleted,
            actor: AuditActor::system(),
            teamId: $move->team_id,
            subjectType: $move->storage instanceof Storage ? 'storage' : 'server',
            subjectId: $move->storage->public_id ?? $move->source->public_id,
            meta: ['move' => $move->public_id, 'scope' => $move->scope->value, 'source' => $move->source->public_id, 'target' => $move->target->public_id],
        ));

        if ($move->parent_id !== null) {
            dispatch(new AdvanceServerMovesJob)->afterCommit();
        }

        return true;
    }

    private function stateless(ServerMove $move, ServerMoveItem $item, ?User $user): bool
    {
        $instance = $this->instance($item);

        if (! $instance instanceof ServiceInstance) {
            $item->transitionTo(MoveItemStatus::Skipped, 'The service no longer exists.');

            return true;
        }

        if ($instance->stopped_at !== null) {
            // Stopped from the move page or elsewhere: it runs nowhere.
            Placement::query()->leftover()->where('service_instance_id', $instance->id)->where('server_id', $move->source_server_id)->delete();
            $item->transitionTo(MoveItemStatus::Stopped, $move->stoppedItemMessage());

            return true;
        }

        if ($item->status === MoveItemStatus::Pending) {
            $item->forceFill(['attempts' => $item->attempts + 1, 'started_at' => $item->started_at ?? now()]);

            if (! $this->runsOn($instance, $move->source_server_id)) {
                $elsewhere = $this->servers($instance);
                Placement::query()->leftover()->where('service_instance_id', $instance->id)->where('server_id', $move->source_server_id)->delete();

                if ($elsewhere === []) {
                    $item->transitionTo(MoveItemStatus::Skipped, 'It doesn’t run on any server, so there is nothing to move.');

                    return true;
                }

                $item->transitionTo(MoveItemStatus::Done, 'Already runs on '.implode(', ', $elsewhere).'.');

                return true;
            }

            $deployment = $this->redeploy->handle($instance, null, $user, AuditActor::system());

            if ($deployment instanceof Refusal) {
                $item->transitionTo(MoveItemStatus::Failed, $deployment->message);

                return true;
            }

            $item->deployment_id = $deployment->id;
            $item->transitionTo(MoveItemStatus::Starting, "Starting on {$move->target->name}. The copy on {$move->source->name} keeps serving until then.");

            return true;
        }

        $deployment = $item->deployment_id === null ? null : Deployment::query()->find($item->deployment_id);

        return match ($deployment?->status) {
            DeploymentStatus::Active => $this->finish($move, $item, "Runs on {$this->where($instance, $move)}."),
            DeploymentStatus::Failed, DeploymentStatus::Cancelled => $this->failStateless($item, 'The deployment failed: '.($deployment->failure_message ?? $deployment->status->value)." It still runs on {$move->source->name}."),
            // Someone deployed it meanwhile: done once nothing runs on the source any more.
            DeploymentStatus::Superseded, null => $this->runsOn($instance, $move->source_server_id)
                ? $this->restartStateless($item)
                : $this->finish($move, $item, "Runs on {$this->where($instance, $move)}."),
            default => false,
        };
    }

    private function failStateless(ServerMoveItem $item, string $message): bool
    {
        $item->transitionTo(MoveItemStatus::Failed, $message);

        return true;
    }

    private function restartStateless(ServerMoveItem $item): bool
    {
        $item->transitionTo(MoveItemStatus::Failed, 'Another deployment replaced the move’s. Retry to move it.');

        return true;
    }

    private function stateful(ServerMove $move, ServerMoveItem $item, ?User $user): bool
    {
        $instance = $this->instance($item);

        if (! $instance instanceof ServiceInstance) {
            $held = MoveHolds::heldBy($item);
            $item->transitionTo(MoveItemStatus::Skipped, 'The service no longer exists.');
            Holds::changed(HoldKind::Move, $held);

            return true;
        }

        return match ($item->status) {
            // Only once its image is there ({@see self::prepared()}).
            MoveItemStatus::Pending, MoveItemStatus::Building => $this->backupOrStop($move, $item, $instance, $user),
            MoveItemStatus::BackingUp => $this->backingUp($move, $item, $instance),
            MoveItemStatus::Stopping => $this->stopping($move, $item, $instance, $user),
            MoveItemStatus::Exporting => $this->exporting($move, $item, $instance, $user),
            MoveItemStatus::Preparing => $this->preparing($move, $item, $instance, $user),
            MoveItemStatus::Importing => $this->importing($move, $item, $instance, $user),
            MoveItemStatus::Starting => $this->starting($move, $item, $user),
            MoveItemStatus::RollingBack => $this->rollingBack($move, $item),
            default => false,
        };
    }

    /**
     * Everything that can be done while the service still runs: built for the
     * target's platform when that differs, and its image loaded there.
     *
     * @param  bool  $next  it stops as soon as it is ready
     */
    private function prepared(ServerMove $move, ServerMoveItem $item, ?User $user, bool $next): bool
    {
        $instance = $this->instance($item);

        if (! $instance instanceof ServiceInstance) {
            $item->transitionTo(MoveItemStatus::Skipped, 'The service no longer exists.');

            return false;
        }

        if ($item->status === MoveItemStatus::Pending && $item->image === null && ! $item->image_loaded_at instanceof CarbonInterface) {
            $item->forceFill(['attempts' => $item->attempts + 1, 'started_at' => $item->started_at ?? now()]);

            if ($item->kind !== MoveItemKind::InPlace && ! $instance->volumes->contains(static fn (Volume $volume): bool => $volume->server_id === $move->source_server_id)) {
                $item->transitionTo(MoveItemStatus::Done, 'Its data is no longer on '.$move->source->name.'.');

                return false;
            }
        }

        $platform = $move->plan->platformTo;

        if ($platform !== null && $this->planner->needsRebuild($instance, $platform) && ! $this->rebuilt($move, $item, $instance, $platform, $user)) {
            return false;
        }

        return $this->reachable($move, $item) && $this->loaded($move, $item, $instance, $next);
    }

    /**
     * Whether the target has the image the service will run. Checked again
     * right before the stop, since a server cleans up images it doesn't run.
     */
    private function loaded(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, bool $next): bool
    {
        $image = $this->images->image($item, $instance);

        if ($image !== $item->image || ($image !== null && $next && $item->image_loaded_at?->lt(now()->subMinutes(self::IMAGE_FRESH_MINUTES)) === true)) {
            $item->forceFill(['image' => $image, 'image_task_id' => null, 'image_loaded_at' => null]);
        }

        if ($item->image_loaded_at instanceof CarbonInterface) {
            return true;
        }

        if ($image === null) {
            $item->forceFill(['image_loaded_at' => now()])->save();

            return true;
        }

        $target = $move->target;
        $task = $item->image_task_id === null ? null : DaemonTask::query()->find($item->image_task_id);

        if (! $task instanceof DaemonTask) {
            $platform = $move->plan->platformTo;
            $answer = $platform === null ? MoveImagePlatform::Fits : $this->images->platform($instance, $platform);

            if ($answer !== MoveImagePlatform::Fits && ($answer !== MoveImagePlatform::Unknown || ! $move->acceptsImages())) {
                $this->failBefore($item, "{$this->images->platformProblem($answer, $instance, $target)} It still runs on {$move->source->name}.");

                return false;
            }

            $item->forceFill(['image_task_id' => $this->images->load($instance, $image, $target)?->id, 'message' => "Loading its image on {$target->name}. It still runs on {$move->source->name}."])->save();

            return false;
        }

        if (! $task->status->isTerminal()) {
            return false;
        }

        $failure = $this->images->failure($task, $target);

        if ($failure !== null) {
            $this->failBefore($item, "{$failure} It still runs on {$move->source->name}.");

            return false;
        }

        $item->forceFill(['image_loaded_at' => now(), 'message' => "Its image is on {$target->name}."])->save();

        return true;
    }

    /**
     * Both servers in the private network, by their latest reports: the
     * target loads images through it, and services on both reach each other
     * there. A server that dropped out gets a few minutes to come back.
     */
    private function reachable(ServerMove $move, ServerMoveItem $item): bool
    {
        $away = array_find([$move->target, $move->source], static fn (Server $server): bool => ! MeshMembership::connected($server));

        if (! $away instanceof Server) {
            return true;
        }

        $waiting = "Waiting for {$away->name} to connect to the private network. It still runs on {$move->source->name}.";

        if ($item->message !== $waiting) {
            $item->forceFill(['message' => $waiting])->save();

            return false;
        }

        if ($item->updated_at?->lt(now()->subMinutes(self::NETWORK_WAIT_MINUTES)) === true) {
            $this->failBefore($item, "{$away->name} isn’t connected to the private network, so nothing was stopped. It still runs on {$move->source->name}. Check the private network on the page of {$away->name}, then try again.");
        }

        return false;
    }

    private function startPrebuild(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, string $platform, ?User $user): bool
    {
        $deployment = $this->prebuild->handle($instance, $platform, $user);

        if ($deployment instanceof Refusal) {
            $item->transitionTo(MoveItemStatus::Failed, "It couldn’t be built for {$platform}: {$deployment->message}");

            return true;
        }

        $item->prebuild_deployment_id = $deployment->id;

        if ($item->status === MoveItemStatus::Building) {
            $item->save();

            return true;
        }

        $item->transitionTo(MoveItemStatus::Building, "Building for {$platform} while it still runs on {$move->source->name}.");

        return true;
    }

    private function rebuilt(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, string $platform, ?User $user): bool
    {
        $deployment = $item->prebuild_deployment_id === null ? null : Deployment::query()->find($item->prebuild_deployment_id);

        // None yet, or a newer deployment replaced the build before it finished: build again.
        if (! $deployment instanceof Deployment || ($deployment->status === DeploymentStatus::Superseded && $deployment->image === null)) {
            $this->startPrebuild($move, $item, $instance, $platform, $user);

            return false;
        }

        if (in_array($deployment->status, [DeploymentStatus::Failed, DeploymentStatus::Cancelled], true)) {
            $this->failBefore($item, "The build for {$platform} failed: ".($deployment->failure_message ?? $deployment->status->value)." It still runs on {$move->source->name}.");
        }

        return $deployment->status === DeploymentStatus::Superseded;
    }

    private function backupOrStop(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        if ($move->backupFirst()) {
            $runs = array_map(static fn (BackupRun $run): MoveTransferData => new MoveTransferData(volume: $run->volume?->public_id, backup: $run->public_id), $this->safety->handle($instance, BackupReason::PreMove, $user, AuditActor::system())->runs);

            if ($runs !== []) {
                $item->forceFill(['transfers' => $runs]);
                $item->transitionTo(MoveItemStatus::BackingUp, 'Backing up before it stops.');

                return true;
            }
        }

        return $this->stop($move, $item);
    }

    private function backingUp(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): bool
    {
        $ids = $this->ids($item, 'backup');
        $runs = BackupRun::query()->whereIn('public_id', $ids)->get();

        $failed = $runs->first(static fn (BackupRun $run): bool => $run->status === BackupRunStatus::Failed);

        if ($failed instanceof BackupRun) {
            return $this->failBefore($item, 'The backup before the move failed. Nothing was changed. '.($failed->error ?? 'Unknown error'));
        }

        if ($runs->count() < count($ids) || ! $runs->every(static fn (BackupRun $run): bool => $run->status === BackupRunStatus::Succeeded)) {
            return false;
        }

        // The backup may have taken long.
        if (! $this->loaded($move, $item, $instance, true)) {
            return $item->wasChanged();
        }

        return $this->stop($move, $item);
    }

    private function stop(ServerMove $move, ServerMoveItem $item): bool
    {
        if (! $this->reachable($move, $item)) {
            return $item->wasChanged();
        }

        foreach ($item->places->items() as $place) {
            $refusal = VolumePlaces::unusable($move->target, $place->to);

            if ($refusal !== null) {
                return $this->failBefore($item, "{$refusal} It still runs on {$move->source->name}. Retry once the storage is back.");
            }
        }

        $names = $this->heldNames($item);
        $item->transitionTo(MoveItemStatus::Stopping, $names === '' ? 'Stopping it.' : "Stopping {$names}.");
        Holds::changed(HoldKind::Move, MoveHolds::heldBy($item));

        return true;
    }

    private function stopping(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        $held = MoveHolds::heldBy($item);
        $wait = config()->integer('launchroom.backups.restore_hold_wait_seconds');

        if (! Holds::released($held) && $item->stopped_at?->gt(now()->subSeconds($wait)) === true) {
            return false;
        }

        $source = $move->source;

        if ($item->kind === MoveItemKind::Files && MoveStreams::between($source, $move->target)) {
            return $this->stopForStream($move, $item, $instance, $held, $user);
        }

        // Too large for a dump, so only its files can move.
        if ($item->kind === MoveItemKind::Files && MovePlanner::kindOf($instance, $source) === MoveItemKind::Dump) {
            return $this->failBefore($item, "Its files can only be copied while both servers run a current launchroom version. It still runs on {$source->name}.");
        }

        $entries = [];

        if ($item->kind === MoveItemKind::Dump) {
            $placement = DatabaseWorkloads::servingPlacement($instance);

            if (! $placement instanceof Placement || $placement->server_id !== $source->id) {
                return $this->failBefore($item, "{$instance->service->name} isn’t running on {$source->name}, so it can’t be copied. Start it and retry.");
            }

            $target = ImportTarget::for($instance);
            $transfer = $this->outgoing($instance, null, TransferPurpose::DatabaseExport, $target->exportFileName());
            $task = $this->tasks->exportDatabase($source, $instance->team_id, $target->engine(), $placement->workload_id, null, null, $transfer);
            $entries[] = new MoveTransferData(export: $this->runs->export($instance, DataSubject::Database, null, ExportSource::Live, null, $transfer, $task->id, $user)->public_id);
        } else {
            foreach ($instance->volumes as $volume) {
                if ($volume->server_id !== $source->id) {
                    continue;
                }

                $transfer = $this->outgoing($instance, $volume, TransferPurpose::VolumeExport, $instance->service->slug.'-'.substr($volume->public_id, 4, 8).'.tar.gz');
                // The service is held: nothing writes while it is read.
                $task = $this->tasks->exportVolume($source, $instance->team_id, $volume->public_id, 'live', null, null, $transfer);
                $entries[] = new MoveTransferData(volume: $volume->public_id, export: $this->runs->export($instance, DataSubject::Volume, $volume, ExportSource::Live, null, $transfer, $task->id, $user)->public_id);
            }
        }

        $item->forceFill(['transfers' => $entries]);
        $item->transitionTo(MoveItemStatus::Exporting, "Copying it off {$source->name}.");

        return true;
    }

    /**
     * Nothing may write to the data any more before it is read, so this
     * waits for every service that uses it, however long the servers take.
     *
     * @param  list<int>  $held
     */
    private function stopForStream(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, array $held, ?User $user): bool
    {
        if (! Holds::released($held)) {
            $limit = config()->integer('launchroom.transfers.hold_timeout_seconds');

            return $item->stopped_at?->lt(now()->subSeconds($limit)) === true
                && $this->failBefore($item, 'It didn’t stop within '.intdiv($limit, 60)." minutes, so it wasn’t copied. It still runs on {$move->source->name}.");
        }

        $item->stream = true;

        return $this->cutover($move, $item, $instance, $user);
    }

    private function exporting(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        $runs = DataExportRun::query()->whereIn('public_id', $this->ids($item, 'export'))->with('transfer')->get();

        $failed = $runs->first(static fn (DataExportRun $run): bool => in_array($run->status, [ExportRunStatus::Failed, ExportRunStatus::Expired], true));

        if ($failed instanceof DataExportRun) {
            return $this->failBefore($item, 'Copying it failed: '.($failed->error ?? 'the export ended early').' It still runs on '.$move->source->name.'.');
        }

        if ($runs->count() < count($this->ids($item, 'export')) || ! $runs->every(static fn (DataExportRun $run): bool => $run->status === ExportRunStatus::Ready)) {
            return false;
        }

        $bytes = 0;

        foreach ($runs as $run) {
            $bytes += $run->transfer->size_bytes ?? 0;
            // Kept until the import read it (and swept soon after the move).
            DataTransfer::query()->whereKey($run->transfer_id)->update(['expires_at' => now()->addDay()]);
        }

        $item->copied_bytes = $bytes;

        return $this->cutover($move, $item, $instance, $user);
    }

    /**
     * From here the service belongs to the target: its placements on the
     * source go (it is held or stopped already), its volume rows point at
     * the target, on the storage picked for them (D170). The source's Docker
     * volume stays untouched, which is what a rollback starts from.
     */
    private function cutover(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        Placement::query()->where('service_instance_id', $instance->id)->where('server_id', $move->source_server_id)->delete();
        $this->placeOnTarget($move, $item, $instance);
        $item->cutover_at = now();

        if ($item->kind === MoveItemKind::Dump) {
            $deployment = $this->redeploy->handle($instance->refresh(), null, $user, AuditActor::system());

            if ($deployment instanceof Refusal) {
                $item->transitionTo(MoveItemStatus::Preparing);
                $this->rollback($move, $item, "It couldn’t start on {$move->target->name}: {$deployment->message}", $user);

                return true;
            }

            $item->deployment_id = $deployment->id;
            $this->keepImage($item, $instance, $deployment);
            $item->transitionTo(MoveItemStatus::Preparing, "Starting an empty {$this->engineLabel($instance)} on {$move->target->name}.");
            event(new NodeStateInvalidated([$move->source_server_id]));

            return true;
        }

        $item->transitionTo(MoveItemStatus::Preparing, "Creating its volumes on {$move->target->name}.");
        event(new NodeStateInvalidated([$move->source_server_id]));
        $this->render->handle($move->target);
        $version = Server::query()->whereKey($move->target_server_id)->value('desired_version');
        $item->target_version = is_numeric($version) ? (int) $version : null;
        $item->save();

        return true;
    }

    private function placeOnTarget(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): void
    {
        $planned = [];
        $places = [];

        foreach ($item->places->items() as $place) {
            $planned[$place->volume] = $place;
        }

        foreach ($instance->volumes as $volume) {
            if ($volume->server_id !== $move->source_server_id) {
                continue;
            }

            $plan = $planned[$volume->public_id] ?? null;
            $places[] = new MovePlaceData($volume->public_id, $plan->to ?? StoragePlaceData::OWN, $plan?->bytes, $volume->storage_id, $volume->dockerName());
            VolumePlaces::point($volume, $move->target_server_id, VolumePlaces::storage($move->team_id, $plan?->to)?->id);
        }

        $item->forceFill(['places' => $places]);
    }

    /** Whether the target may have written something of a stream. */
    private function written(ServerMoveItem $item): bool
    {
        return $item->stream && DataImportRun::query()->whereIn('public_id', $this->ids($item, 'import'))->whereNotNull('daemon_task_id')->exists();
    }

    /** The other way round: every volume where it was, and what the target got of it goes ($written: also under the same name). */
    private function placeOnSource(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, bool $written): void
    {
        foreach ($instance->volumes as $volume) {
            if ($volume->server_id !== $move->target_server_id) {
                continue;
            }

            $from = array_find($item->places->items(), static fn (MovePlaceData $place): bool => $place->volume === $volume->public_id);
            $name = $volume->dockerName();
            $storage = $volume->storage_id;

            if (! $from instanceof MovePlaceData || $from->fromName === null) {
                $volume->forceFill(['server_id' => $move->source_server_id])->save();

                continue;
            }

            VolumePlaces::back($volume, $move->source_server_id, $from->fromStorage, $from->fromName);

            if ($written || $name !== $from->fromName) {
                VolumePlaces::discard($volume, $move->target_server_id, $name, $storage);
            }
        }
    }

    /** What stays behind on an extra disk of the source is an old copy people can delete. */
    private function rememberCopies(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance): void
    {
        foreach ($item->places->items() as $place) {
            $volume = $place->fromStorage === null || $place->fromName === null ? null : $instance->volumes->firstWhere('public_id', $place->volume);

            if ($volume instanceof Volume && $volume->server_id === $move->target_server_id) {
                VolumePlaces::remember($volume, $move->source_server_id, (string) $place->fromName, $place->fromStorage, VolumeCopyReason::Moved, $place->bytes);
            }
        }
    }

    private function preparing(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        if ($item->kind === MoveItemKind::Dump) {
            $deployment = $item->deployment_id === null ? null : Deployment::query()->find($item->deployment_id);

            return match ($deployment?->status) {
                DeploymentStatus::Active => $this->startImports($move, $item, $instance, $user),
                DeploymentStatus::Failed, DeploymentStatus::Cancelled, DeploymentStatus::Superseded, null => $this->rollback($move, $item, "It couldn’t start on {$move->target->name}: ".($deployment->failure_message ?? 'the deployment ended').'.', $user),
                default => false,
            };
        }

        $target = Server::query()->find($move->target_server_id);
        $observed = $target instanceof Server ? $target->observed_version : 0;

        if ($item->target_version !== null && $observed >= $item->target_version) {
            return $this->startImports($move, $item, $instance, $user);
        }

        if ($item->cutover_at?->lt(now()->subMinutes(10)) === true) {
            return $this->rollback($move, $item, "{$move->target->name} didn’t pick up its new volumes within 10 minutes. Is it online?", $user);
        }

        return false;
    }

    private function startImports(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        if ($item->stream) {
            if (! $this->streams->start($move, $item, $instance)) {
                return false;
            }

            $item->transitionTo(MoveItemStatus::Importing, "Copying it to {$move->target->name}.");

            return true;
        }

        $entries = [];

        foreach ($item->transfers->items() as $entry) {
            $export = $entry->export === null ? null : DataExportRun::query()->where('public_id', $entry->export)->first();

            if (! $export instanceof DataExportRun || ! $export->transfer instanceof DataTransfer) {
                return $this->rollback($move, $item, 'The copy of its data is gone. Retry to copy it again.', $user);
            }

            $volume = $export->volume_id === null ? null : Volume::query()->find($export->volume_id);
            // Retries import again over a partial copy.
            $run = $this->runs->import($instance, $export->subject, $volume, $export->transfer, "Moved from {$move->source->name}", $move->target_server_id, replace: true, stopDependents: true, user: $user);
            $entries[] = new MoveTransferData(volume: $entry->volume, backup: $entry->backup, export: $entry->export, import: $run->public_id);
        }

        $item->forceFill(['transfers' => $entries]);
        $item->transitionTo(MoveItemStatus::Importing, "Loading it on {$move->target->name}.");

        return true;
    }

    private function importing(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        if ($item->stream) {
            $step = $this->streams->advance($move, $item, $instance);

            if ($step->failure !== null) {
                return $this->rollback($move, $item, $step->failure, $user);
            }

            return $step->done ? $this->startOnTarget($move, $item, $instance, $user) : $step->changed;
        }

        $ids = $this->ids($item, 'import');
        $runs = DataImportRun::query()->whereIn('public_id', $ids)->get();

        $failed = $runs->first(static fn (DataImportRun $run): bool => in_array($run->status, [ImportRunStatus::Failed, ImportRunStatus::Cancelled], true));

        if ($failed instanceof DataImportRun) {
            return $this->rollback($move, $item, 'Loading it on '.$move->target->name.' failed: '.($failed->error ?? 'the import ended early'), $user);
        }

        if ($runs->count() < count($ids) || ! $runs->every(static fn (DataImportRun $run): bool => $run->status === ImportRunStatus::Succeeded)) {
            return false;
        }

        if ($item->kind === MoveItemKind::Dump) {
            return $this->finish($move, $item, "Runs on {$move->target->name} with its data.");
        }

        return $this->startOnTarget($move, $item, $instance, $user);
    }

    private function startOnTarget(ServerMove $move, ServerMoveItem $item, ServiceInstance $instance, ?User $user): bool
    {
        // A Bucket service whose files live at a provider runs nothing
        // (D150): only the volume it left behind moves, nothing starts.
        if ($instance->storage_provider !== null) {
            return $this->finish($move, $item, "Its files are stored at {$instance->storage_provider->label()}. The volume it left on {$move->source->name} is on {$move->target->name} now.");
        }

        $deployment = $this->redeploy->handle($instance, null, $user, AuditActor::system());

        if ($deployment instanceof Refusal) {
            return $this->rollback($move, $item, "It couldn’t start on {$move->target->name}: {$deployment->message}", $user);
        }

        $item->deployment_id = $deployment->id;
        $this->keepImage($item, $instance, $deployment);
        $item->transitionTo(MoveItemStatus::Starting, "Starting on {$move->target->name}.");

        return true;
    }

    /** A tag may point at a newer version by now: a move runs what was loaded, the version it ran before. */
    private function keepImage(ServerMoveItem $item, ServiceInstance $instance, Deployment $deployment): void
    {
        if ($deployment->image === null && $item->image !== null && $instance->service->kind === ServiceKind::Image) {
            $deployment->forceFill(['image' => $item->image])->save();
        }
    }

    private function starting(ServerMove $move, ServerMoveItem $item, ?User $user): bool
    {
        $deployment = $item->deployment_id === null ? null : Deployment::query()->find($item->deployment_id);

        return match ($deployment?->status) {
            DeploymentStatus::Active => $this->finish($move, $item, trim("Runs on {$move->target->name} with its data. {$this->detailsMissing($item)}")),
            DeploymentStatus::Failed, DeploymentStatus::Cancelled, DeploymentStatus::Superseded, null => $this->rollback($move, $item, "It couldn’t start on {$move->target->name}: ".($deployment->failure_message ?? 'the deployment ended').'.', $user),
            default => false,
        };
    }

    /** A Bucket whose content types and metadata didn't come along; other services rarely keep any. */
    private function detailsMissing(ServerMoveItem $item): ?string
    {
        $instance = $this->instance($item);

        if (! $instance instanceof ServiceInstance || ! FileDetailsWords::matters($instance)) {
            return null;
        }

        // One export and one import a volume.
        foreach (DataExportRun::query()->whereIn('public_id', $this->ids($item, 'export'))->get() as $export) {
            $words = FileDetailsWords::copied($instance, $export, null);

            if ($words !== null) {
                return $words;
            }
        }

        foreach (DataImportRun::query()->whereIn('public_id', $this->ids($item, 'import'))->get() as $import) {
            $words = FileDetailsWords::copied($instance, null, $import);

            if ($words !== null) {
                return $words;
            }
        }

        return null;
    }

    /**
     * Puts a service that is past its cutover back on the source: its
     * volumes return there (the source's copy was never touched), whatever
     * was started on the target goes, and it is redeployed there. $failure
     * null = a cancel.
     */
    private function rollback(ServerMove $move, ServerMoveItem $item, ?string $failure, ?User $user): bool
    {
        $instance = $this->instance($item);
        $written = $this->written($item);

        if ($item->stream) {
            $this->streams->end($item, 'The move put the service back.');
        }

        foreach (DataImportRun::query()->whereIn('public_id', $this->ids($item, 'import'))->whereIn('status', ImportRunStatus::waiting())->get() as $run) {
            $run->transitionTo(ImportRunStatus::Cancelled, 'The move put the service back.');
        }

        if ($failure !== null) {
            $item->failed_step = $item->status->value;
        }

        if (! $instance instanceof ServiceInstance) {
            $item->transitionTo(MoveItemStatus::RollingBack, $failure);
            $item->transitionTo(MoveItemStatus::Skipped, 'The service no longer exists.');

            return true;
        }

        Placement::query()->where('service_instance_id', $instance->id)->where('server_id', $move->target_server_id)->delete();
        $this->placeOnSource($move, $item, $instance, $written);
        $item->transitionTo(MoveItemStatus::RollingBack, $failure ?? "Putting it back on {$move->source->name}.");
        event(new NodeStateInvalidated([$move->target_server_id]));

        // Nothing of it ran before the move (D150): its volume is back, done.
        if ($instance->storage_provider !== null) {
            $held = MoveHolds::heldBy($item);
            $item->transitionTo($failure !== null ? MoveItemStatus::Failed : MoveItemStatus::RolledBack, $failure !== null ? "{$failure} Its volume is back on {$move->source->name}." : "Its volume is back on {$move->source->name}.");
            Holds::changed(HoldKind::Move, $held);

            return true;
        }

        $deployment = $this->redeploy->handle($instance->refresh(), null, $user, AuditActor::system());

        if ($deployment instanceof Refusal) {
            $held = MoveHolds::heldBy($item);
            $item->transitionTo(MoveItemStatus::Failed, ($failure ?? 'Cancelled.')." It couldn’t be started on {$move->source->name} again ({$deployment->message}). Deploy it from its page.");
            Holds::changed(HoldKind::Move, $held);

            return true;
        }

        $item->deployment_id = $deployment->id;
        $item->save();

        return true;
    }

    private function rollingBack(ServerMove $move, ServerMoveItem $item): bool
    {
        $deployment = $item->deployment_id === null ? null : Deployment::query()->find($item->deployment_id);
        $status = $deployment?->status;

        if ($status !== null && ! $status->isFinished()) {
            return false;
        }

        $held = MoveHolds::heldBy($item);
        $back = $status === DeploymentStatus::Active;
        $reason = $item->message ?? 'It failed.';

        if ($item->failed_step !== null) {
            $item->transitionTo(MoveItemStatus::Failed, $back ? "{$reason} It runs on {$move->source->name} again." : "{$reason} Starting it on {$move->source->name} again failed too: deploy it from its page.");
        } else {
            $item->transitionTo(MoveItemStatus::RolledBack, $back ? "Back on {$move->source->name}." : "Its data is back on {$move->source->name}, but it didn’t start there: deploy it from its page.");
        }

        Holds::changed(HoldKind::Move, $held);

        return true;
    }

    private function finish(ServerMove $move, ServerMoveItem $item, string $message): bool
    {
        $held = MoveHolds::heldBy($item);
        $item->transitionTo(MoveItemStatus::Done, $message);
        Holds::changed(HoldKind::Move, $held, [$move->target_server_id]);

        if ($item->stream) {
            $this->streams->end($item, 'The move is done.');
        }

        // The copies through the dashboard are no longer needed.
        $transfers = DataExportRun::query()->whereIn('public_id', $this->ids($item, 'export'))->pluck('transfer_id')->filter()->all();

        if ($transfers !== []) {
            DataTransfer::query()->whereKey($transfers)->update(['expires_at' => now()->addMinutes(10)]);
        }

        $instance = $this->instance($item);

        if ($instance instanceof ServiceInstance) {
            $this->rememberCopies($move, $item, $instance);
            // Rows of containers launchroomd already removed on the source would block its retirement.
            Placement::query()->leftover()->where('service_instance_id', $instance->id)->where('server_id', $move->source_server_id)->delete();
        }

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServerMoveItemFinished,
            actor: AuditActor::system(),
            teamId: $move->team_id,
            subjectType: 'service',
            subjectId: $instance?->service->public_id ?? $item->public_id,
            meta: array_filter([
                'move' => $move->public_id,
                'item' => $item->public_id,
                'kind' => $item->kind->value,
                'target' => $move->target->public_id,
                'copiedBytes' => $item->copied_bytes,
                'downtimeSeconds' => $item->stopped_at === null ? null : (int) $item->stopped_at->diffInSeconds(now()),
                'attempts' => $item->attempts,
            ], static fn (mixed $value): bool => $value !== null),
        ));

        return true;
    }

    /**
     * A failure before the cutover: nothing changed on the source; the held
     * services start again.
     */
    private function failBefore(ServerMoveItem $item, string $message): bool
    {
        $held = MoveHolds::heldBy($item);
        $item->transitionTo(MoveItemStatus::Failed, $message);
        Holds::changed(HoldKind::Move, $held);

        return true;
    }

    private function outgoing(ServiceInstance $instance, ?Volume $volume, TransferPurpose $purpose, string $fileName): DataTransfer
    {
        return $this->runs->outgoing($instance, $volume, $purpose, $fileName, null, now()->addSeconds(config()->integer('launchroom.transfers.task_timeout_seconds'))->addHour());
    }

    /**
     * @param  'backup'|'export'|'import'  $key
     * @return list<string>
     */
    private function ids(ServerMoveItem $item, string $key): array
    {
        return array_values(array_filter(array_map(static fn (MoveTransferData $entry): ?string => match ($key) {
            'backup' => $entry->backup,
            'export' => $entry->export,
            default => $entry->import,
        }, $item->transfers->items()), is_string(...)));
    }

    private function instance(ServerMoveItem $item): ?ServiceInstance
    {
        return ServiceInstance::query()
            ->whereKey($item->service_instance_id)
            ->where('team_id', $item->team_id)
            ->whereNull('removed_at')
            ->with(['service', 'volumes', 'environment.project'])
            ->first();
    }

    private function runsOn(ServiceInstance $instance, int $serverId): bool
    {
        return Placement::query()
            ->present()
            ->where('service_instance_id', $instance->id)
            ->where('server_id', $serverId)
            ->where('role', WorkloadRole::Serving->value)
            ->exists();
    }

    private function where(ServiceInstance $instance, ServerMove $move): string
    {
        $names = $this->servers($instance);

        return $names === [] ? $move->target->name : implode(', ', $names);
    }

    /**
     * Names of the servers it serves from (leftover rows don't count).
     *
     * @return list<string>
     */
    private function servers(ServiceInstance $instance): array
    {
        /** @var list<string> $names */
        $names = Placement::query()
            ->present()
            ->where('service_instance_id', $instance->id)
            ->where('role', WorkloadRole::Serving->value)
            ->with('server')
            ->get()
            ->map(static fn (Placement $placement): string => $placement->server->name)
            ->unique()
            ->values()
            ->all();

        return $names;
    }

    private function engineLabel(ServiceInstance $instance): string
    {
        return DatabaseWorkloads::source($instance)?->engine->label() ?? $instance->service->name;
    }

    private function heldNames(ServerMoveItem $item): string
    {
        $ids = MoveHolds::heldBy($item);

        if ($ids === []) {
            return '';
        }

        $names = ServiceInstance::query()->whereKey($ids)->with('service')->get()->map(static fn (ServiceInstance $i): string => $i->service->name)->unique()->values()->all();

        return implode(', ', $names);
    }
}
