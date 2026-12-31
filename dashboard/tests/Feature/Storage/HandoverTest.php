<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Moves\AdvanceServerMoves;
use App\Actions\Moves\ForgetTakeovers;
use App\Actions\Servers\AdvanceServerReplacements;
use App\Actions\Servers\EvacuateDeadServer;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Servers\RescheduleDeadServers;
use App\Actions\Services\AddServiceVolume;
use App\Actions\Storage\RecordTakeovers;
use App\Data\Audit\AuditActor;
use App\Data\Moves\HandoverData;
use App\Data\Protocol\V1\WorkloadStatus;
use App\Data\Services\AddVolumeData;
use App\Enums\Alerts\AlertRule;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\Storage\FoundDiskAction;
use App\Enums\Storage\RescueKind;
use App\Enums\TeamRole;
use App\Events\ServerStatusChanged;
use App\Models\Alerts\Alert;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMove;
use App\Models\Moves\VolumeTakeover;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\Storage\DataRescues;
use App\Queries\Storage\Handovers;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\FoundDisks;
use App\Services\Storage\StorageConflicts;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Data that changes its server without a copy (D170, contract-2 §3): a disk
| that is attached to another server, and a service on storage that both see.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    [$this->team, $this->old, , $this->instance] = VolumeServices::runningApp();
    Storages::enable($this->old);
    $this->old->forceFill(['name' => 'hel-1'])->save();
    [$this->new] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    Storages::enable($this->new);
    $this->new->forceFill(['name' => 'fsn-2'])->save();
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now()])->save();
    Projects::inMesh($this->old, '100.64.0.7');
    Projects::inMesh($this->new, '100.64.0.8');
    $this->volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->actingAs($this->admin);
});

/** The app's data is on an extra disk of hel-1. */
function handoverDisk(array $attributes = []): Storage
{
    $disk = Storages::ready(test()->old, 'data-disk', attributes: $attributes);
    test()->volume->forceFill(['storage_id' => $disk->id, 'docker_name' => Volume::freshDockerName()])->save();

    return $disk;
}

/** The app's data is on storage both servers use. */
function handoverNas(): Storage
{
    $nas = Storages::ready(test()->old, 'nas', attributes: ['kind' => 'mount', 'filesystem' => 'nfs4', 'uuid' => null, 'sharing' => 'shared', 'owner_server_id' => null]);
    Storages::seen($nas, test()->new);
    StorageServer::query()->where('storage_id', $nas->id)->update(['mount_point' => '/mnt/nas']);
    test()->volume->forceFill(['storage_id' => $nas->id, 'docker_name' => Volume::freshDockerName()])->save();

    return $nas;
}

/** @return array<string, mixed> */
function handoverFound(Storage $disk, bool $marker = true, ?string $by = null): array
{
    return ['kind' => 'disk', 'name' => 'sdc', 'device' => '8:32', 'sizeBytes' => 1_000_000_000_000, 'sharing' => 'one_server', 'filesystem' => $disk->filesystem, 'uuid' => $disk->uuid, 'temporary' => false,
        ...($marker ? ['marker' => ['version' => 1, 'storage' => $disk->public_id, 'installation' => DeclaredStorages::installation(), ...($by === null ? [] : ['server' => $by])]] : [])];
}

function handoverTick(): void
{
    for ($i = 0; $i < 4; $i++) {
        Projects::loadsImages(test()->new);
        resolve(AdvanceServerMoves::class)->handle();
    }
}

/** @param array<string, mixed> $storage */
function handoverReport(Server $server, array $storage): void
{
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($server->refresh()->render_error)->toBeNull();
    Storages::report($server, $storage);
    handoverTick();
}

function handoverStopped(): void
{
    Placement::query()->where('service_instance_id', test()->instance->id)->where('server_id', test()->old->id)->update(['phase' => 'exited', 'phase_changed_at' => now(), 'updated_at' => now()]);
    handoverTick();
}

function handoverMove(): ServerMove
{
    return ServerMove::query()->latest('id')->firstOrFail();
}

