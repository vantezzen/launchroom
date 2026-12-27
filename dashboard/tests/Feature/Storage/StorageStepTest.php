<?php

declare(strict_types=1);

use App\Actions\Backups\RunBackupTick;
use App\Actions\Backups\StartServiceBackup;
use App\Actions\Moves\AdvanceServerMoves;
use App\Actions\Moves\StartServerMove;
use App\Actions\Services\AddServiceVolume;
use App\Actions\Storage\DetachStorage;
use App\Data\Audit\AuditActor;
use App\Data\Services\AddVolumeData;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\DaemonTask;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\ServerReplacement;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Services\Instance\RecoveryMode;
use App\Services\Storage\StorageMovePlan;
use App\Services\Storage\StorageUse;
use App\Support\Refusal;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\Transfers;
use Tests\Support\VolumeServices;

/*
| The Storage step (D170, contract §10): where the data of a server's
| services goes when another server takes over, in Replace server, recovery
| and server moves.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    Transfers::useTempStore();
    [$this->team, $this->old, , $this->files] = VolumeServices::runningApp();
    $this->old->forceFill(['name' => 'old-box'])->save();
    Projects::inMesh($this->old, '100.64.0.1');
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Backups::destination($this->team, $this->owner, makeDefault: true);
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    [$this->new] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    $this->new->forceFill(['name' => 'new-box'])->save();
    Projects::inMesh($this->new, '100.64.0.2');
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now()])->save();
});

/** Both servers can use Storage, and the app keeps its data on an extra disk of the old one. */
function onExtraDisk(): Storage
{
    Storages::enable(test()->old);
    Storages::enable(test()->new);
    $disk = Storages::ready(test()->old, 'old-disk');
    putOn(test()->volume, $disk);

    return $disk;
}

function putOn(Volume $volume, Storage $storage): void
{
    $volume->forceFill(['storage_id' => $storage->id, 'docker_name' => Volume::freshDockerName()])->save();
}

function backedUpApp(int $volumes = 1): void
{
    resolve(StartServiceBackup::class)->handle(test()->files->refresh(), BackupReason::Manual, test()->owner, AuditActor::system());

    foreach (range(1, $volumes) as $i) {
        $task = DaemonTask::query()->where('type', DaemonTaskType::Backup->value)->where('status', 'pending')->orderBy('id')->firstOrFail();
        BackupRun::query()->where('daemon_task_id', $task->id)->update(['status' => 'succeeded', 'snapshot_id' => str_repeat((string) $i, 64), 'size_bytes' => 5_000_000, 'live_bytes' => 5_000_000, 'finished_at' => now()]);
        $task->delete();
    }
}

function gone(): void
{
    test()->old->refresh()->transitionTo(ServerStatus::Offline);
}

/** @param array<string, mixed> $data */
function replaceOld(array $data = [])
{
    return test()->actingAs(test()->owner)->post(route('servers.replace.store', test()->old), ['replacement' => test()->new->public_id, 'restore' => [test()->files->public_id], ...$data]);
}

/** @param array<string, mixed> $data */
function step(string $route = 'servers.replace.storage-step', array $data = [])
{
    return test()->actingAs(test()->owner)->postJson(route($route, test()->old), ['target' => test()->new->public_id, ...$data]);
}

it('changes nothing for servers without another storage', function (): void {
    backedUpApp();
    step('servers.move.storage-step')->assertOk()->assertJsonPath('shown', false);
    gone();
    step()->assertOk()->assertJsonPath('shown', false);

    replaceOld()->assertSessionHasNoErrors()->assertRedirect();
    $this->volume->refresh();
    expect($this->volume->server_id)->toBe($this->new->id)->and($this->volume->storage_id)->toBeNull()->and($this->volume->docker_name)->toBeNull()
        ->and(Projects::nodeState($this->new)['volumes'][0])->not->toHaveKey('storage')
        ->and(Projects::nodeState($this->new))->not->toHaveKey('storages')
        ->and(VolumeCopy::query()->count())->toBe(0);
});

