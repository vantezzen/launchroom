<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\EvacuateDeadServer;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Enums\Backups\VolumeConsistency;
use App\Enums\DaemonFeature;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\Storage\VolumeAccess;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\StorageServer;
use App\Models\User;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Queries\ServiceSettings;
use App\Scheduling\PlacementFailed;
use App\Services\Deployments\Placer;
use App\Services\Storage\StorageClaims;
use App\Services\Storage\StorageUse;
use App\Services\Volumes\VolumeRetirements;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| One volume of an app on several servers (D170, contract-2 §4): only on
| storage they all reach, never for a database or a Bucket, off by default.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    [$this->team, $this->server, , $this->files] = VolumeServices::runningApp();
    Storages::enable($this->server);
    $this->server->forceFill(['name' => 'hel-1'])->save();
    [$this->other] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    Storages::enable($this->other);
    $this->other->forceFill(['name' => 'fsn-2'])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    $this->nas = Storages::ready($this->server, 'nas', attributes: ['kind' => 'mount', 'filesystem' => 'nfs4', 'uuid' => null, 'sharing' => 'shared', 'owner_server_id' => null]);
    Storages::seen($this->nas, $this->other);
    StorageServer::query()->where('storage_id', $this->nas->id)->update(['mount_point' => '/mnt/nas']);
    $this->volume->forceFill(['storage_id' => $this->nas->id, 'docker_name' => Volume::freshDockerName()])->save();
    $this->owner = User::factory()->create();
    Membership::query()->create(['team_id' => $this->team->id, 'user_id' => $this->owner->id, 'role' => TeamRole::Owner]);
    $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
    $this->actingAs($this->owner)->from('/storage');
});

function shareVolume(): void
{
    test()->post(route('services.volumes.share', [test()->files, test()->volume]))->assertSessionHasNoErrors();
    test()->volume->refresh();
}

function runReplicas(int $count): void
{
    $files = test()->files->refresh();
    $files->forceFill(['scaling' => $files->scaling::from([...$files->scaling->toArray(), 'replicas' => $count])])->save();
    resolve(DeployEnvironment::class)->handle($files->environment, null, AuditActor::system());
    foreach ([1, 2, 3] as $round) {
        Projects::report(test()->server->refresh());
        Projects::report(test()->other->refresh());
    }
}

/** @return list<int> */
function accessRunsOn(): array
{
    return Placement::query()->where('service_instance_id', test()->files->id)->where('role', 'serving')->distinct()->orderBy('server_id')->pluck('server_id')->all();
}

/** @return array<string, mixed> */
function accessState(Server $server): array
{
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($server->refresh()->render_error)->toBeNull()
        ->and(ProtocolSchemas::errors('node-state', Projects::latestDocument($server)))->toBe([]);

    return Projects::nodeState($server);
}

it('is off by default, and turned on without a restart', function (): void {
    $before = accessState($this->server);
    expect($before['volumes'][0]['claim'])->toBe(['mode' => 'exclusive', 'epoch' => 1]);
    $this->volume->forceFill(['backup_consistency' => VolumeConsistency::Pause])->save();
    shareVolume();

    expect($this->volume->access)->toBe(VolumeAccess::SeveralServers)->and($this->volume->server_id)->toBeNull()
        ->and($this->volume->backup_consistency)->toBe(VolumeConsistency::Live)
        ->and(AuditEvent::query()->where('action', 'volume.shared_across_servers')->sole()->actor_id)->toBe($this->owner->id);
    $after = accessState($this->server);
    expect($after['volumes'][0]['claim'])->toBe(['mode' => 'shared', 'epoch' => 2])
        ->and(array_map($still = static fn (array $workload): array => array_diff_key($workload, ['env' => true]), $after['workloads']))->toEqual(array_map($still, $before['workloads']))
        ->and(accessState($this->other)['volumes'] ?? [])->toBe([]);
});