/** Brings a planned move of $disk to the moment the disk can be detached. */
function handoverReleased(Storage $disk): ServerMove
{
    test()->post(route('storage.server-move', $disk), ['target' => test()->new->public_id, 'confirmation' => $disk->name])->assertSessionHasNoErrors();
    handoverTick();
    handoverStopped();
    handoverReport(test()->old, ['storages' => [], 'found' => [handoverFound($disk)]]);

    return handoverMove();
}

/** @param list<array{volume: string, name: string}>|null $volumes */
function handoverTaken(ServerMove $move, ?array $volumes = null, ?string $refusal = null): void
{
    $volume = test()->volume->refresh();
    $volumes ??= [['volume' => $volume->public_id, 'name' => $volume->dockerName()]];
    Storages::finish(DaemonTask::query()->whereKey($move->refresh()->storage_task_id)->sole(), $refusal === null ? 'succeeded' : 'failed', [
        'storageSetup' => ['action' => 'take_over', 'durationMs' => 40, ...($refusal === null
            ? ['totalMb' => 1_000_000, 'freeMb' => 900_000, 'marker' => ['version' => 1, 'storage' => $move->storage->public_id, 'installation' => DeclaredStorages::installation(), 'volumes' => $volumes, 'server' => test()->new->public_id]]
            : ['refusal' => $refusal])],
        ...($refusal === null ? [] : ['error' => 'refused']),
    ]);
    handoverTick();
}

function handoverOffline(Server $server): void
{
    $server->refresh()->forceFill(['status' => ServerStatus::Offline])->save();
}

/** Every takeover field that $server's state has. @return array{takeoverFrom: list<string>, takenOver: list<string>} */
function takeoverFields(Server $server): array
{
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($server->refresh()->render_error)->toBeNull();
    $state = Projects::nodeState($server);

    return [
        'takeoverFrom' => array_values(array_filter(array_map(static fn (array $volume): ?string => $volume['claim']['takeoverFrom'] ?? null, $state['volumes']))),
        'takenOver' => array_column($state['takenOver'] ?? [], 'volume'),
    ];
}

function handoverDatabase(): void
{
    test()->instance->service->forceFill(['kind' => 'database'])->save();
}

it('moves a disk with its service, and copies and deletes nothing', function (string $filesystem, bool $marker): void {
    $disk = handoverDisk(['filesystem' => $filesystem]);
    $name = $this->volume->refresh()->dockerName();
    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => 'data-disk'])->assertSessionHasNoErrors();
    handoverTick();
    $move = handoverMove();
    expect($move->items->sole()->status)->toBe(MoveItemStatus::Stopping)
        // Still the source's until nothing runs there.
        ->and(array_column(Projects::nodeState($this->old)['storages'], 'id'))->toBe([$disk->public_id]);

    handoverStopped();
    $state = Projects::nodeState($this->old->refresh());
    expect($move->refresh()->released_at)->toBeNull()
        ->and($state['storages'] ?? [])->toBe([])->and($state['volumes'])->toBe([])->and($state['deleteVolumes'] ?? [])->toBe([]);

    // Seen on the source, but still mounted there.
    handoverReport($this->old, ['storages' => [], 'found' => [[...handoverFound($disk, $marker), 'blocked' => 'in_use']]]);
    expect($move->refresh()->released_at)->toBeNull();
    handoverReport($this->old, ['storages' => [], 'found' => [handoverFound($disk, $marker)]]);
    expect($move->refresh()->released_at)->not->toBeNull()->and($move->storage_task_id)->toBeNull();

    // Attached to both: not before the source reports without it.
    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk, $marker)]]);
    expect($move->refresh()->storage_task_id)->toBeNull();
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    $task = DaemonTask::query()->whereKey($move->refresh()->storage_task_id)->sole();
    $spec = json_decode(json_encode($task->spec), true);
    expect($task->server_id ?? $task->pinned_to_server)->not->toBeNull()
        ->and($spec['action'])->toBe('take_over')
        ->and($spec['expect'])->toEqual(['storage' => $disk->public_id, 'installation' => DeclaredStorages::installation(), 'server' => $this->old->public_id])
        ->and($disk->refresh()->owner_server_id)->toBe($this->old->id);

    handoverTaken($move);
    expect($disk->refresh()->owner_server_id)->toBe($this->new->id)
        ->and($this->volume->refresh()->server_id)->toBe($this->new->id)->and($this->volume->dockerName())->toBe($name)->and($this->volume->storage_id)->toBe($disk->id)
        ->and($move->refresh()->items->sole()->refresh()->status)->toBe(MoveItemStatus::Starting);
    $task = DaemonTask::query()->where('type', DaemonTaskType::VolumeCopy->value)->count();
    expect($task)->toBe(0);

    handoverReport($this->new, ['storages' => [['id' => $disk->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000]]]);
    foreach (range(1, 4) as $_) {
        Projects::report($this->new);
        Projects::report($this->old); // applied the routes to the new server
        handoverTick();
    }
    expect($move->refresh()->status)->toBe(ServerMoveStatus::Completed)
        ->and($move->items->sole()->refresh()->status)->toBe(MoveItemStatus::Done)
        ->and(Placement::query()->where('service_instance_id', $this->instance->id)->pluck('server_id')->unique()->all())->toBe([$this->new->id])
        ->and(Projects::nodeState($this->old->refresh())['deleteVolumes'] ?? [])->toBe([])
        ->and(Projects::nodeState($this->new->refresh())['deleteVolumes'] ?? [])->toBe([]);
})->with(['ext4 shows its marker' => ['ext4', true], 'xfs is known by its id only' => ['xfs', false], 'btrfs too' => ['btrfs', false]]);

