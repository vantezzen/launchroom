<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Storage\CancelStorageMove;
use App\Actions\Storage\ConfirmStorageMoveDowntime;
use App\Actions\Storage\DeleteStorageCopy;
use App\Actions\Storage\GoBackStorageMove;
use App\Actions\Storage\StartStorageMove;
use App\Data\Audit\AuditActor;
use App\Data\Canvas\NodeStatusData;
use App\Data\Storage\StartStorageMoveInput;
use App\Enums\AuditAction;
use App\Enums\NodeStatusReason;
use App\Enums\ServiceKind;
use App\Enums\StatusTone;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\TeamRole;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\Alerts\Alert;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\User;
use App\Models\Volume;
use App\Queries\ServiceStatusIndex;
use App\Queries\Storage\StorageMoves;
use App\Services\Storage\StorageMoveTime;
use App\Support\Canvas\NodeStatus;
use App\Support\Canvas\ServiceProblems;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Moving a service's data to another storage (D170, contract §5.3): every
| step with every way it can break, with faked task results.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    [$this->server, $keypair] = Storages::server($this->team);
    [, , , $this->instance] = VolumeServices::runningApp($this->team, $this->server, $keypair);
    Storages::enable($this->server);
    $this->volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $this->storage = Storages::ready($this->server, 'fast-disk');
    $this->user = User::factory()->create();
    $this->before = $this->volume->dockerName();
    Queue::fake([AdvanceStorageMovesJob::class]);
    $this->move = resolve(StartStorageMove::class)->handle($this->instance, new StartStorageMoveInput($this->storage->public_id), $this->user, AuditActor::system());
});

/** Brings the move to a step the way it gets there. */
function storageMoveAt(StorageMove $move, StorageMoveStatus $status): void
{
    Storages::tick();

    if ($status === StorageMoveStatus::Copying) {
        return;
    }

    Storages::copied($move);
    Storages::tick();

    if ($status === StorageMoveStatus::Stopping) {
        return;
    }

    storageMoveStopped($move);
    Storages::tick();

    if ($status === StorageMoveStatus::Finishing) {
        return;
    }

    Storages::copied($move);
    Storages::tick();

    if ($status === StorageMoveStatus::Switching) {
        return;
    }

    test()->travel(11)->minutes();
    Storages::tick();
}

function storageMoveStopped(StorageMove $move): void
{
    Placement::query()->where('service_instance_id', $move->service_instance_id)->update(['phase' => 'exited', 'phase_changed_at' => now(), 'updated_at' => now()]);
}

function storageMoveRunsAgain(StorageMove $move): void
{
    test()->travel(5)->seconds();
    Placement::query()->where('service_instance_id', $move->service_instance_id)->update(['phase' => 'healthy', 'phase_changed_at' => now(), 'updated_at' => now()]);
}

function dataOnOldPlace(): void
{
    $volume = test()->volume->refresh();
    expect($volume->dockerName())->toBe(test()->before)->and($volume->storage_id)->toBeNull();
}

function runningVolumeCopies(StorageMove $move): int
{
    return DaemonTask::query()->where('type', 'volume_copy')->open()->count();
}