it('shows a row per old place with a suggestion', function (): void {
    onExtraDisk();
    backedUpApp();
    gone();
    $fast = Storages::ready($this->new, 'new-disk');

    step()->assertOk()
        ->assertJsonPath('shown', true)
        ->assertJsonPath('server', 'new-box')
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.name', 'old-disk')
        ->assertJsonPath('rows.0.type', 'disk')
        ->assertJsonPath('rows.0.services.0.volumes', [$this->volume->public_id])
        ->assertJsonPath('rows.0.services.0.bytes', 5_000_000)
        // The most room for files.
        ->assertJsonPath('rows.0.services.0.place', $fast->public_id)
        ->assertJsonPath('canLeaveOut', true)
        ->assertJsonPath('canAddStorage', true)
        ->assertJsonPath('ok', true);
    step(data: ['places' => [$this->volume->public_id => 'later']])->assertJsonPath('rows.0.services.0.place', 'later')->assertJsonPath('ok', true);
    step(data: ['places' => [$this->volume->public_id => '/mnt/data']])->assertJsonValidationErrors('places.'.$this->volume->public_id);
});

it('only lets people who may replace or move the server see the step', function (): void {
    onExtraDisk();
    $developer = memberOf($this->team, TeamRole::Developer);
    $this->actingAs($developer)->postJson(route('servers.replace.storage-step', $this->old), ['target' => $this->new->public_id])->assertForbidden();
    $this->actingAs($developer)->postJson(route('servers.move.storage-step', $this->old), ['target' => $this->new->public_id])->assertForbidden();
    $this->actingAs($developer)->post(route('servers.replace.left-out', $this->old))->assertForbidden();
    [$foreign] = Projects::server(Team::factory()->create());
    $this->actingAs($this->owner)->postJson(route('servers.replace.storage-step', $this->old), ['target' => $foreign->public_id])->assertStatus(422);
    $this->actingAs($this->owner)->postJson(route('servers.replace.storage-step', $foreign), ['target' => $this->new->public_id])->assertStatus(404);
});

it('restores to the picked storage of the new server under a new name', function (): void {
    $disk = onExtraDisk();
    backedUpApp();
    gone();
    $target = Storages::ready($this->new, 'new-disk');
    $before = $this->volume->dockerName();
    replaceOld(['places' => [$this->volume->public_id => $target->public_id]])->assertSessionHasNoErrors();

    $this->volume->refresh();
    $run = RestoreRun::query()->sole();
    expect($this->volume->server_id)->toBe($this->new->id)->and($this->volume->storage_id)->toBe($target->id)
        ->and($this->volume->dockerName())->not->toBe($before)
        ->and($run->expected_bytes)->toBe(5_000_000)->and($run->status)->toBe(RestoreRunStatus::WaitingForTarget)
        // The old disk stays with the old server.
        ->and($disk->refresh()->owner_server_id)->toBe($this->old->id)
        ->and(StorageServer::query()->where('storage_id', $disk->id)->sole()->server_id)->toBe($this->old->id)
        ->and(StorageServer::query()->where('storage_id', $disk->id)->sole()->state->value)->toBe('missing')
        ->and(VolumeCopy::query()->count())->toBe(0);
    // Nothing is in the way of forgetting it.
    resolve(DetachStorage::class)->handle($disk, AuditActor::system());
    expect($disk->refresh()->status->value)->toBe('detached');
});

it('restores to the built-in disk of the new server under a new name', function (): void {
    onExtraDisk();
    backedUpApp();
    gone();
    $before = $this->volume->dockerName();
    replaceOld(['places' => [$this->volume->public_id => 'own']])->assertSessionHasNoErrors();
    $this->volume->refresh();
    expect($this->volume->server_id)->toBe($this->new->id)->and($this->volume->storage_id)->toBeNull()
        ->and($this->volume->docker_name)->not->toBeNull()->and($this->volume->dockerName())->not->toBe($before);

    Projects::report($this->new);
    Projects::report($this->new);
    resolve(RunBackupTick::class)->handle();
    expect(RestoreRun::query()->sole()->status)->toBe(RestoreRunStatus::Restoring);
});