it('moves everything on the disk together', function (): void {
    $disk = handoverDisk();
    $second = Projects::image($this->instance->environment->project, 'blog');
    $blog = ServiceInstance::query()->where('service_id', $second->id)->sole();
    resolve(AddServiceVolume::class)->handle($blog, new AddVolumeData('/data/blog', $disk->public_id), AuditActor::system());
    resolve(DeployEnvironment::class)->handle($this->instance->environment, null, AuditActor::system());
    Projects::report($this->old);
    Projects::report($this->old);
    $extra = Volume::query()->where('service_instance_id', $blog->id)->sole();
    expect($extra->server_id)->toBe($this->old->id);

    // Two services: the plan reads each one's image and deployment.
    $plan = $this->getJson(route('storage.server-plan', $disk))->assertOk()->json();
    expect(array_column($plan['services'], 'name'))->toBe(['uploads', 'blog']);

    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => $disk->name])->assertSessionHasNoErrors();
    handoverTick();
    $move = handoverMove();
    expect($move->items)->toHaveCount(2);
    Placement::query()->where('server_id', $this->old->id)->update(['phase' => 'exited', 'phase_changed_at' => now(), 'updated_at' => now()]);
    handoverTick();
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    handoverTaken($move, array_map(static fn (Volume $volume): array => ['volume' => $volume->public_id, 'name' => $volume->dockerName()], [$this->volume->refresh(), $extra->refresh()]));
    expect($this->volume->refresh()->server_id)->toBe($this->new->id)->and($extra->refresh()->server_id)->toBe($this->new->id)
        ->and($move->items()->pluck('status')->unique()->all())->toBe([MoveItemStatus::Starting]);
    $this->get(route('storage.show', $disk))->assertOk();
});

it('starts nothing when the disk doesn’t have the data', function (): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    handoverTaken($move, []);

    expect($move->refresh()->error)->toContain('These services’ data isn’t on the disk: uploads.')
        ->and($disk->refresh()->owner_server_id)->toBe($this->old->id)
        ->and(Placement::query()->where('server_id', $this->new->id)->count())->toBe(0);
});

it('says why a take-over was refused, and tries again', function (): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    handoverTaken($move, refusal: 'duplicate');
    expect($move->refresh()->error)->not->toBeNull()->and($disk->refresh()->owner_server_id)->toBe($this->old->id);

    $first = $move->storage_task_id;
    $this->post(route('server-moves.retry', $move))->assertSessionHasNoErrors();
    expect($move->refresh()->error)->toBeNull()->and($move->storage_task_id)->not->toBe($first)->not->toBeNull();
    handoverTaken($move);
    expect($disk->refresh()->owner_server_id)->toBe($this->new->id);
});