it('runs instances on both servers, each with a shared claim', function (): void {
    shareVolume();
    runReplicas(2);
    expect(accessRunsOn())->toBe([$this->server->id, $this->other->id]);

    foreach ([$this->server, $this->other] as $server) {
        $state = accessState($server);
        expect($state['volumes'][0])->toMatchArray(['id' => $this->volume->public_id, 'claim' => ['mode' => 'shared', 'epoch' => 2]])
            ->and($state['workloads'][0]['mounts'][0]['volume'])->toBe($this->volume->public_id);
    }
    // Claims of the same kind are no conflict.
    expect(StorageClaims::conflicts())->toBe([]);
});

it('still runs once without it', function (): void {
    runReplicas(2);
    expect(accessRunsOn())->toBe([$this->server->id]);
});

it('goes only to servers that have the storage now', function (): void {
    shareVolume();
    StorageServer::query()->where('server_id', $this->other->id)->update(['state' => 'missing']);
    runReplicas(2);
    expect(accessRunsOn())->toBe([$this->server->id]);
    StorageServer::query()->update(['state' => 'missing']);
    $deployment = $this->files->refresh()->activeDeployment;
    $spec = $deployment->revision->spec->service($this->files->service->public_id);
    expect(fn () => resolve(Placer::class)->plan($deployment, $spec, 1))->toThrow(PlacementFailed::class, 'nas isn’t available on any server that has room for uploads.');
});

it('starts elsewhere without a question when a server dies', function (): void {
    shareVolume();
    runReplicas(2);
    $this->server->refresh()->forceFill(['status' => ServerStatus::Offline])->save();
    resolve(EvacuateDeadServer::class)->handle($this->server);
    expect(accessRunsOn())->toBe([$this->other->id]);
});

it('gives its tasks to one server that can do them', function (): void {
    shareVolume();
    runReplicas(2);
    expect($this->volume->refresh()->taskServer()?->id)->toBe($this->server->id);
    $this->server->refresh()->forceFill(['status' => ServerStatus::Offline])->save();
    expect($this->volume->refresh()->unsetRelation('storage')->taskServer()?->id)->toBe($this->other->id);
    // One that is there but doesn't see the storage is no help either.
    $this->server->forceFill(['status' => ServerStatus::Online])->save();
    StorageServer::query()->where('server_id', $this->server->id)->update(['state' => 'missing']);
    expect($this->volume->refresh()->unsetRelation('storage')->taskServer()?->id)->toBe($this->other->id);
});

it('leaves the volume to one server while the service is held or stopped', function (): void {
    shareVolume();
    runReplicas(2);
    // Stopped: nothing mounts it. Were both to declare it, a restore would never find it at rest.
    $this->files->refresh()->forceFill(['stopped_at' => now()])->save();
    $states = array_map(fn (Server $server): int => count(accessState($server)['volumes'] ?? []), [$this->server, $this->other]);
    expect($states)->toBe([1, 0]);
});

it('can’t be paused for backups', function (): void {
    shareVolume();
    $this->put(route('backups.services.volumes.update', [$this->files, $this->volume]), ['consistency' => 'pause'])->assertSessionHasErrors('consistency');
    expect($this->volume->refresh()->backup_consistency)->toBe(VolumeConsistency::Live);
});

it('retires the data on a server that has it', function (): void {
    shareVolume();
    resolve(VolumeRetirements::class)->retire(new Collection([$this->files]), 'service_deleted');
    expect(VolumeRetirement::query()->sole())->server_id->toBe($this->server->id)->storage_id->toBe($this->nas->id);
});

it('lets a server without an instance go, and no other', function (): void {
    shareVolume();
    resolve(StorageUse::class)->assertUnused($this->nas, 'disconnect', $this->other);
    resolve(StorageUse::class)->assertUnused($this->nas, 'disconnect', $this->server);
})->throws(DomainRuleViolation::class, 'uploads');