it('leaves a service out and brings it back later', function (): void {
    $disk = onExtraDisk();
    backedUpApp();
    gone();
    $before = $this->volume->dockerName();
    replaceOld(['places' => [$this->volume->public_id => 'later']])->assertSessionHasNoErrors();

    $this->volume->refresh();
    $replacement = ServerReplacement::query()->sole();
    expect($this->volume->server_id)->toBe($this->old->id)->and($this->volume->storage_id)->toBe($disk->id)->and($this->volume->dockerName())->toBe($before)
        ->and(RestoreRun::query()->count())->toBe(0)
        ->and(Placement::query()->where('service_instance_id', $this->files->id)->exists())->toBeFalse()
        ->and(Projects::nodeState($this->new)['workloads'] ?? [])->toBe([])
        ->and($replacement->services->items()[0]->status->value)->toBe('left_out')
        ->and($replacement->status->value)->toBe('completed')
        ->and($this->old->refresh()->status)->toBe(ServerStatus::Revoked);

    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))->assertInertia(fn ($page) => $page->has('leftOut', 1));
    step()->assertJsonPath('rows.0.services.0.place', 'own');
    // Everything left out again starts nothing.
    $this->actingAs($this->owner)->post(route('servers.replace.left-out', $this->old), ['places' => [$this->volume->public_id => 'later']])->assertSessionHasErrors('places');
    $this->actingAs($this->owner)->post(route('servers.replace.left-out', $this->old), ['places' => [$this->volume->public_id => 'own']])->assertSessionHasNoErrors();
    $this->volume->refresh();
    expect($this->volume->server_id)->toBe($this->new->id)->and($this->volume->storage_id)->toBeNull()
        ->and(RestoreRun::query()->count())->toBe(1)
        ->and(Placement::query()->where('service_instance_id', $this->files->id)->where('server_id', $this->new->id)->exists())->toBeTrue();
    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))->assertInertia(fn ($page) => $page->has('leftOut', 0));
});

it('places a service with data on both disks volume by volume, and leaves it out as a whole', function (): void {
    onExtraDisk();
    resolve(AddServiceVolume::class)->handle($this->files, new AddVolumeData('/data/cache'), AuditActor::system());
    $own = Volume::query()->where('service_instance_id', $this->files->id)->whereKeyNot($this->volume->id)->sole();
    $own->forceFill(['server_id' => $this->old->id])->save();
    backedUpApp(2);
    gone();
    $target = Storages::ready($this->new, 'new-disk');
    $ownBefore = $own->dockerName();
    $extraBefore = $this->volume->dockerName();

    step()->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.name', 'old-disk')->assertJsonPath('rows.1.key', 'own')->assertJsonPath('rows.1.services.0.volumes', [$own->public_id])->assertJsonPath('rows.1.services.0.place', 'own');
    // One of the two left out: neither moves.
    step(data: ['places' => [$this->volume->public_id => 'later']])->assertJsonPath('rows.0.services.0.place', 'later')->assertJsonPath('rows.1.services.0.place', 'later');

    replaceOld(['places' => [$this->volume->public_id => $target->public_id, $own->public_id => 'own']])->assertSessionHasNoErrors();
    expect($own->refresh()->dockerName())->toBe($ownBefore)->and($own->server_id)->toBe($this->new->id)->and($own->storage_id)->toBeNull()
        ->and($this->volume->refresh()->dockerName())->not->toBe($extraBefore)->and($this->volume->storage_id)->toBe($target->id)->and($this->volume->server_id)->toBe($this->new->id)
        ->and(RestoreRun::query()->count())->toBe(2);
});

it('keeps both volumes of a left out service with the old server', function (): void {
    $disk = onExtraDisk();
    resolve(AddServiceVolume::class)->handle($this->files, new AddVolumeData('/data/cache'), AuditActor::system());
    $own = Volume::query()->where('service_instance_id', $this->files->id)->whereKeyNot($this->volume->id)->sole();
    $own->forceFill(['server_id' => $this->old->id])->save();
    gone();
    replaceOld(['places' => [$this->volume->public_id => 'later', $own->public_id => 'own'], 'restore' => []])->assertSessionHasNoErrors();
    expect($own->refresh()->server_id)->toBe($this->old->id)->and($this->volume->refresh()->server_id)->toBe($this->old->id)->and($this->volume->storage_id)->toBe($disk->id);
});

