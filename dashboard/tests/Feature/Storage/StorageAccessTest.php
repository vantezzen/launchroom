<?php

declare(strict_types=1);

use App\Enums\DaemonTaskStatus;
use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageStatus;
use App\Enums\Storage\StorageUnavailable;
use App\Enums\Storage\VolumeCopyRefusal;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\TeamRole;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\DaemonTask;
use App\Models\Storage\StorageMove;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Services\Volumes\VolumeRetirements;
use App\Support\Storage\StorageWords;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Who may do what with storage, across teams too, and the parts that keep
| old copies apart from the data (D170, contract §2.3, §9, §11).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Queue::fake([AdvanceStorageMovesJob::class]);
    $this->team = Team::factory()->create();
    [$this->server, $keypair] = Storages::server($this->team);
    [, , , $this->instance] = VolumeServices::runningApp($this->team, $this->server, $keypair);
    Storages::enable($this->server);
    $this->volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->volume->forceFill(['size_bytes' => 5_000_000])->save();
    $this->storage = Storages::ready($this->server, 'fast-disk');
    $this->copy = function (): VolumeCopy {
        $copy = new VolumeCopy;
        $copy->forceFill([
            'team_id' => $this->team->id, 'server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'volume_id' => $this->volume->id, 'volume_public_id' => $this->volume->public_id,
            'service_public_id' => $this->instance->service->public_id, 'environment_public_id' => $this->instance->environment->public_id,
            'docker_name' => Volume::freshDockerName(), 'label' => 'uploads in Shop / production', 'size_bytes' => 100, 'reason' => 'moved',
        ])->save();

        return $copy->refresh();
    };
});

it('lets people do what their role allows', function (TeamRole $role, bool $manage): void {
    $this->actingAs(memberOf($this->team, $role));
    $copy = ($this->copy)();
    $expect = static fn ($response) => $manage ? expect($response->status())->toBeLessThan(400) : $response->assertForbidden();

    $this->get(route('storage.index'))->assertOk()->assertInertia(fn ($page) => $page->component('storage/index')->where('page.can.manage', $manage)->where('page.can.move', $manage));
    $this->get(route('storage.show', $this->storage))->assertOk();
    $this->getJson(route('storage.choices', ['kind' => 'database']))->assertOk()->assertJsonPath('0.id', $this->storage->public_id);
    $expect($this->getJson(route('services.storage-plan', $this->instance)));
    $expect($this->patch(route('storage.update', $this->storage), ['name' => 'renamed']));
    $expect($this->post(route('storage.test', $this->storage)));
    $expect($this->post(route('servers.storage.store', $this->server), ['action' => 'format', 'name' => 'x', 'found' => ['kind' => 'disk', 'device' => '8:16']]));
    $expect($this->delete(route('storage.copies.destroy', $copy)));
    $expect($this->post(route('storage.confirm-shared', $this->storage)));
    DaemonTask::query()->update(['status' => DaemonTaskStatus::Cancelled->value]);
    $expect($this->post(route('services.storage-move.store', $this->instance), ['storage' => $this->storage->public_id]));
    expect(StorageMove::query()->count())->toBe($manage ? 1 : 0)->and($copy->refresh()->status->value)->toBe($manage ? 'requested' : 'kept');

    if ($manage) {
        $move = StorageMove::query()->sole();
        $this->post(route('services.storage-move.confirm', [$this->instance, $move]))->assertRedirect();
        expect($move->refresh()->downtime_confirmed_at)->toBeNull();
        $this->post(route('services.storage-move.cancel', [$this->instance, $move]))->assertRedirect();
        expect(StorageMove::query()->sole()->cancel_requested_at)->not->toBeNull();
    }

    $expect($this->post(route('storage.detach', $this->storage)));
    $expect($this->delete(route('storage.destroy', $this->storage)));
})->with([[TeamRole::Owner, true], [TeamRole::Admin, true], [TeamRole::Developer, false], [TeamRole::Viewer, false]]);

it('hides everything from another team', function (): void {
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner));
    $copy = ($this->copy)();

    $this->get(route('storage.show', $this->storage))->assertNotFound();
    $this->patch(route('storage.update', $this->storage), ['name' => 'x'])->assertNotFound();
    $this->post(route('storage.test', $this->storage))->assertNotFound();
    $this->delete(route('storage.destroy', $this->storage))->assertNotFound();
    $this->delete(route('storage.copies.destroy', $copy))->assertNotFound();
    $this->post(route('servers.storage.store', $this->server), ['action' => 'create', 'name' => 'x', 'found' => ['kind' => 'disk']])->assertNotFound();
    $this->getJson(route('services.storage-plan', $this->instance))->assertNotFound();
    $this->post(route('services.storage-move.store', $this->instance), ['storage' => 'own'])->assertNotFound();
    $this->get(route('storage.index'))->assertInertia(fn ($page) => $page->component('storage/index')->where('page.storages', [])->where('page.servers', []));
    $this->getJson(route('storage.choices', ['kind' => 'database']))->assertExactJson([]);
});