it('moves the data and leaves an old copy', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Copying)->and(runningVolumeCopies($this->move))->toBe(1);
    // The service runs while it is copied.
    expect(Projects::nodeState($this->server)['workloads'])->not->toBe([]);

    Storages::copied($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Stopping);
    $held = Projects::nodeState($this->server);
    expect($held['workloads'])->toBe([])
        // Its data stays declared, so nothing takes it for unused.
        ->and(array_column($held['volumes'], 'id'))->toContain($this->volume->public_id);

    storageMoveStopped($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Finishing);
    dataOnOldPlace();

    Storages::copied($this->move);
    Storages::tick();
    $row = $this->move->refresh()->load('volumes')->volumes->sole();
    expect($this->move->status)->toBe(StorageMoveStatus::Switching)
        ->and($this->volume->refresh()->dockerName())->toBe($row->to_name)
        ->and($this->volume->storage_id)->toBe($this->storage->id)
        // Known at once: the next measurement can take half an hour.
        ->and($this->volume->size_bytes)->toBe($row->source_bytes);
    $state = Projects::nodeState($this->server);
    expect($state['workloads'])->not->toBe([])
        ->and(collect($state['volumes'])->firstWhere('id', $this->volume->public_id))->toMatchArray(['name' => $row->to_name, 'storage' => $this->storage->public_id])
        ->and($state['deleteVolumes'] ?? [])->toBe([]);

    storageMoveRunsAgain($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Succeeded);
    $copy = VolumeCopy::query()->sole();
    expect($copy->docker_name)->toBe($this->before)->and($copy->storage_id)->toBeNull()->and($copy->reason->value)->toBe('moved')->and($copy->status->value)->toBe('kept')
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceDataMoveFinished->value)->count())->toBe(1);
});

it('changes nothing in a second look', function (StorageMoveStatus $status): void {
    storageMoveAt($this->move, $status);
    $snapshot = static fn (): array => [
        StorageMove::query()->toBase()->get()->toArray(), DaemonTask::query()->count(), VolumeCopy::query()->count(), Volume::query()->toBase()->get()->toArray(), AuditEvent::query()->count(),
    ];
    expect($this->move->refresh()->status)->toBe($status);
    $before = $snapshot();
    Storages::tick();
    Storages::tick();
    expect($snapshot())->toEqual($before);
})->with([StorageMoveStatus::Copying, StorageMoveStatus::Stopping, StorageMoveStatus::Finishing, StorageMoveStatus::Switching, StorageMoveStatus::Unhealthy]);

it('starts a copy again three times, then gives up with the service untouched', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);

    foreach ([1, 2] as $try) {
        Storages::finish(DaemonTask::query()->where('type', 'volume_copy')->open()->sole(), 'failed', ['error' => 'launchroom restarted']);
        Storages::tick();
        expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Copying)->and(runningVolumeCopies($this->move))->toBe(1);
    }

    Storages::finish(DaemonTask::query()->where('type', 'volume_copy')->open()->sole(), 'failed', ['error' => 'launchroom restarted']);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Failed)->and($this->move->message)->toContain('launchroom restarted');
    dataOnOldPlace();
    // The unfinished target is deleted and never listed.
    expect(VolumeCopy::query()->sole()->status->value)->toBe('requested')->and(VolumeCopy::query()->listed()->count())->toBe(0);
    expect(Projects::nodeState($this->server)['deleteVolumes'][0])->toMatchArray(['copy' => true, 'storage' => $this->storage->public_id]);
});

it('ends at once when the data can’t be copied there', function (string $refusal): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    Storages::copied($this->move, ['refusal' => $refusal, 'verified' => false, 'neededBytes' => 9_000_000_000, 'freeBytes' => 1_000_000_000], 'failed');
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Failed)->and($this->move->failure)->toBe($refusal);
    dataOnOldPlace();
})->with(['no_space', 'unsupported_files']);

it('copies again while much changed', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    Storages::copied($this->move, ['sourceBytes' => 50_000_000_000, 'copiedBytes' => 50_000_000_000]);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Copying)->and(runningVolumeCopies($this->move))->toBe(1);
    Storages::copied($this->move, ['sourceBytes' => 50_000_000_000, 'copiedBytes' => 900_000_000]);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Stopping);
});

