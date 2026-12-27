<?php

declare(strict_types=1);

use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\HostStatusData;
use App\Data\Servers\Host\VolumeUsageData;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\VolumeCopy;
use App\Models\Storage\VolumeDoubt;
use App\Models\Volume;
use App\Services\Holds\Holds;
use App\Services\Instance\RecoveryMode;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| A dashboard restored from an older backup (D170, contract §5.5): a server
| that has data of a volume under a name the records don't know keeps the
| service stopped until someone says which data is current.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    [$this->team, $this->server, , $this->files] = VolumeServices::runningApp();
    Storages::enable($this->server);
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->owner->forceFill(['is_instance_owner' => true])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    $this->before = $this->volume->dockerName();
    $this->disk = Storages::ready($this->server, 'cabinet');
    $this->moved = Volume::freshDockerName();
});

/** The server reports the disk with a folder of the volume. */
function reportFolder(Storage $disk, string $name, int $sizeMb = 300): void
{
    Storages::report(test()->server, ['storages' => [[
        'id' => $disk->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000,
        'folders' => [['name' => $name, 'volume' => test()->volume->public_id, 'sizeMb' => $sizeMb, 'lastChangedAt' => '2026-12-26T08:58:12Z']],
    ]]]);
}

it('asks which data is current and starts the service with the answer', function (): void {
    RecoveryMode::enter(null);
    reportFolder($this->disk, $this->moved);
    $doubt = VolumeDoubt::query()->sole();
    expect($doubt->docker_name)->toBe($this->moved)->and($doubt->storage_id)->toBe($this->disk->id)->and($doubt->size_bytes)->toBe(300 * 1024 * 1024)
        ->and(Holds::instanceIds())->toHaveKey($this->files->id)
        ->and(Projects::nodeState($this->server)['workloads'])->toBe([]);

    $this->actingAs($this->owner)->get(route('recovery.show'))->assertInertia(fn ($page) => $page
        ->where('openSteps.0', 'data')
        ->where('doubts.0.volume', $this->volume->public_id)
        ->where('doubts.0.places.0.id', null)
        ->where('doubts.0.places.1.name', 'cabinet')
        // The server only knows this for data on a storage.
        ->where('doubts.0.places.0.lastChangedAt', null)
        ->where('doubts.0.places.1.lastChangedAt', '2026-12-26T08:58:12Z'));
    // Finishing would leave it stopped without a question.
    $this->post(route('recovery.finish'));
    expect(RecoveryMode::active())->toBeTrue();
    $this->actingAs(memberOf($this->team, TeamRole::Admin))->post(route('recovery.data', $this->volume))->assertForbidden();

    $this->actingAs($this->owner)->post(route('recovery.data', $this->volume), ['doubt' => $doubt->public_id])->assertRedirect(route('recovery.show'));
    $this->volume->refresh();
    $copy = VolumeCopy::query()->sole();
    expect($this->volume->dockerName())->toBe($this->moved)->and($this->volume->storage_id)->toBe($this->disk->id)
        ->and($copy->docker_name)->toBe($this->before)->and($copy->storage_id)->toBeNull()
        ->and(VolumeDoubt::query()->count())->toBe(0)->and(Holds::instanceIds())->toBe([])
        ->and(AuditEvent::query()->where('action', 'recovery.data_chosen')->count())->toBe(1);

    // Answered for good.
    reportFolder($this->disk, $this->moved);
    expect(VolumeDoubt::query()->count())->toBe(0);
});

it('keeps what the records say and remembers the other data as an old copy', function (): void {
    RecoveryMode::enter(null);
    reportFolder($this->disk, $this->moved);
    $this->actingAs($this->owner)->post(route('recovery.data', $this->volume), ['doubt' => 'vdt_01JZZZZZZZZZZZZZZZZZZZZZZZ'])->assertSessionHasErrors('doubt');
    $this->post(route('recovery.data', $this->volume), ['doubt' => null])->assertSessionHasNoErrors();
    expect($this->volume->refresh()->dockerName())->toBe($this->before)->and(VolumeCopy::query()->sole()->docker_name)->toBe($this->moved);
    reportFolder($this->disk, $this->moved);
    expect(VolumeDoubt::query()->count())->toBe(0);
    $this->post(route('recovery.data', $this->volume), ['doubt' => null])->assertSessionHasErrors();
});

it('starts the service on the server that has the picked data', function (): void {
    [$other] = Storages::server($this->team);
    $there = Storages::ready($other, 'there');
    $was = $this->server;
    RecoveryMode::enter(null);
    $this->server = $other;
    reportFolder($there, $this->moved);
    $this->actingAs($this->owner)->post(route('recovery.data', $this->volume), ['doubt' => VolumeDoubt::query()->sole()->public_id])->assertSessionHasNoErrors();
    expect($this->volume->refresh()->server_id)->toBe($other->id)
        ->and(Placement::query()->where('service_instance_id', $this->files->id)->pluck('server_id')->unique()->all())->toBe([$other->id])
        ->and(VolumeCopy::query()->sole()->server_id)->toBe($was->id);
});

it('finds newer data on the server’s built-in disk too', function (): void {
    $this->volume->forceFill(['storage_id' => $this->disk->id, 'docker_name' => $this->moved])->save();
    $usage = new VolumeUsageData($this->volume->public_id, 200, false, $this->before);
    $this->server->refresh()->forceFill(['host_status' => new HostStatusData(4, 8192, 200_000, 100_000, '0.9.0', health: new HostHealthData(disk: new DiskBreakdownData('2026-12-01T10:00:00Z', [$usage])))])->save();
    RecoveryMode::enter(null);
    reportFolder($this->disk, $this->moved);
    expect(VolumeDoubt::query()->sole()->docker_name)->toBe($this->before);
});

it('asks nothing outside of recovery, and nothing about data it knows', function (): void {
    reportFolder($this->disk, $this->moved);
    expect(VolumeDoubt::query()->count())->toBe(0);
    RecoveryMode::enter(null);
    reportFolder($this->disk, $this->before);
    expect(VolumeDoubt::query()->count())->toBe(0)->and(InstanceSettings::current()->recovery_state)->not->toBeNull()
        ->and(Projects::nodeState(Server::query()->findOrFail($this->server->id))['workloads'])->not->toBe([]);
});