it('gives a disk back when it is cancelled', function (bool $taken): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);

    if ($taken) {
        // The target has marked it as its own, but the data isn't complete.
        handoverReport($this->old, ['storages' => [], 'found' => []]);
        handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
        handoverTaken($move, []);
    }

    $this->post(route('server-moves.cancel', $move))->assertSessionHasNoErrors();
    handoverTick();

    if ($taken) {
        expect($move->refresh()->status)->toBe(ServerMoveStatus::Cancelling)->and(Projects::nodeState($this->old->refresh())['storages'] ?? [])->toBe([]);
        handoverReport($this->new, ['storages' => [], 'found' => []]);
        handoverReport($this->old, ['storages' => [], 'found' => [handoverFound($disk, by: $this->new->public_id)]]);
        $task = DaemonTask::query()->whereKey($move->refresh()->storage_task_id)->sole();
        expect(json_decode(json_encode($task->spec), true)['expect']['server'])->toBe($this->new->public_id);
        handoverTaken($move);
    }

    resolve(RenderNodeState::class)->handle($this->old->refresh());
    $state = Projects::nodeState($this->old);
    expect($move->refresh()->status)->toBe(ServerMoveStatus::Cancelled)
        ->and($move->items->sole()->refresh()->status)->toBe(MoveItemStatus::RolledBack)
        ->and($disk->refresh()->owner_server_id)->toBe($this->old->id)
        ->and(array_column($state['storages'], 'id'))->toBe([$disk->public_id])->and($state['workloads'])->not->toBe([])
        ->and($this->volume->refresh()->server_id)->toBe($this->old->id);
})->with(['before it was detached' => [false], 'after the target had it' => [true]]);

it('takes the disk of a dead server only after someone says that it is off', function (): void {
    $disk = handoverDisk();
    handoverOffline($this->old);
    $body = ['target' => $this->new->public_id, 'confirmation' => 'data-disk'];
    $this->post(route('storage.server-move', $disk), $body)->assertSessionHasErrors('sourceOff');
    expect(ServerMove::query()->count())->toBe(0);

    $this->post(route('storage.server-move', $disk), [...$body, 'sourceOff' => true])->assertSessionHasNoErrors();
    $move = handoverMove();
    expect($move->takeover_confirmed_by)->toBe($this->admin->id)->and($move->released_at)->not->toBeNull();
    $audit = AuditEvent::query()->where('action', AuditAction::StorageTakeoverConfirmed->value)->sole();
    expect($audit->actor_id)->toBe($this->admin->id)->and($audit->meta['confirmedAt'])->not->toBeNull();

    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    handoverTaken($move);
    expect($disk->refresh()->owner_server_id)->toBe($this->new->id)
        // A disk has no claims, so nothing is passed over or stopped.
        ->and(VolumeTakeover::query()->count())->toBe(0);
});