it('refuses to replace when the data doesn’t fit, before anything changes', function (): void {
    onExtraDisk();
    backedUpApp();
    gone();
    $small = Storages::ready($this->new, 'small', 1000, 1);
    BackupRun::query()->update(['live_bytes' => 50_000_000_000]);
    replaceOld(['places' => [$this->volume->public_id => $small->public_id]])->assertSessionHasErrors('places');
    expect($this->old->refresh()->status)->toBe(ServerStatus::Offline)->and(ServerReplacement::query()->count())->toBe(0);
    step(data: ['places' => [$this->volume->public_id => $small->public_id]])->assertJsonPath('ok', false)->assertJsonPath('rows.0.services.0.refusal', fn (?string $text): bool => str_contains((string) $text, 'Needs'));
});

it('shows the step without any storage when the new server has no room', function (): void {
    backedUpApp();
    BackupRun::query()->update(['live_bytes' => 500_000_000_000]);
    Storages::enable($this->new, 100_000, 50_000);
    gone();
    step()->assertJsonPath('shown', true)->assertJsonPath('ok', false);
    replaceOld()->assertSessionHasErrors('places');
    replaceOld(['places' => [$this->volume->public_id => 'later']])->assertSessionHasNoErrors();
});

/** Starts the move and brings the app to where it is copied onto the target. */
function moveTo(?Storage $target): ServerMoveItem
{
    $test = test();
    // Through the dashboard's disk: the servers don't stream (ServerStreamMoveTest does).
    $test->new->forceFill(['daemon_features' => array_values(array_diff($test->new->daemon_features ?? [], [DaemonFeature::StreamTransfer->value]))])->save();
    $test->actingAs($test->owner)->post(route('servers.move.store', $test->old), ['target' => $test->new->public_id, 'confirmation' => 'old-box', 'places' => [$test->volume->public_id => $target instanceof Storage ? $target->public_id : 'own']])->assertSessionHasNoErrors();
    $item = ServerMoveItem::query()->sole();
    copyOff($item);

    return $item->refresh();
}

function copyOff(ServerMoveItem $item): void
{
    $test = test();
    resolve(AdvanceServerMoves::class)->handle();
    Projects::loadsImages($test->new);
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Stopping);
    Projects::report($test->old, phases: Placement::query()->where('service_instance_id', $test->files->id)->pluck('workload_id')->mapWithKeys(fn (string $id): array => [$id => 'exited'])->all());
    resolve(AdvanceServerMoves::class)->handle();
    $task = VolumeServices::lease($test->old, DaemonTaskType::VolumeExport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    $tar = str_repeat('t', 4096);
    Transfers::daemon($test->old)->send($test->target, 'PUT', "/daemon/v1/transfers/{$spec['transfer']['id']}/chunks/0", $tar, ['Content-Type' => 'application/octet-stream'])->assertNoContent();
    VolumeServices::finish($test->old, $task, 'succeeded', ['dataExport' => ['format' => 'tar', 'compressed' => true, 'sizeBytes' => 4096, 'chunks' => 1, 'sha256' => Transfers::digest($tar), 'durationMs' => 10]]);
    resolve(AdvanceServerMoves::class)->handle();
}

it('moves a server’s data to the picked storage and leaves an old copy behind', function (): void {
    $disk = onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $target = Storages::ready($this->new, 'new-disk');
    $before = $this->volume->dockerName();
    $item = moveTo($target);

    $this->volume->refresh();
    expect($item->status)->toBe(MoveItemStatus::Preparing)
        ->and($this->volume->server_id)->toBe($this->new->id)->and($this->volume->storage_id)->toBe($target->id)->and($this->volume->dockerName())->not->toBe($before)
        ->and($item->places->items()[0]->fromName)->toBe($before)->and($item->places->items()[0]->fromStorage)->toBe($disk->id);
    expect(fn () => resolve(StorageUse::class)->assertUnused($target, 'remove'))->toThrow(DomainRuleViolation::class);

    $item->forceFill(['status' => MoveItemStatus::Importing->value, 'transfers' => []])->saveQuietly();
    resolve(AdvanceServerMoves::class)->handle();
    foreach (range(1, 4) as $ignored) {
        // The edge on the old server switches the traffic.
        Projects::report($this->new);
        Projects::report($this->old);
        resolve(AdvanceServerMoves::class)->handle();
    }

    expect($item->refresh()->status)->toBe(MoveItemStatus::Done);
    $copy = VolumeCopy::query()->sole();
    expect($copy->docker_name)->toBe($before)->and($copy->storage_id)->toBe($disk->id)->and($copy->server_id)->toBe($this->old->id)->and($copy->status->value)->toBe('kept')->and($copy->reason->value)->toBe('moved');
});

