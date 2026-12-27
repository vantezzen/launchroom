<?php

declare(strict_types=1);

use App\Actions\Backups\AdvanceRestores;
use App\Actions\Backups\StartRestore;
use App\Actions\Backups\StartServiceBackup;
use App\Data\Audit\AuditActor;
use App\Data\Backups\RestorePlanQuery;
use App\Data\Protocol\V1\VolumeSpec;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\Backups\RestorePlans;
use App\Services\NodeStates\NodeStateContent;
use App\Services\Storage\StorageUse;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Restores and Storage (D170, contract §10): the size is known before
| anything is stopped, and the data can go to another disk.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    [$this->team, $this->server, , $this->instance] = VolumeServices::runningApp();
    $this->volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->user = memberOf($this->team, TeamRole::Owner);
    $this->instance->load('service', 'environment.project');
    Backups::destination($this->team, $this->user);
    resolve(StartServiceBackup::class)->handle($this->instance, BackupReason::Manual, $this->user, AuditActor::system());
    VolumeServices::backedUp($this->server, str_repeat('a', 64));
    $this->run = BackupRun::query()->sole();
    $this->run->forceFill(['live_bytes' => 5_000_000])->save();
    Storages::enable($this->server);
    $this->before = $this->volume->dockerName();
});

function restoreInto(?string $storage = null, bool $confirmed = false): RestoreRun
{
    return resolve(StartRestore::class)->handle(test()->instance, test()->run->snapshot_id, RestoreMode::InPlace, test()->instance->service->slug, test()->user, AuditActor::system(), storage: $storage, confirmed: $confirmed);
}

function safetyBackupDone(RestoreRun $run): void
{
    BackupRun::query()->whereKey($run->safety_backup_run_id)->update(['status' => BackupRunStatus::Succeeded->value, 'snapshot_id' => str_repeat('b', 64), 'finished_at' => now()]);
}

function advanceRestores(): void
{
    resolve(AdvanceRestores::class)->handle();
}

it('puts the data on another storage and keeps the old location', function (): void {
    $storage = Storages::ready($this->server, 'fast-disk');
    $run = restoreInto($storage->public_id);
    expect($run->storage_choice)->toBe($storage->public_id)->and($run->status)->toBe(RestoreRunStatus::WaitingForSafetyBackup);
    expect(fn () => resolve(StorageUse::class)->assertUnused($storage, 'remove'))->toThrow(DomainRuleViolation::class, 'being restored to it');

    safetyBackupDone($run);
    advanceRestores();
    // Held, and still on the old place while it stops.
    expect($run->refresh()->status)->toBe(RestoreRunStatus::Restoring)
        ->and($this->volume->refresh()->dockerName())->toBe($this->before)
        ->and(Projects::nodeState($this->server)['workloads'])->toBe([])
        ->and(array_column(Projects::nodeState($this->server)['volumes'], 'id'))->toContain($this->volume->public_id);

    Placement::query()->update(['phase' => 'exited', 'updated_at' => now()]);
    advanceRestores();
    $this->volume->refresh();
    $copy = VolumeCopy::query()->sole();
    expect($this->volume->storage_id)->toBe($storage->id)->and($this->volume->dockerName())->not->toBe($this->before)
        ->and($copy->docker_name)->toBe($this->before)->and($copy->reason->value)->toBe('restored')->and($copy->status->value)->toBe('kept')
        ->and($run->refresh()->daemon_task_id)->toBeNull();

    // Not before the server has the new place.
    $this->server->forceFill(['observed_version' => $run->switched_version - 1])->save();
    advanceRestores();
    expect($run->refresh()->daemon_task_id)->toBeNull();
    $this->server->forceFill(['observed_version' => $run->switched_version])->save();
    advanceRestores();
    $task = DaemonTask::query()->findOrFail($run->refresh()->daemon_task_id);

    Storages::finish($task, 'succeeded', ['restore' => ['sizeBytes' => 1000, 'durationMs' => 9]]);
    expect($run->refresh()->status)->toBe(RestoreRunStatus::Succeeded)
        ->and($this->volume->refresh()->storage_id)->toBe($storage->id)
        ->and(Projects::nodeState($this->server)['workloads'])->not->toBe([]);
});

it('goes back to the old location when the restore fails after the switch', function (): void {
    $run = restoreInto(Storages::ready($this->server)->public_id);
    safetyBackupDone($run);
    advanceRestores();
    Placement::query()->update(['phase' => 'exited', 'updated_at' => now()]);
    advanceRestores();
    $new = $this->volume->refresh()->dockerName();
    $this->server->forceFill(['observed_version' => $run->refresh()->switched_version])->save();
    advanceRestores();
    Storages::finish(DaemonTask::query()->findOrFail($run->refresh()->daemon_task_id), 'failed', ['error' => 'disk error']);

    expect($run->refresh()->status)->toBe(RestoreRunStatus::Failed)
        ->and($this->volume->refresh()->dockerName())->toBe($this->before)->and($this->volume->storage_id)->toBeNull();
    $copy = VolumeCopy::query()->sole();
    expect($copy->docker_name)->toBe($new)->and($copy->reason->value)->toBe('unfinished')->and($copy->status->value)->toBe('requested');
});