it('offers a found disk of another server by what its owner says', function (string $owner, ?FoundDiskAction $action, bool $asks): void {
    $disk = handoverDisk();
    match ($owner) {
        'offline' => handoverOffline($this->old),
        'missing' => StorageServer::query()->where('storage_id', $disk->id)->update(['state' => 'missing']),
        'mismatch' => StorageServer::query()->where('storage_id', $disk->id)->update(['state' => 'mismatch']),
        'silent' => StorageServer::query()->where('storage_id', $disk->id)->update(['state' => null]),
        default => null,
    };
    Storages::report($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    $found = resolve(FoundDisks::class)->of($this->new->refresh())[0];
    expect($found->action)->toBe($action)->and($found->asksOff)->toBe($asks);
})->with([
    'its owner has it: this one is a copy' => ['ready', FoundDiskAction::Fork, false],
    'its owner lost it' => ['missing', FoundDiskAction::TakeOver, false],
    'its owner is off' => ['offline', FoundDiskAction::TakeOver, true],
    'its owner sees another disk' => ['mismatch', null, false],
    'its owner says nothing about it' => ['silent', null, false],
]);

it('uses a copy as a storage of its own only while the original is there', function (): void {
    $disk = handoverDisk();
    Storages::report($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    $body = ['name' => 'from-snapshot', 'action' => 'fork', 'found' => ['kind' => 'disk', 'device' => '8:32', 'uuid' => $disk->uuid]];

    StorageServer::query()->where('storage_id', $disk->id)->update(['state' => 'missing']);
    $this->from('/storage')->post(route('servers.storage.store', $this->new), $body)->assertSessionHasErrors('found');
    expect(Storage::query()->count())->toBe(1);

    StorageServer::query()->where('storage_id', $disk->id)->update(['state' => 'ready']);
    $this->from('/storage')->post(route('servers.storage.store', $this->new), $body)->assertSessionHasNoErrors();
    $fork = Storage::query()->where('name', 'from-snapshot')->sole();
    $spec = json_decode(json_encode(DaemonTask::query()->where('type', DaemonTaskType::StorageSetup->value)->sole()->spec), true);
    expect($spec['action'])->toBe('fork')->and($spec['storage']['id'])->toBe($fork->public_id)
        ->and($spec['expect'])->toBe(['storage' => $disk->public_id, 'installation' => DeclaredStorages::installation()])
        ->and($disk->refresh()->owner_server_id)->toBe($this->old->id);
});

it('sees no conflict in a disk that is on its way', function (): void {
    $disk = handoverDisk();
    Storages::report($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    expect(StorageConflicts::on($disk))->toBeTrue();
    handoverReleased($disk);
    expect(StorageConflicts::on($disk->refresh()))->toBeFalse();
});

it('moves a service on shared storage once the source let go of it', function (string $says): void {
    $nas = handoverNas();
    handoverDatabase();
    $epoch = $this->volume->refresh()->claim_epoch;
    $this->post(route('services.server-move', $this->instance), ['target' => $this->new->public_id])->assertSessionHasNoErrors();
    handoverTick();
    handoverStopped();
    $status = ['id' => $nas->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000];
    $claim = ['name' => $this->volume->dockerName(), 'server' => $this->old->public_id, 'mode' => 'exclusive', 'epoch' => $epoch];
    handoverReport($this->old, ['storages' => [[...$status, 'claims' => [$claim]]]]);
    handoverReport($this->new, ['storages' => [[...$status, 'claims' => [$claim]]]]);
    expect($this->volume->refresh()->server_id)->toBe($this->old->id);

    handoverReport($says === 'source' ? $this->old : $this->new, ['storages' => [[...$status, 'claims' => []]]]);
    expect($this->volume->refresh()->server_id)->toBe($this->new->id)->and($this->volume->claim_epoch)->toBeGreaterThan($epoch)
        // Planned: nobody passes over a claim, and nothing is killed.
        ->and(VolumeTakeover::query()->count())->toBe(0)
        ->and(takeoverFields($this->new))->toBe(['takeoverFrom' => [], 'takenOver' => []])
        ->and(takeoverFields($this->old))->toBe(['takeoverFrom' => [], 'takenOver' => []]);
})->with(['the source says so' => 'source', 'the target sees it' => 'target']);

/** A database on shared storage, taken from a server someone said is off. */
function handoverForced(bool $database = true): VolumeTakeover
{
    handoverNas();

    if ($database) {
        handoverDatabase();
    }

    handoverOffline(test()->old);
    test()->post(route('services.server-move', test()->instance), ['target' => test()->new->public_id])->assertSessionHasErrors('sourceOff');
    expect(VolumeTakeover::query()->count())->toBe(0);
    test()->post(route('services.server-move', test()->instance), ['target' => test()->new->public_id, 'sourceOff' => true])->assertSessionHasNoErrors();
    handoverTick();

    return VolumeTakeover::query()->sole();
}

it('names a takeover only for what a person confirmed', function (bool $database): void {
    $takeover = handoverForced($database);
    expect($takeover->confirmed_by)->toBe($this->admin->id)
        ->and($this->volume->refresh()->server_id)->toBe($this->new->id)
        ->and(takeoverFields($this->new))->toBe(['takeoverFrom' => [$this->old->public_id], 'takenOver' => []])
        ->and(Handovers::of($this->instance)?->waitsForSource)->toBe($database)
        // Only databases are stopped on the old server.
        ->and(takeoverFields($this->old))->toBe(['takeoverFrom' => [], 'takenOver' => $database ? [$this->volume->public_id] : []]);
})->with(['a database' => [true], 'an app' => [false]]);

it('forgets a confirmation after a restored dashboard', function (): void {
    handoverForced();
    resolve(ForgetTakeovers::class)->handle();
    expect(takeoverFields($this->new))->toBe(['takeoverFrom' => [], 'takenOver' => []])
        ->and(takeoverFields($this->old))->toBe(['takeoverFrom' => [], 'takenOver' => []]);
});

it('asks again in a restored dashboard whose move had not switched yet', function (): void {
    $disk = handoverDisk();
    handoverOffline($this->old);
    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => 'data-disk', 'sourceOff' => true])->assertSessionHasNoErrors();
    resolve(ForgetTakeovers::class)->handle();
    $move = handoverMove();
    expect($move->takeover_confirmed_at)->toBeNull()->and($move->released_at)->toBeNull();
    handoverTick();
    expect($move->refresh()->released_at)->toBeNull();
    $this->post(route('server-moves.confirm-off', $move))->assertSessionHasNoErrors();
    expect($move->refresh()->takeover_confirmed_by)->toBe($this->admin->id)->and($move->released_at)->not->toBeNull();
});

it('never takes over by itself when a server goes away', function (): void {
    handoverNas();
    handoverDatabase();
    handoverOffline($this->old);
    $this->old->forceFill(['last_seen_at' => now()->subDays(2)])->save();
    $this->travel(2)->days();
    foreach ([RescheduleDeadServers::class, AdvanceServerReplacements::class] as $action) {
        resolve($action)->handle();
    }
    handoverTick();
    expect(VolumeTakeover::query()->count())->toBe(0)->and($this->volume->refresh()->server_id)->toBe($this->old->id)
        ->and(takeoverFields($this->new))->toBe(['takeoverFrom' => [], 'takenOver' => []]);
});

it('ends a takeover when the old server let go, and when the service moves back', function (string $how): void {
    $takeover = handoverForced();
    $nas = Storage::query()->sole();
    $status = ['id' => $nas->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000];
    handoverReport($this->new, ['storages' => [[...$status, 'claims' => []]]]);
    // Nobody heard from the old server yet.
    expect($takeover->refresh()->ended_at)->toBeNull();
    $this->travel(1)->minutes();

    if ($how === 'revoked') {
        $this->old->refresh()->forceFill(['status' => ServerStatus::Revoked])->save();
    } else {
        $this->old->refresh()->forceFill(['status' => ServerStatus::Online])->save();
        handoverReport($this->old, ['storages' => [$status]]);
    }

    handoverReport($this->new, ['storages' => [[...$status, 'claims' => []]]]);
    expect($takeover->refresh()->ended_at)->not->toBeNull()
        ->and(takeoverFields($this->new)['takeoverFrom'])->toBe([]);
})->with(['it reports again', 'revoked']);

it('says when the old server still ran the database, until someone closes it', function (): void {
    $takeover = handoverForced();
    $this->old->refresh()->forceFill(['status' => ServerStatus::Online])->save();
    $event = ['seq' => 7, 'workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8', 'at' => '2026-12-26T12:00:00Z', 'kind' => 'stopped', 'reason' => 'taken_over', 'takeover' => ['volume' => $this->volume->public_id, 'by' => $this->new->public_id, 'epoch' => 2, 'way' => 'storage']];
    Projects::report($this->old, events: [$event]);
    Projects::report($this->old, events: [$event]);
    $audit = AuditEvent::query()->where('action', AuditAction::StorageTakenOverStopped->value)->sole();
    expect($takeover->refresh()->stopped_at)->not->toBeNull()->and($audit->actor_type->value)->toBe('server')->and($audit->meta['way'])->toBe('storage');

    resolve(EvaluateAlertConditions::class)->handle();
    $alert = Alert::query()->where('subject_key', "takeover:{$takeover->public_id}")->sole();
    expect($alert->severity->value)->toBe('critical')->and($alert->summary)->toContain('uploads was still running on hel-1 after fsn-2 took it over.');

    $viewer = memberOf($this->team, TeamRole::Viewer);
    $this->actingAs($viewer)->post(route('storage-takeovers.close', $takeover))->assertForbidden();
    $this->actingAs($this->admin)->post(route('storage-takeovers.close', $takeover))->assertSessionHasNoErrors();
    expect($takeover->refresh()->closed_by)->toBe($this->admin->id);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($alert->refresh()->resolved_at)->not->toBeNull();
});

it('ignores a stop nobody confirmed here', function (): void {
    handoverNas();
    Projects::report($this->old, events: [['seq' => 7, 'workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8', 'at' => '2026-12-26T12:00:00Z', 'kind' => 'stopped', 'reason' => 'taken_over', 'takeover' => ['volume' => $this->volume->public_id, 'by' => $this->new->public_id, 'epoch' => 2, 'way' => 'storage']]]);
    expect(AuditEvent::query()->where('action', AuditAction::StorageTakenOverStopped->value)->count())->toBe(0);
});

it('refuses what can’t work before anything stops', function (Closure $given, string $text): void {
    $disk = handoverDisk();
    $given($this, $disk);
    $plan = $this->getJson(route('storage.server-plan', [$disk, 'target' => $this->new->public_id]))->assertOk()->json();
    expect(implode(' ', $plan['blockers']))->toContain($text);
    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => 'data-disk'])->assertSessionHasErrors('target');
    expect(ServerMove::query()->count())->toBe(0)->and($this->instance->refresh()->active_deployment_id)->not->toBeNull();
})->with([
    'an older launchroomd on the target' => [fn ($t) => $t->new->forceFill(['daemon_features' => [DaemonFeature::Storage->value]])->save(), 'Update launchroom on fsn-2 first.'],
    'the target is offline' => [fn ($t) => handoverOffline($t->new), 'fsn-2 must be online.'],
    'a storage several servers use' => [fn ($t, $disk) => $disk->forceFill(['sharing' => 'shared', 'kind' => 'mount', 'uuid' => null])->save(), 'isn’t a disk launchroom can take along'],
]);