it('goes back to one server once one replica is left', function (): void {
    shareVolume();
    runReplicas(2);
    $keep = fn () => $this->delete(route('services.volumes.keep', [$this->files, $this->volume]));
    $keep()->assertSessionHasErrors(['volume' => 'Scale uploads to one replica first.']);
    runReplicas(1);
    $left = accessRunsOn();
    expect($left)->toHaveCount(1);
    $keep()->assertSessionHasNoErrors();
    expect($this->volume->refresh())->access->toBe(VolumeAccess::OneServer)->server_id->toBe($left[0])->claim_epoch->toBe(3);
    expect(accessState(Server::query()->findOrFail($left[0]))['volumes'][0]['claim'])->toBe(['mode' => 'exclusive', 'epoch' => 3]);
    expect(AuditEvent::query()->where('action', 'volume.kept_on_one_server')->count())->toBe(1);
});

it('refuses what several servers would break', function (string $case, string $text): void {
    match ($case) {
        'database' => $this->files->service->forceFill(['kind' => 'database'])->save(),
        'bucket' => $this->files->service->forceFill(['kind' => 'bucket'])->save(),
        'disk' => $this->nas->forceFill(['sharing' => 'one_server', 'owner_server_id' => $this->server->id])->save(),
        'own' => $this->volume->forceFill(['storage_id' => null])->save(),
        'old' => $this->other->forceFill(['daemon_features' => array_values(array_diff($this->other->daemon_features ?? [], [DaemonFeature::StorageClaims->value]))])->save(),
        'undeployed' => $this->files->forceFill(['active_deployment_id' => null])->save(),
        default => null,
    };
    $this->post(route('services.volumes.share', [$this->files, $this->volume]))->assertSessionHasErrors(['volume' => $text]);
    expect($this->volume->refresh()->access)->toBe(VolumeAccess::OneServer)->and($this->volume->server_id)->toBe($this->server->id);
})->with([
    'a database' => ['database', 'A database’s files can only be used by one server at a time.'],
    'a Bucket' => ['bucket', 'A Bucket serves all servers over the network already.'],
    'a disk' => ['disk', 'nas is attached to one server. Move the data to network storage first.'],
    'the server’s built-in disk' => ['own', 'The server’s built-in disk is attached to one server. Move the data to network storage first.'],
    'an older server' => ['old', 'Update launchroom on fsn-2 first.'],
    'nothing deployed' => ['undeployed', 'Deploy uploads first.'],
]);

it('leaves a database out, whatever the records say', function (): void {
    $project = Projects::create($this->team, 'shop-'.bin2hex(random_bytes(3)));
    $service = Projects::database($project, 'postgres', '17');
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());
    $volume = Volume::query()->whereHas('serviceInstance', fn (Builder $instance) => $instance->where('service_id', $service->id))->sole();
    $holder = $volume->server;
    $volume->forceFill(['storage_id' => $this->nas->id, 'docker_name' => Volume::freshDockerName()])->save();
    $runs = fn (): bool => in_array($service->public_id, array_column(accessState($holder)['workloads'] ?? [], 'service'), true);
    expect($runs())->toBeTrue();
    $volume->forceFill(['access' => VolumeAccess::SeveralServers, 'server_id' => null])->save();
    expect($runs())->toBeFalse();
});

it('is allowed to whoever may change the volumes, and to nobody else', function (): void {
    $viewer = User::factory()->create();
    Membership::query()->create(['team_id' => $this->team->id, 'user_id' => $viewer->id, 'role' => TeamRole::Viewer]);
    $viewer->forceFill(['current_team_id' => $this->team->id])->save();
    $this->actingAs($viewer)->post(route('services.volumes.share', [$this->files, $this->volume]))->assertForbidden();
    $this->actingAs(User::factory()->create())->post(route('services.volumes.share', [$this->files, $this->volume]))->assertNotFound();
    expect($this->volume->refresh()->access)->toBe(VolumeAccess::OneServer);
});

it('says on the settings page which servers use it', function (): void {
    shareVolume();
    runReplicas(2);
    $volume = resolve(ServiceSettings::class)->for($this->files->refresh(), $this->owner)->volumes[0];
    expect($volume)->severalServers->toBeTrue()->sharedStorage->toBeTrue()->server->toBe('fsn-2 and hel-1')->accessRefusal->toBe('Scale uploads to one replica first.');
});