it('puts the data back on its old storage when the move fails, and starts over on a retry', function (): void {
    $disk = onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $target = Storages::ready($this->new, 'new-disk');
    $before = $this->volume->dockerName();
    $item = moveTo($target);
    $half = $this->volume->refresh()->dockerName();
    $item->forceFill(['cutover_at' => now()->subHour()])->save();
    resolve(AdvanceServerMoves::class)->handle();

    $this->volume->refresh();
    expect($this->volume->server_id)->toBe($this->old->id)->and($this->volume->storage_id)->toBe($disk->id)->and($this->volume->dockerName())->toBe($before);
    $copy = VolumeCopy::query()->sole();
    expect($copy->docker_name)->toBe($half)->and($copy->reason->value)->toBe('unfinished')->and($copy->status->value)->toBe('requested')->and($copy->storage_id)->toBe($target->id);

    foreach (range(1, 4) as $ignored) {
        Projects::report($this->old);
        Projects::report($this->new);
        resolve(AdvanceServerMoves::class)->handle();
    }

    expect($item->refresh()->status)->toBe(MoveItemStatus::Failed);
    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->old, $item->move->public_id, $item->public_id]))->assertRedirect();
    copyOff($item);
    expect($this->volume->refresh()->storage_id)->toBe($target->id)->and($this->volume->dockerName())->not->toBe($half);
});

it('doesn’t stop a service while its new storage is missing', function (): void {
    onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $target = Storages::ready($this->new, 'new-disk');
    $this->old->refresh();
    $move = resolve(StartServerMove::class);
    // The disk goes between the choice and this service's turn.
    ServerMoveItem::creating(fn () => StorageServer::query()->where('storage_id', $target->id)->update(['state' => 'missing']));
    $move->handle($this->old, $this->new, false, $this->owner, AuditActor::system(), confirmation: 'old-box', places: [$this->volume->public_id => $target->public_id]);
    Projects::loadsImages($this->new);
    resolve(AdvanceServerMoves::class)->handle();
    $item = ServerMoveItem::query()->sole();
    expect($item->status)->toBe(MoveItemStatus::Failed)->and($item->message)->toContain('new-disk isn’t available on new-box')->and($item->stopped_at)->toBeNull();
});

it('leaves a service on the old server when the move leaves it out', function (): void {
    $disk = onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $this->actingAs($this->owner)->post(route('servers.move.store', $this->old), ['target' => $this->new->public_id, 'confirmation' => 'old-box', 'places' => [$this->volume->public_id => 'later']])->assertSessionHasNoErrors();
    expect(ServerMoveItem::query()->count())->toBe(0)->and($this->volume->refresh()->storage_id)->toBe($disk->id)->and($this->volume->server_id)->toBe($this->old->id)
        ->and(Placement::query()->where('service_instance_id', $this->files->id)->where('server_id', $this->old->id)->exists())->toBeTrue();
    expect(fn () => resolve(StartServerMove::class)->handle($this->old, $this->new, false, $this->owner, AuditActor::system(), controlPlane: true, places: [$this->volume->public_id => 'later']))->toThrow(DomainRuleViolation::class);
});

it('doesn’t move a service to another storage while its server moves', function (): void {
    onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    Storages::ready($this->old, 'second');
    $this->actingAs($this->owner)->post(route('servers.move.store', $this->old), ['target' => $this->new->public_id, 'confirmation' => 'old-box', 'places' => [$this->volume->public_id => 'own']])->assertSessionHasNoErrors();
    $busy = resolve(StorageMovePlan::class)->busy(ServiceInstance::query()->findOrFail($this->files->id));
    expect($busy)->toBeInstanceOf(Refusal::class)->and($busy?->message)->toContain('part of moving old-box');
});