it('keeps other teams and viewers out', function (): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $viewer = memberOf($this->team, TeamRole::Viewer);

    foreach (['cancel', 'retry', 'confirm-off'] as $action) {
        $this->actingAs($stranger)->post(route("server-moves.{$action}", $move))->assertNotFound();
        $this->actingAs($viewer)->post(route("server-moves.{$action}", $move))->assertForbidden();
    }

    $body = ['target' => $this->new->public_id, 'confirmation' => 'data-disk'];
    $this->actingAs($stranger)->post(route('storage.server-move', $disk), $body)->assertNotFound();
    $this->actingAs($viewer)->post(route('storage.server-move', $disk), $body)->assertForbidden();
    $this->actingAs($viewer)->post(route('services.server-move', $this->instance), $body)->assertForbidden();
    $this->actingAs($viewer)->getJson(route('storage.server-plan', $disk))->assertForbidden();
});

it('uses a disk on a third server instead when it was attached there', function (): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);
    [$third] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.9');
    Storages::enable($third);
    Projects::inMesh($third, '100.64.0.9');
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    handoverReport($third, ['storages' => [], 'found' => [handoverFound($disk)]]);
    expect(resolve(FoundDisks::class)->of($third->refresh())[0]->action)->toBe(FoundDiskAction::Redirect);

    $this->post(route('server-moves.redirect', [$move, $third]))->assertSessionHasNoErrors();
    $task = DaemonTask::query()->whereKey($move->refresh()->storage_task_id)->sole();
    expect($move->target_server_id)->toBe($third->id)->and($task->server_id ?? $third->id)->toBe($third->id);
});