it('cancels before the switch without touching the service’s data', function (StorageMoveStatus $status): void {
    storageMoveAt($this->move, $status);
    resolve(CancelStorageMove::class)->handle($this->move->refresh(), AuditActor::system());

    foreach (DaemonTask::query()->where('type', 'volume_copy')->open()->get() as $task) {
        Storages::finish($task, 'cancelled');
    }

    Storages::tick();

    if ($status !== StorageMoveStatus::Copying) {
        expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Reverting);
        expect(Projects::nodeState($this->server)['workloads'])->not->toBe([]);
        storageMoveRunsAgain($this->move);
        Storages::tick();
    }

    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Cancelled);
    dataOnOldPlace();
    // Its page says for an hour that cancelling worked.
    $owner = memberOf($this->server->team, TeamRole::Owner);
    $shown = fn () => resolve(StorageMoves::class)->latest($this->move->service_instance_id, $owner);
    expect($shown()?->status)->toBe(StorageMoveStatus::Cancelled);
    $this->travel(61)->minutes();
    expect($shown())->toBeNull();
})->with([StorageMoveStatus::Copying, StorageMoveStatus::Stopping, StorageMoveStatus::Finishing]);

it('doesn’t cancel after the switch', function (StorageMoveStatus $status): void {
    storageMoveAt($this->move, $status);
    expect(fn () => resolve(CancelStorageMove::class)->handle($this->move->refresh(), AuditActor::system()))->toThrow(DomainRuleViolation::class);
})->with([StorageMoveStatus::Switching, StorageMoveStatus::Unhealthy]);

it('stops when a disk of the move goes away', function (StorageMoveStatus $status, StorageMoveStatus $then): void {
    storageMoveAt($this->move, $status);
    Storages::seen($this->storage, $this->server, 'missing');
    Storages::tick();
    expect($this->move->refresh()->status)->toBe($then)->and($this->move->message)->toContain('fast-disk');
    dataOnOldPlace();
})->with([
    [StorageMoveStatus::Copying, StorageMoveStatus::Failed],
    [StorageMoveStatus::Stopping, StorageMoveStatus::Reverting],
    [StorageMoveStatus::Finishing, StorageMoveStatus::Reverting],
]);

it('says what is wrong with the disk that stopped the move', function (string $state, ?string $message, string $text): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    Storages::seen($this->storage, $this->server, $state)->forceFill(['message' => $message])->save();
    Storages::tick();
    expect($this->move->refresh()->message)->toBe($text);
})->with([
    ['missing', null, 'fast-disk isn’t connected any more, so the copy stopped.'],
    ['mismatch', null, 'Another disk is connected in place of fast-disk, so the copy stopped.'],
    ['read_only', null, 'fast-disk can’t be written to any more, so the copy stopped.'],
    ['error', 'The folder isn’t owned by root', 'fast-disk can’t be used right now, so the copy stopped. The folder isn’t owned by root.'],
    ['error', null, 'fast-disk can’t be used right now, so the copy stopped.'],
]);

it('gives up when the service doesn’t stop', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Stopping);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Stopping);
    $this->travel(11)->minutes();
    Projects::report($this->server);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Reverting)->and($this->move->failure)->toBe('not_stopped');
    dataOnOldPlace();
});

it('goes back after three final copies didn’t work', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Finishing);

    foreach ([1, 2, 3] as $try) {
        Storages::copied($this->move, ['refusal' => 'source_in_use', 'verified' => false], 'failed');
        Storages::tick();
    }

    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Reverting);
    storageMoveRunsAgain($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Failed);
    dataOnOldPlace();
});

it('never switches to a copy that wasn’t checked', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Finishing);
    Storages::copied($this->move, ['verified' => false]);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Finishing)->and(runningVolumeCopies($this->move))->toBe(1);
    dataOnOldPlace();
});

it('doesn’t switch when something else changed the volume meanwhile', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Finishing);
    $this->volume->refresh()->forceFill(['docker_name' => Volume::freshDockerName()])->save();
    Storages::copied($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Reverting)->and($this->volume->refresh()->storage_id)->toBeNull();
});

it('asks when the service doesn’t start and finishes when it does', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Unhealthy);
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Unhealthy)->and($this->volume->refresh()->storage_id)->toBe($this->storage->id);
    storageMoveRunsAgain($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Succeeded);
});