it('refuses before anything is backed up when the data doesn’t fit', function (): void {
    $small = Storages::ready($this->server, 'small', 10_000, 1_000);
    $this->run->forceFill(['live_bytes' => 5_000_000_000])->save();
    $runs = BackupRun::query()->count();
    expect(fn (): RestoreRun => restoreInto($small->public_id))->toThrow(DomainRuleViolation::class, 'Needs')
        ->and(BackupRun::query()->count())->toBe($runs)->and(RestoreRun::query()->count())->toBe(0);
});

it('refuses to replace data when nothing says how big the backup is', function (): void {
    $this->run->forceFill(['live_bytes' => null, 'size_bytes' => null])->save();
    expect(fn (): RestoreRun => restoreInto())->toThrow(DomainRuleViolation::class, 'Nothing says how big');
});

it('restores without the disk the data was on', function (): void {
    $old = Storages::ready($this->server, 'old');
    $other = Storages::ready($this->server, 'other');
    $this->volume->forceFill(['storage_id' => $old->id, 'docker_name' => Volume::freshDockerName()])->save();
    Storages::seen($old, $this->server, 'missing');

    $plan = resolve(RestorePlans::class)->for($this->instance->refresh(), new RestorePlanQuery(RestoreMode::InPlace, $this->run->snapshot_id), $this->user);
    expect($plan->lost)->toBe('old')->and($plan->suggested)->not->toBeNull()->not->toBe($old->public_id)->and($plan->canAddStorage)->toBeTrue();
    expect(fn (): RestoreRun => restoreInto())->toThrow(DomainRuleViolation::class, 'isn’t connected');

    // Nothing can be backed up first.
    $run = restoreInto($other->public_id);
    expect($run->safety_backup_run_id)->toBeNull()->and($run->status)->toBe(RestoreRunStatus::WaitingForTarget);
    Placement::query()->update(['phase' => 'pending', 'updated_at' => now()]);
    advanceRestores();
    advanceRestores();
    expect($this->volume->refresh()->storage_id)->toBe($other->id);
});

it('restores a new service onto a storage', function (): void {
    $storage = Storages::ready($this->server, 'fast-disk');
    $run = resolve(StartRestore::class)->handle($this->instance, $this->run->snapshot_id, RestoreMode::NewService, null, $this->user, AuditActor::system(), storage: $storage->public_id);
    expect(Volume::query()->findOrFail($run->volume_id)->storage_id)->toBe($storage->id)->and($this->volume->refresh()->storage_id)->toBeNull();
});

it('offers nothing to choose without any storage', function (): void {
    foreach (RestoreMode::cases() as $mode) {
        $plan = resolve(RestorePlans::class)->for($this->instance->refresh(), new RestorePlanQuery($mode, $this->run->snapshot_id), $this->user);
        expect($plan->places)->toBe([])->and($plan->refusal)->toBeNull()->and($plan->lost)->toBeNull();
    }

    $run = restoreInto();
    safetyBackupDone($run);
    advanceRestores();
    // The same as ever: the task starts right away and the name stays.
    expect($run->refresh()->storage_choice)->toBeNull()->and($run->daemon_task_id)->not->toBeNull()
        ->and($this->volume->refresh()->dockerName())->toBe($this->before)->and(VolumeCopy::query()->count())->toBe(0);
});

it('keeps the data of a stopped service declared', function (): void {
    $this->instance->forceFill(['stopped_at' => now()])->save();
    $state = resolve(NodeStateContent::class)->for($this->server->refresh());
    expect($state['workloads'])->toBe([])->and(array_column(array_map(static fn (VolumeSpec $volume): array => $volume->toArray(), $state['volumes']), 'id'))->toContain($this->volume->public_id);
});

it('shows a restore’s plan only to people who may start it', function (): void {
    $query = ['mode' => 'in_place', 'snapshot' => $this->run->snapshot_id, 'pointInTime' => 0];
    $url = route('backups.services.restore-plan', [$this->instance, ...$query]);
    $this->actingAs($this->user)->getJson($url)->assertOk()->assertJsonPath('current', 'own')->assertJsonPath('refusal', null);
    $this->actingAs(memberOf($this->team, TeamRole::Viewer))->getJson($url)->assertForbidden();
    $this->getJson(route('storage.hosts'))->assertOk();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->getJson($url)->assertNotFound();
});