it('does not turn back once the target has the data', function (): void {
    $disk = handoverDisk();
    $move = handoverReleased($disk);
    handoverReport($this->old, ['storages' => [], 'found' => []]);
    handoverReport($this->new, ['storages' => [], 'found' => [handoverFound($disk)]]);
    handoverTaken($move);
    $this->from('/storage')->post(route('server-moves.cancel', $move))->assertSessionHasErrors();
    expect($move->refresh()->status)->toBe(ServerMoveStatus::Running)->and($disk->refresh()->owner_server_id)->toBe($this->new->id);
});

it('warns while the old server still runs a database that was taken over', function (): void {
    $workload = Placement::query()->where('service_instance_id', $this->instance->id)->sole()->workload_id;
    $takeover = handoverForced();
    expect($takeover->workloads)->toBe([$workload]);
    $this->old->refresh()->forceFill(['status' => ServerStatus::Online])->save();
    $report = fn (string $phase) => resolve(RecordTakeovers::class)->handle($this->old->refresh(), [WorkloadStatus::validateAndCreate(['id' => $workload, 'phase' => $phase, 'observedAt' => '2026-12-26T12:00:00Z', 'restartCount' => 0])], []);
    $report('running');
    resolve(EvaluateAlertConditions::class)->handle();
    // launchroom stops it by itself within seconds.
    expect(Alert::query()->count())->toBe(0);
    $this->travel(2)->minutes();
    resolve(EvaluateAlertConditions::class)->handle();
    expect(Alert::query()->where('subject_key', "takeover:{$takeover->public_id}")->sole()->summary)->toBe('uploads is running on two servers. Turn off hel-1 now.');
    $report('exited');
    expect($takeover->refresh()->running_since)->toBeNull();
});

