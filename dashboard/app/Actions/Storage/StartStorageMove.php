<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Storage\StartStorageMoveInput;
use App\Data\Storage\StoragePlaceData;
use App\Data\Storage\StoragePlanItemData;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageMoveVolume;
use App\Models\User;
use App\Models\Volume;
use App\Services\Storage\StorageMovePlan;
use App\Services\Storage\StorageMoveTime;
use App\Services\Storage\StoragePlanner;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * "Move to another storage" (D170, docs/14 §19): checks everything again
 * under the lock, then records the move. AdvanceStorageMoves does the rest;
 * the service keeps running until its data is copied once.
 */
final readonly class StartStorageMove
{
    public function __construct(
        private StorageMovePlan $plan,
        private StoragePlanner $planner,
        private StorageMoveTime $time,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, StartStorageMoveInput $input, User $user, AuditActor $actor): StorageMove
    {
        return DB::transaction(function () use ($instance, $input, $user, $actor): StorageMove {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment', 'volumes.storage'])->lockForUpdate()->firstOrFail();
            Refusal::orThrow($this->plan->busy($instance));
            $server = $this->plan->server($instance) ?? throw DomainRuleViolation::conflict('This service has no server.');
            // Two moves to one disk plan its space after each other.
            $server = Server::query()->whereKey($server->id)->lock(Server::ROW_LOCK)->firstOrFail();

            if (! $server->supportsDaemonFeature(DaemonFeature::Storage)) {
                throw DomainRuleViolation::conflict("{$server->name} can’t use storage right now.");
            }

            $volumes = array_values($instance->volumes->filter(static fn (Volume $volume): bool => $volume->server_id === $server->id && ($input->volumes === null || in_array($volume->public_id, $input->volumes, true)))->all());
            $volumes = array_values(array_filter($volumes, static fn (Volume $volume): bool => ($volume->storage->public_id ?? StoragePlaceData::OWN) !== $input->storage));

            if ($volumes === []) {
                throw DomainRuleViolation::on('storage', 'The data is already there.');
            }

            $plan = $this->planner->plan($this->plan->request($instance, $server, $volumes, $input->storage));
            $refused = $plan->refused();

            if ($refused instanceof StoragePlanItemData) {
                throw DomainRuleViolation::on('storage', (string) $refused->refusalText);
            }

            if ($plan->needsConfirmation && ! $input->confirmed) {
                throw DomainRuleViolation::on('confirmed', 'Confirm that you want to move the data anyway.');
            }

            $target = $input->storage === StoragePlaceData::OWN ? null : Storage::query()->declaredOn($server)->where('public_id', $input->storage)->firstOrFail();
            $move = StorageMove::query()->create([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'server_id' => $server->id,
                'to_storage_id' => $target?->id,
                'started_by' => $user->id,
            ]);
            $move->forceFill(['step_since' => now()])->save();
            $bytes = [];

            foreach ($plan->items as $item) {
                $bytes[$item->key] = $item->bytes;
            }

            // The time the dialog showed for a service that writes little: a
            // longer one is asked about before it stops.
            $move->forceFill(['accepted_downtime_seconds' => StorageMoveTime::expected($this->time->copySeconds($server, array_sum($bytes)))])->save();

            foreach ($volumes as $volume) {
                StorageMoveVolume::query()->create([
                    'storage_move_id' => $move->id,
                    'volume_id' => $volume->id,
                    'from_storage_id' => $volume->storage_id,
                    'from_name' => $volume->dockerName(),
                    'to_name' => Volume::freshDockerName(),
                    'source_bytes' => $bytes[$volume->public_id] ?? null,
                ]);
            }

            $this->audit->handle(new AuditEntryData(AuditAction::ServiceDataMoveStarted, $actor, $instance->team_id, 'service', $instance->service->public_id, [
                'move' => $move->public_id,
                'environment' => $instance->environment->public_id,
                'to' => $target->public_id ?? StoragePlaceData::OWN,
                'bytes' => array_sum(array_filter($bytes)),
            ]));
            dispatch(new AdvanceStorageMovesJob);

            return $move;
        });
    }
}