it('asks the same in the recovery checklist and the control-plane move, for people who run launchroom', function (): void {
    $this->owner->forceFill(['is_instance_owner' => true])->save();
    onExtraDisk();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $storage = Storages::ready($this->new, 'new-disk');
    $this->old->refresh()->forceFill(['is_control_plane' => false])->save();
    $this->new->refresh()->forceFill(['is_control_plane' => true])->save();
    $this->actingAs($this->owner)->postJson(route('recovery.storage-step'))->assertStatus(409);
    RecoveryMode::enter($this->old);
    $this->actingAs(memberOf($this->team, TeamRole::Admin))->postJson(route('recovery.storage-step'))->assertForbidden();
    $this->postJson(route('move.storage-step'))->assertForbidden();
    $this->actingAs($this->owner)->postJson(route('recovery.storage-step'), ['places' => [$this->volume->public_id => $storage->public_id]])
        ->assertOk()->assertJsonPath('shown', true)->assertJsonPath('canLeaveOut', true)->assertJsonPath('rows.0.services.0.place', $storage->public_id);

    $this->post(route('recovery.replace'), ['places' => [$this->volume->public_id => $storage->public_id]])->assertSessionHasNoErrors();
    expect($this->volume->refresh()->storage_id)->toBe($storage->id)->and($this->volume->server_id)->toBe($this->new->id);
});

it('brings a disk along with a server move instead of copying it', function (): void {
    $disk = onExtraDisk();
    step('servers.move.storage-step')->assertJsonPath('rows.0.canBring', true)->assertJsonPath('rows.0.services.0.place', fn ($place): bool => $place !== 'bring');
    step('servers.move.storage-step', ['places' => [$this->volume->public_id => 'bring']])->assertJsonPath('rows.0.services.0.place', 'bring')->assertJsonPath('ok', true);
    $this->actingAs($this->owner)->post(route('servers.move.store', $this->old), ['target' => $this->new->public_id, 'confirmation' => 'old-box', 'places' => [$this->volume->public_id => 'bring']])->assertSessionHasNoErrors();

    $parent = ServerMove::query()->where('scope', 'server')->sole();
    $child = $parent->children()->sole();
    expect($child->storage_id)->toBe($disk->id)->and($child->takeover_confirmed_at)->toBeNull()
        ->and($parent->items()->where('service_instance_id', $this->files->id)->exists())->toBeFalse()
        ->and($child->items()->sole()->service_instance_id)->toBe($this->files->id);
    resolve(AdvanceServerMoves::class)->handle();
    // The old server isn't done before the disk is there.
    expect($parent->refresh()->status->value)->toBe('running');

    $this->actingAs($this->owner)->post(route('servers.move.cancel', [$this->old, $parent]))->assertSessionHasNoErrors();
    resolve(AdvanceServerMoves::class)->handle();
    resolve(AdvanceServerMoves::class)->handle();
    expect($child->refresh()->status->value)->toBe('cancelled')->and($parent->refresh()->status->value)->toBe('cancelled');
});

it('brings the disk of a dead server to its replacement only after someone says it is off', function (): void {
    $disk = onExtraDisk();
    gone();
    $places = [$this->volume->public_id => 'bring'];
    replaceOld(['places' => $places])->assertSessionHasErrors('sourceOff');
    expect(ServerMove::query()->count())->toBe(0)->and($this->old->refresh()->status)->toBe(ServerStatus::Offline);

    replaceOld(['places' => $places, 'sourceOff' => true])->assertSessionHasNoErrors();
    $move = ServerMove::query()->sole();
    expect($move->storage_id)->toBe($disk->id)->and($move->target_server_id)->toBe($this->new->id)->and($move->takeover_confirmed_by)->toBe($this->owner->id)
        // Its record stays with the old server until the disk is there.
        ->and($this->volume->refresh()->server_id)->toBe($this->old->id)->and($disk->refresh()->owner_server_id)->toBe($this->old->id);
});