it('uses the old copy again and keeps the new one', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Unhealthy);
    $new = $this->volume->refresh()->dockerName();
    resolve(GoBackStorageMove::class)->handle($this->move->refresh(), AuditActor::system());
    storageMoveStopped($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::RolledBack);
    dataOnOldPlace();
    $copy = VolumeCopy::query()->sole();
    expect($copy->docker_name)->toBe($new)->and($copy->reason->value)->toBe('moved_back')->and($copy->storage_id)->toBe($this->storage->id)->and($copy->status->value)->toBe('kept');
});

it('refuses a second move and shows the open one', function (): void {
    expect(fn () => resolve(StartStorageMove::class)->handle($this->instance, new StartStorageMoveInput($this->storage->public_id), $this->user, AuditActor::system()))->toThrow(DomainRuleViolation::class);
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    $shown = resolve(StorageMoves::class)->latest($this->instance->id, $this->user);
    expect($shown?->status)->toBe(StorageMoveStatus::Copying)->and($shown->to)->toBe('fast-disk')->and($shown->from)->toContain('built-in disk');
});

/** Brings the move to its question: the service writes so much that every pass copies most of it again. */
function storageMoveAsks(StorageMove $move, int $durationMs = 340_000): void
{
    Storages::tick();

    foreach (range(1, 5) as $pass) {
        Storages::copied($move, ['sourceBytes' => 60_000_000_000, 'copiedBytes' => 40_000_000_000, 'durationMs' => $durationMs]);
        Storages::tick();
    }
}

it('asks before a longer downtime than agreed, copies once more after the yes and doesn’t ask again', function (): void {
    storageMoveAsks($this->move);
    $move = $this->move->refresh();
    expect($move->status)->toBe(StorageMoveStatus::Waiting)
        ->and($move->accepted_downtime_seconds)->toBe(20)
        ->and($move->estimated_downtime_seconds)->toBe(360)
        ->and(Projects::nodeState($this->server)['workloads'])->not->toBe([])
        ->and(runningVolumeCopies($move))->toBe(0);
    dataOnOldPlace();
    Storages::tick();
    expect($move->refresh()->status)->toBe(StorageMoveStatus::Waiting);

    resolve(EvaluateAlertConditions::class)->handle();
    $alert = Alert::query()->where('rule', 'storage_move_waiting')->sole();
    expect($alert->summary)->toContain('about 6 minutes')->and($alert->status->value)->toBe('firing');

    resolve(ConfirmStorageMoveDowntime::class)->handle($move, $this->user, AuditActor::system());
    expect($move->refresh()->status)->toBe(StorageMoveStatus::Copying)
        ->and($move->accepted_downtime_seconds)->toBe(360)
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceDataMoveDowntimeAccepted->value)->count())->toBe(1);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($alert->refresh()->status->value)->not->toBe('firing');

    // One more live pass, and even a worse one goes on.
    Storages::tick();
    Storages::copied($move, ['sourceBytes' => 60_000_000_000, 'copiedBytes' => 50_000_000_000, 'durationMs' => 900_000]);
    Storages::tick();
    expect($move->refresh()->status)->toBe(StorageMoveStatus::Stopping);
    expect(fn () => resolve(ConfirmStorageMoveDowntime::class)->handle($move, $this->user, AuditActor::system()))->toThrow(DomainRuleViolation::class);
});

it('never asks about two minutes or less', function (int $durationMs, StorageMoveStatus $status): void {
    storageMoveAsks($this->move, $durationMs);
    expect($this->move->refresh()->status)->toBe($status);
})->with([[100_000, StorageMoveStatus::Stopping], [101_000, StorageMoveStatus::Waiting]]);

it('doesn’t take the first copy for the last changes', function (): void {
    Storages::tick();
    Storages::copied($this->move, ['sourceBytes' => 900_000_000, 'copiedBytes' => 900_000_000, 'durationMs' => 300_000]);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Copying)->and($this->move->estimated_downtime_seconds)->toBeNull();
    Storages::copied($this->move, ['sourceBytes' => 900_000_000, 'copiedBytes' => 1000, 'durationMs' => 2000]);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Stopping)->and($this->move->estimated_downtime_seconds)->toBe(22);
});

