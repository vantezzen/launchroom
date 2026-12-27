<?php

declare(strict_types=1);

namespace App\Actions\Moves;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Moves\HandoverPlanData;
use App\Data\Moves\ServerMoveOptionsData;
use App\Data\Moves\StartedMovePlanData;
use App\Enums\AuditAction;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\ServerMoveScope;
use App\Events\Broadcasts\StorageUpdated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\User;
use App\Models\Volume;
use App\Services\Moves\HandoverPlanner;
use App\Services\Moves\HandoverServices;
use App\Support\ServerPlatform;
use Illuminate\Support\Facades\DB;

/**
 * Records a move that copies nothing (D170, docs/14 §13.8): a disk with
 * every service on it, or one service on storage both servers see. Checked
 * again under the locks; AdvanceServerMoves takes the steps.
 */
final readonly class OpenHandover
{
    public function __construct(
        private HandoverPlanner $planner,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  Storage|ServiceInstance  $what  the disk, or the one service
     * @param  bool  $sourceOff  $user said that the server that has the data is off, or the disk detached from it
     * @param  ServerMove|null  $parent  the server move that brings the disk along
     */
    public function handle(Storage|ServiceInstance $what, Server $target, bool $backupFirst, bool $sourceOff, ?User $user, AuditActor $actor, ?ServerMove $parent = null): ServerMove
    {
        return DB::transaction(function () use ($what, $target, $backupFirst, $sourceOff, $user, $actor, $parent): ServerMove {
            $from = $what instanceof Storage ? $what->owner_server_id : $what->volumes()->whereNotNull('storage_id')->whereNotNull('server_id')->orderBy('id')->value('server_id');
            // Both locked in id order, as every server move does.
            $servers = Server::query()->whereKey(array_filter([$from, $target->id]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = is_numeric($from) ? $servers->get((int) $from) : null;
            $target = $servers->get($target->id);

            if (! $source instanceof Server || ! $target instanceof Server) {
                throw DomainRuleViolation::on('target', 'This data isn’t on a server any more. Reload the page.');
            }

            [$storage, $plan] = $this->plan($what, $target, $parent);

            if ($plan->blockers !== []) {
                throw DomainRuleViolation::on('target', $plan->blockers[0]);
            }

            if ($plan->asksOff && (! $sourceOff || ! $user instanceof User)) {
                throw DomainRuleViolation::on('sourceOff', "{$source->name} doesn’t answer. Confirm that it is turned off first.");
            }

            $scope = $what instanceof Storage ? ServerMoveScope::Storage : ServerMoveScope::Service;
            $services = $what instanceof Storage ? HandoverServices::onDisk($what, $source->id) : HandoverServices::together($what, $source->id);
            [$platformFrom, $platformTo] = [ServerPlatform::of($source), ServerPlatform::of($target)];
            $change = $platformFrom !== null && $platformTo !== null && $platformFrom !== $platformTo;
            $move = ServerMove::query()->create([
                'team_id' => $source->team_id,
                'source_server_id' => $source->id,
                'target_server_id' => $target->id,
                'scope' => $scope,
                'parent_id' => $parent?->id,
                'storage_id' => $storage?->id,
                'options' => new ServerMoveOptionsData(backupFirst: $backupFirst && $plan->canBackUpFirst, acceptImages: true),
                'plan' => new StartedMovePlanData($change ? $platformFrom : null, $change ? $platformTo : null),
                'created_by' => $user?->id,
            ]);

            foreach ($services as $position => $instance) {
                ServerMoveItem::query()->create([
                    'team_id' => $move->team_id,
                    'server_move_id' => $move->id,
                    'service_instance_id' => $instance->id,
                    'kind' => MoveItemKind::InPlace,
                    'position' => $position,
                ]);
            }

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServerMoveStarted,
                actor: $actor,
                teamId: $move->team_id,
                subjectType: $what instanceof Storage ? 'storage' : 'service',
                subjectId: $what instanceof Storage ? $what->public_id : $what->service()->firstOrFail()->public_id,
                meta: ['move' => $move->public_id, 'scope' => $scope->value, 'source' => $source->public_id, 'target' => $target->public_id, 'services' => count($services), 'backupFirst' => $move->backupFirst()],
            ));

            // Only when it was asked for: a source that is online says itself what it still uses.
            if ($plan->asksOff) {
                $this->confirmed($move, $source, $user, $actor);
            }

            if ($storage instanceof Storage) {
                StorageUpdated::about($storage);
            }

            return $move;
        });
    }

    /**
     * @return array{Storage|null, HandoverPlanData}
     */
    private function plan(Storage|ServiceInstance $what, Server $target, ?ServerMove $parent): array
    {
        if ($what instanceof Storage) {
            $storage = Storage::query()->whereKey($what->id)->with('owner')->lockForUpdate()->firstOrFail();

            return [$storage, $this->planner->disk($storage, $target, $parent)];
        }

        $instance = ServiceInstance::query()->whereKey($what->id)->with(['service', 'volumes.storage', 'volumes.server'])->lockForUpdate()->firstOrFail();

        return [$instance->volumes->first(static fn (Volume $volume): bool => $volume->storage?->isShared() === true)?->storage, $this->planner->service($instance, $target)];
    }

    private function confirmed(ServerMove $move, Server $source, User $user, AuditActor $actor): void
    {
        $move->forceFill(['takeover_confirmed_at' => now(), 'takeover_confirmed_by' => $user->id])->save();
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::StorageTakeoverConfirmed,
            actor: $actor,
            teamId: $move->team_id,
            subjectType: 'server',
            subjectId: $source->public_id,
            meta: ['move' => $move->public_id, 'server' => $source->public_id, 'confirmedAt' => now()->toIso8601String()],
        ));
    }
}