it('offers another server before a backup when the data is still there', function (): void {
    $nas = handoverNas();
    handoverOffline($this->old);
    $evacuate = fn () => resolve(EvacuateDeadServer::class)->handle($this->old->refresh());
    $evacuate();
    $issue = $this->instance->refresh()->placement_issue;
    expect($issue?->rescue?->kind)->toBe(RescueKind::Service)->and($issue?->rescue?->id)->toBe($this->instance->public_id)
        ->and($issue?->message)->toContain('is still there: it is on nas, which fsn-2 can use too. Start it on another server')->toEndWith('restore the latest backup.');
    $this->get(route('servers.show', $this->old))->assertInertia(fn ($page) => $page->where('rescues.0.services', ['uploads'])->where('canRescue', true));

    // The other server loses the storage: only the server or a backup is left. Asked again on every tick.
    Storages::seen($nas, $this->new, 'missing');
    $evacuate();
    expect($this->instance->refresh()->placement_issue)->rescue->toBeNull()->message->toContain('Bring the server back online, or restore');

    Storages::seen($nas, $this->new);
    handoverOffline($this->new);
    $evacuate();
    expect($this->instance->refresh()->placement_issue?->rescue)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceDegraded->value)->count())->toBe(1);
});

it('names the disk that can be attached to another server', function (): void {
    $disk = handoverDisk();
    handoverOffline($this->old);
    resolve(EvacuateDeadServer::class)->handle($this->old->refresh());
    $issue = $this->instance->refresh()->placement_issue;
    expect($issue?->rescue?->kind)->toBe(RescueKind::Disk)->and($issue?->rescue?->id)->toBe($disk->public_id)
        ->and($issue?->message)->toContain('is on the disk data-disk')->toContain('attach the disk to another server and move it there');

    event(new ServerStatusChanged($this->old->id, ServerStatus::Unreachable, ServerStatus::Offline));
    expect(Alert::query()->where('rule', AlertRule::ServerOffline->value)->sole()->summary)->toContain('The data of uploads is on the disk data-disk, which you can move to another server.');

    // On its way already: nothing to offer twice.
    $this->post(route('storage.server-move', $disk), ['target' => $this->new->public_id, 'confirmation' => $disk->name, 'sourceOff' => true])->assertSessionHasNoErrors();
    expect(DataRescues::on($this->old->refresh()))->toBe([]);
    resolve(EvacuateDeadServer::class)->handle($this->old->refresh());
    expect($this->instance->refresh()->placement_issue)->rescue->toBeNull()->message->toBe('hel-1 is unreachable. uploads is on its way to fsn-2. data-disk’s page shows what is left to do.')
        ->and(HandoverData::of(handoverMove())->sourceOff)->toBeTrue();
});

it('offers nothing for data on the dead server’s built-in disk', function (): void {
    handoverOffline($this->old);
    resolve(EvacuateDeadServer::class)->handle($this->old->refresh());
    expect($this->instance->refresh()->placement_issue)->rescue->toBeNull()->message->toContain('restore the latest backup on another server');
});