it('ends a waiting move when it is cancelled or a disk goes', function (bool $cancel): void {
    storageMoveAsks($this->move);

    if ($cancel) {
        resolve(CancelStorageMove::class)->handle($this->move, AuditActor::system());
    } else {
        Storages::seen($this->storage, $this->server, 'missing');
    }

    Storages::tick();
    expect($this->move->refresh()->status)->toBe($cancel ? StorageMoveStatus::Cancelled : StorageMoveStatus::Failed);
    dataOnOldPlace();
})->with([true, false]);

it('says that a database can be down for as long as a full copy', function (): void {
    expect(StorageMoveTime::longest(ServiceKind::Database, 600))->toBe(620)
        ->and(StorageMoveTime::longest(ServiceKind::App, 600))->toBeNull()
        ->and(StorageMoveTime::asksAfter(StorageMoveTime::expected(600)))->toBe(120)
        ->and(StorageMoveTime::asksAfter(StorageMoveTime::expected(12_000)))->toBe(1240);
});

function storageMoveService(): NodeStatusData
{
    return ServiceStatusIndex::statuses(ServiceInstance::query()->whereKey(test()->instance->id)->with(['service', 'activeDeployment'])->get())[test()->instance->id];
}

it('reads as moving, not as a problem, from the stop until it runs again', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Copying);
    expect(storageMoveService()->reason)->toBeIn([NodeStatusReason::Live, NodeStatusReason::Running]);

    Storages::copied($this->move);
    Storages::tick();
    $moving = function (): void {
        $status = storageMoveService();
        expect($status->reason)->toBe(NodeStatusReason::Moving)->and($status->label)->toBe('Moving to fast-disk')->and($status->state)->toBe(StatusTone::Progress)
            ->and(ServiceProblems::for('p', 'e', 's', 'uploads', $status))->toBeNull()
            ->and(NodeStatus::aggregate([$status])->label)->toBe('Moving data');
    };
    $moving();
    storageMoveStopped($this->move);
    Storages::tick();
    $moving();
    Storages::copied($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Switching);
    Placement::query()->where('service_instance_id', $this->instance->id)->update(['phase' => 'removed']);
    $moving();

    $this->travel(11)->minutes();
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Unhealthy)->and(storageMoveService()->reason)->toBe(NodeStatusReason::NotRunning);
});

it('says that it moves back while a cancelled move starts the service again', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Stopping);
    resolve(CancelStorageMove::class)->handle($this->move->refresh(), AuditActor::system());
    storageMoveStopped($this->move);
    Storages::tick();
    expect($this->move->refresh()->status)->toBe(StorageMoveStatus::Reverting)
        ->and(storageMoveService()->label)->toBe("Moving back to {$this->server->name}’s built-in disk");
});