it('shows the plan for a move', function (): void {
    $this->actingAs(memberOf($this->team, TeamRole::Owner))->getJson(route('services.storage-plan', $this->instance))->assertOk()
        ->assertJsonPath('blocked', null)
        ->assertJsonPath('data.0.key', 'own')
        ->assertJsonPath('targets.0.current', true)
        ->assertJsonPath('targets.1.place.name', 'fast-disk')
        ->assertJsonPath('targets.1.refusal', null)
        ->assertJsonPath('targets.1.suggested', true);
});

it('plans and moves only the data someone picked', function (): void {
    $this->actingAs(memberOf($this->team, TeamRole::Owner));
    $second = Volume::query()->create(['team_id' => $this->team->id, 'service_instance_id' => $this->instance->id, 'server_id' => $this->server->id, 'mount_path' => '/cache']);
    $second->forceFill(['size_bytes' => 2_000_000_000_000])->save();
    $plan = fn (?array $volumes) => $this->getJson(route('services.storage-plan', [$this->instance, ...($volumes === null ? [] : ['volumes' => $volumes])]))->assertOk()->assertJsonCount(2, 'data');

    // Together they don't fit, alone the small one does.
    expect($plan(null)->json('targets.1.refusal'))->toContain('Free up space')
        ->and($plan([$this->volume->public_id])->json('targets.1.refusal'))->toBeNull()
        ->and($plan([$this->volume->public_id])->json('copySeconds'))->toBe(5);
    $this->getJson(route('services.storage-plan', [$this->instance, 'volumes' => ['../x']]))->assertStatus(422);

    $this->post(route('services.storage-move.store', $this->instance), ['storage' => $this->storage->public_id, 'volumes' => [$this->volume->public_id]])->assertSessionHasNoErrors();
    expect(StorageMove::query()->sole()->volumes()->pluck('volume_id')->all())->toBe([$this->volume->id]);
});

it('deletes an old copy by its name and keeps the volume', function (): void {
    $copy = ($this->copy)();
    $copy->transitionTo(VolumeCopyStatus::Requested);
    $retirements = resolve(VolumeRetirements::class);
    [$deletion] = $retirements->deletions($this->server, [$this->volume->public_id, $this->volume->dockerName()]);
    expect($deletion->name)->toBe($copy->docker_name)->and($deletion->copy)->toBeTrue()->and($deletion->id)->toBe($this->volume->public_id);

    // An outcome for the volume's own name isn't the copy's.
    $retirements->recordOutcomes($this->server, [['id' => $this->volume->public_id, 'name' => $this->volume->dockerName(), 'outcome' => 'deleted']]);
    expect($copy->refresh()->status)->toBe(VolumeCopyStatus::Requested);
    $retirements->recordOutcomes($this->server, [['id' => $this->volume->public_id, 'name' => $copy->docker_name, 'outcome' => 'deleted']]);
    expect($copy->refresh()->status)->toBe(VolumeCopyStatus::Deleted)->and($this->volume->refresh()->removed_at)->toBeNull();
});

it('has a way through every status and none out of the last', function (string $enum, array $ends): void {
    foreach ($enum::cases() as $case) {
        $next = array_filter($enum::cases(), static fn ($to): bool => $case->canTransitionTo($to));
        expect($next === [])->toBe(in_array($case, $ends, true), $case->value);
    }
})->with([
    [StorageMoveStatus::class, [StorageMoveStatus::Succeeded, StorageMoveStatus::Cancelled, StorageMoveStatus::Failed, StorageMoveStatus::RolledBack]],
    [StorageStatus::class, [StorageStatus::Removed]],
    [VolumeCopyStatus::class, [VolumeCopyStatus::Deleted]],
]);

it('has words for everything a server can say', function (): void {
    $words = [
        ...array_map(static fn (StorageUnavailable $case): string => StorageWords::unavailableHint('server-1', $case), StorageUnavailable::cases()),
        ...array_map(StorageWords::blocked(...), StorageBlock::cases()),
        ...array_map(StorageWords::setupRefusal(...), StorageSetupRefusal::cases()),
        ...array_map(static fn (VolumeCopyRefusal $case): string => StorageWords::copyRefusal($case, 'own disk', 'fast-disk'), VolumeCopyRefusal::cases()),
        ...array_map(static fn (StoragePlanRefusal $case): string => StorageWords::planRefusal($case, 'fast-disk', 'server-1', 10, 5), StoragePlanRefusal::cases()),
        ...array_map(StorageWords::planWarning(...), StoragePlanWarning::cases()),
        ...array_map(static fn (StorageState $case): string => $case === StorageState::Ready ? 'ok' : StorageWords::state($case, 'fast-disk', 'server-1').StorageWords::stateHint($case, 'server-1'), StorageState::cases()),
    ];

    foreach ($words as $sentence) {
        expect($sentence)->not->toBeEmpty()->not->toMatch('/—|·|\bvolumes?\b|\bagent\b|daemon|\b(just|easy|easily|simple|simply|very|really|quick|quickly)\b/i');
    }
});