it('says which storage a service waits for and keeps its old copy', function (string $state, string $cause, string $sentence): void {
    storageMoveAt($this->move, StorageMoveStatus::Switching);
    storageMoveRunsAgain($this->move);
    Storages::tick();
    $copy = VolumeCopy::query()->sole();
    $admin = memberOf($this->team, TeamRole::Admin);
    expect(resolve(StorageMoves::class)->latest($this->instance->id, $admin))->lost->toBeNull()->copies->{0}->lost->toBeNull();

    Storages::seen($this->storage, $this->server, $state);
    // Still running, with the storage as the reason to look; what "couldn't be checked" means for it isn't known.
    $running = storageMoveService();
    expect($running->reason)->toBeIn([NodeStatusReason::Live, NodeStatusReason::Running])
        ->and($running->state)->toBe($state === 'error' ? StatusTone::Active : StatusTone::Warning)
        ->and($running->storageId)->toBe($state === 'error' ? null : $this->storage->public_id)
        ->and(NodeStatus::aggregate([$running])->label)->toBe($state === 'error' ? 'Live' : '1 service needs attention');
    Placement::query()->where('service_instance_id', $this->instance->id)->update(['phase' => 'pending', 'created_at' => now()->subHour()]);

    $status = storageMoveService();
    expect($status->reason)->toBe(NodeStatusReason::WaitingForStorage)
        ->and($status->label)->toBe('Waiting for fast-disk')
        ->and($status->cause)->toBe($cause)
        ->and($status->detail)->toStartWith($sentence)
        ->and($status->remedy)->toBeNull()
        ->and($status->storageId)->toBe($this->storage->public_id)
        ->and(ServiceProblems::for('p', 'e', 's', 'uploads', $status)?->href)->toBe(route('storage.show', $this->storage, false));

    $move = resolve(StorageMoves::class)->latest($this->instance->id, $admin);
    expect($move?->lost)->toBe($sentence)->and($move?->copies[0]->lost)->toBe($sentence)
        ->and(fn () => resolve(DeleteStorageCopy::class)->handle($copy->refresh(), $admin, AuditActor::system()))->toThrow(DomainRuleViolation::class, "{$sentence}, so this may be the only copy left.")
        ->and($copy->refresh()->status->value)->toBe('kept');

    Storages::seen($this->storage, $this->server);
    resolve(DeleteStorageCopy::class)->handle($copy, $admin, AuditActor::system());
    expect($copy->refresh()->status->value)->toBe('requested')
        ->and(Projects::nodeState($this->server)['deleteVolumes'])->toHaveCount(1);

    // Gone after the request: the deletion waits until it is back.
    $report = fn (string $state) => Storages::report($this->server, ['storages' => [['id' => $this->storage->public_id, 'state' => $state, 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000]]]);
    $report($state);
    expect(Projects::nodeState($this->server)['deleteVolumes'] ?? [])->toBe([]);
    $report('ready');
    expect(Projects::nodeState($this->server)['deleteVolumes'])->toHaveCount(1);
})->with([
    ['missing', 'it isn’t connected', fn (): string => "fast-disk isn’t connected to {$this->server->name}"],
    ['mismatch', 'another disk is in its place', 'Another disk is connected in place of fast-disk'],
    ['read_only', 'it can’t be written to', 'fast-disk can’t be written to'],
]);

it('stays on the old storage when the copy differs, without an old copy to delete', function (StorageMoveStatus $status, StorageMoveStatus $then): void {
    storageMoveAt($this->move, $status);
    Storages::copied($this->move, ['refusal' => 'target_differs', 'verified' => false], 'failed');
    Storages::tick();
    expect($this->move->refresh()->status)->toBe($then)->and(runningVolumeCopies($this->move))->toBe(0);
    dataOnOldPlace();

    if ($then === StorageMoveStatus::Reverting) {
        // It starts again where its data is unchanged.
        expect(Projects::nodeState($this->server)['workloads'])->not->toBe([]);
        storageMoveRunsAgain($this->move);
        Storages::tick();
    }

    $move = resolve(StorageMoves::class)->latest($this->instance->id, $this->user);
    expect($move?->status)->toBe(StorageMoveStatus::Failed)
        ->and($move?->message)->toBe('fast-disk didn’t keep the data as it was written, so nothing was switched. Check fast-disk for errors before you use it again.')
        ->and($move?->copies)->toBe([]);
})->with([
    'while it runs' => [StorageMoveStatus::Copying, StorageMoveStatus::Failed],
    'after the stop' => [StorageMoveStatus::Finishing, StorageMoveStatus::Reverting],
]);

it('tells open pages when the storage of a running service stops answering', function (): void {
    storageMoveAt($this->move, StorageMoveStatus::Switching);
    storageMoveRunsAgain($this->move);
    Storages::tick();
    Event::fake([ServiceStatusChanged::class]);
    Storages::report($this->server, ['storages' => [['id' => $this->storage->public_id, 'state' => 'missing', 'since' => now()->toIso8601ZuluString(), 'inUse' => true]]]);
    Event::assertDispatched(ServiceStatusChanged::class, fn (ServiceStatusChanged $event): bool => $event->serviceIds === [$this->instance->service->public_id]);
});
