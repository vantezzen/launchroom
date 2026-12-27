<?php

declare(strict_types=1);

use App\Actions\Servers\RenderNodeState;
use App\Actions\Storage\AdvanceStorageAddressChanges;
use App\Data\Protocol\V1\StorageSpec;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\ServerRole;
use App\Enums\Storage\StorageAddressChangeStatus;
use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageSizeSource;
use App\Enums\Storage\StorageStatus;
use App\Enums\TeamRole;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\InstanceSettings;
use App\Models\Membership;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageAddressChange;
use App\Models\Storage\StorageServer;
use App\Models\Team;
use App\Models\Volume;
use App\Services\Holds\StorageAddressHolds;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\NetworkStorages;
use App\Services\Storage\StoragePlanner;
use App\Support\Protocol\NfsAddress;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Network storage launchroom mounts itself (D170, contract-2 §1.4 to §1.7).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    [$this->team, $this->server, , $this->files] = VolumeServices::runningApp();
    Storages::enable($this->server);
    $this->server->forceFill(['name' => 'hel-1', 'public_ipv4' => '203.0.113.7'])->save();
    [$this->other] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    Storages::enable($this->other);
    $this->other->forceFill(['name' => 'fsn-2'])->save();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    $this->add = fn (array $body = [], ?Server $on = null) => $this->actingAs($this->admin)->postJson(route('servers.network-storage.store', $on ?? $this->server), ['name' => 'nas', 'host' => '192.168.1.20', 'path' => '/volume1/apps', ...$body]);
    // The limit per minute has its own test.
    $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
});

/** @param array<string, mixed> $result */
function setupEnds(?int $task, array $result = [], ?string $refusal = null): void
{
    Storages::finish(DaemonTask::query()->whereKey($task)->sole(), $refusal === null ? 'succeeded' : 'failed', [
        'storageSetup' => ['action' => 'create', 'durationMs' => 900, ...($refusal === null ? ['totalMb' => 4_000_000, 'freeMb' => 3_000_000, 'address' => '192.168.1.20', 'checks' => ['xattr' => true, 'lock' => true]] : ['refusal' => $refusal]), ...$result],
        ...($refusal === null ? [] : ['error' => 'raw words of the server']),
    ]);
}

/** @return list<StorageSpec> */
function declaredOn(Server $server): array
{
    return resolve(DeclaredStorages::class)->for($server);
}

/** @return array<string, mixed> */
function specOf(?DaemonTask $task): array
{
    return json_decode((string) json_encode($task?->spec), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed> */
function stateOf(Server $server): array
{
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($server->refresh()->render_error)->toBeNull();

    return Projects::nodeState($server);
}

function onNas(Storage $nas): void
{
    test()->volume->forceFill(['storage_id' => $nas->id, 'docker_name' => Volume::freshDockerName()])->save();
}

it('sets up network storage and declares it once the server found it', function (): void {
    $id = ($this->add)(['host' => ' NAS.Example.com. ', 'path' => '/volume1/apps/'])->assertOk()->json('id');
    $storage = Storage::query()->where('public_id', $id)->sole();

    expect($storage->host)->toBe('nas.example.com')
        ->and($storage->export_path)->toBe('/volume1/apps')
        ->and($storage->port)->toBe(2049)
        ->and($storage->isShared())->toBeTrue()
        ->and($storage->status)->toBe(StorageStatus::SettingUp)
        ->and(declaredOn($this->server))->toBe([]);

    setupEnds($storage->setup_task_id);
    $this->actingAs($this->admin)->getJson(route('storage.setup', $storage))->assertOk()->assertJson(['status' => 'ready', 'reason' => null]);
    $spec = declaredOn($this->server->refresh())[0]->toProtocol();

    expect($storage->refresh()->checks?->xattr)->toBeTrue()
        ->and($spec)->toBe([
            'id' => $storage->public_id, 'installation' => InstanceSettings::instanceId(), 'kind' => 'nfs', 'filesystem' => 'nfs4',
            'host' => 'nas.example.com', 'port' => 2049, 'exportPath' => '/volume1/apps', 'nfsVersion' => '4.2',
        ])
        ->and(stateOf($this->server)['storages'][0]['host'])->toBe('nas.example.com')
        ->and(AuditEvent::query()->where('action', AuditAction::StorageNetworkAdded->value)->count())->toBe(1);
});

it('refuses addresses and folders before any server is asked', function (string $host, string $path, string $field): void {
    $this->server->forceFill(['mesh_ip' => '100.64.0.2'])->save();
    ($this->add)(['host' => $host, 'path' => $path])->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Storage::query()->count())->toBe(0)->and(DaemonTask::query()->where('type', 'storage_setup')->count())->toBe(0);
})->with([
    ['127.0.0.1', '/a', 'host'], ['169.254.169.254', '/a', 'host'], ['[::1]', '/a', 'host'], ['::ffff:10.0.0.1', '/a', 'host'],
    ['100.64.0.9', '/a', 'host'], ['nas.local', '/a', 'host'], ['10.0.0', '/a', 'host'], ['na s', '/a', 'host'], ['nas;reboot', '/a', 'host'],
    ['10.0.0.5', 'apps', 'path'], ['10.0.0.5', '/a/../b', 'path'], ['10.0.0.5', '/a b', 'path'],
]);

it('accepts IPv6, names, other ports and a private network’s address on a server outside launchroom’s', function (string $typed, string $kept): void {
    $id = ($this->add)(['host' => $typed, 'port' => 12049, 'version' => '4.1'])->assertOk()->json('id');
    $storage = Storage::query()->where('public_id', $id)->sole();
    expect($storage->host)->toBe($kept)->and($storage->port)->toBe(12049)->and($storage->nfs_version?->value)->toBe('4.1');
})->with([['[FD00::0020]', 'fd00::20'], ['nas', 'nas'], ['203.0.113.50', '203.0.113.50'], ['100.101.102.103', '100.101.102.103']]);

it('says what to do for each refusal, never the server’s raw words', function (string $refusal, string $text): void {
    $id = ($this->add)()->json('id');
    setupEnds(Storage::query()->where('public_id', $id)->sole()->setup_task_id, refusal: $refusal);
    $this->getJson(route('storage.setup', $id))->assertOk()->assertJson(['status' => 'failed', 'reason' => $refusal])
        ->assertJsonPath('message', $text)->assertDontSee('raw words');
})->with([
    ['unreachable', 'hel-1 didn’t find network storage at 192.168.1.20, port 2049. Check the address and the port, and that NFS is turned on.'],
    ['denied', '192.168.1.20 refuses hel-1. Allow the address of hel-1 for this folder in the settings of your network storage.'],
    ['version', 'This network storage doesn’t offer NFS 4.1 or 4.2. Turn on NFS 4 in its settings.'],
    ['not_writable', 'hel-1 may read this folder but not write to it. Allow writing in the settings of your network storage.'],
    ['owner', 'launchroom can’t set file owners there. Turn off user mapping for hel-1 (often called no_root_squash or “no mapping”).'],
    ['sync', 'This network storage didn’t confirm a write. It isn’t safe for service data.'],
]);

it('asks once about a public address and then goes on', function (): void {
    $id = ($this->add)(['host' => 'files.example.com'])->json('id');
    $storage = Storage::query()->where('public_id', $id)->sole();
    setupEnds($storage->setup_task_id, ['address' => '203.0.113.50'], 'public');
    $this->getJson(route('storage.setup', $id))->assertJson(['reason' => 'public', 'address' => '203.0.113.50', 'publicIp' => '203.0.113.7']);

    $this->postJson(route('storage.confirm-public', $id))->assertOk()->assertJsonPath('status', 'setting_up');
    $task = DaemonTask::query()->whereKey($storage->refresh()->setup_task_id)->sole();
    $audit = AuditEvent::query()->where('action', AuditAction::StoragePublicConfirmed->value)->sole();
    expect(specOf($task)['storage']['allowPublic'] ?? null)->toBeTrue()
        ->and($audit->meta)->toMatchArray(['host' => 'files.example.com', 'address' => '203.0.113.50', 'server' => $this->server->public_id]);

    setupEnds($task->id, ['address' => '203.0.113.50']);
    expect(declaredOn($this->server->refresh())[0]->allowPublic)->toBeTrue();
    // Nothing waits any more.
    $this->postJson(route('storage.confirm-public', $id))->assertConflict();
});

it('keeps the confirmation for another folder but asks again for another address', function (): void {
    $id = ($this->add)(['host' => '203.0.113.50'])->json('id');
    setupEnds(Storage::query()->where('public_id', $id)->sole()->setup_task_id, ['address' => '203.0.113.50'], 'public');
    $this->postJson(route('storage.confirm-public', $id))->assertOk();
    setupEnds(Storage::query()->where('public_id', $id)->sole()->setup_task_id, refusal: 'denied');

    $next = ($this->add)(['host' => '203.0.113.50', 'path' => '/other', 'replaces' => $id])->json('id');
    expect(Storage::query()->where('public_id', $id)->sole()->status)->toBe(StorageStatus::Removed)
        ->and(Storage::query()->where('public_id', $next)->sole()->public_confirmed_at)->not->toBeNull();

    setupEnds(Storage::query()->where('public_id', $next)->sole()->setup_task_id, refusal: 'denied');
    $last = ($this->add)(['host' => '203.0.113.51', 'replaces' => $next])->json('id');
    expect(Storage::query()->where('public_id', $last)->sole()->public_confirmed_at)->toBeNull();
});

it('stops a team that only looks for machines', function (): void {
    foreach (range(1, 30) as $try) {
        resolve(NetworkStorages::class)->record($this->team->id, StorageSetupRefusal::Unreachable);
    }

    ($this->add)()->assertConflict();
    $this->travel(61)->minutes();
    ($this->add)()->assertOk();
});

it('limits requests that make a server ask an address, whatever the route', function (): void {
    $this->withMiddleware(ThrottleRequestsPerRoute::class);
    RateLimiter::clear('network-storage');

    foreach (range(1, 6) as $try) {
        ($this->add)(['host' => '127.0.0.1'])->assertUnprocessable();
    }

    $this->postJson(route('storage.retry', Storages::network($this->server)))->assertTooManyRequests();
});

it('needs a server that knows network storage and is online', function (): void {
    $this->server->forceFill(['daemon_features' => ['storage', 'storageClaims']])->save();
    ($this->add)()->assertConflict()->assertJsonPath('message', 'Update hel-1 to use network storage.');
});

it('is only for people who manage the server, in its own team', function (): void {
    $nas = Storages::network($this->server);
    $developer = memberOf($this->team, TeamRole::Developer);
    $stranger = memberOf(Team::factory()->create(), TeamRole::Admin);
    $requests = [
        ['post', route('servers.network-storage.store', $this->server), ['name' => 'x', 'host' => '10.0.0.5', 'path' => '/a']],
        ['get', route('storage.setup', $nas), []],
        ['post', route('storage.confirm-public', $nas), []],
        ['post', route('storage.servers.connect', [$nas, $this->other]), []],
        ['delete', route('storage.servers.disconnect', [$nas, $this->server]), []],
        ['put', route('storage.address.update', $nas), ['host' => '10.0.0.5', 'path' => '/a']],
        ['delete', route('storage.address.cancel', $nas), []],
    ];

    foreach ($requests as [$method, $url, $body]) {
        $this->actingAs($developer)->json($method, $url, $body)->assertForbidden();
        $this->actingAs($stranger)->json($method, $url, $body)->assertNotFound();
    }

    // Another team's server never joins, even for someone in both teams.
    $foreign = Team::factory()->create();
    [$theirs] = Storages::server($foreign);
    Membership::query()->create(['team_id' => $foreign->id, 'user_id' => $this->admin->id, 'role' => TeamRole::Admin]);
    $this->actingAs($this->admin)->postJson(route('storage.servers.connect', [$nas, $theirs]))->assertConflict();
});

it('connects another server only after it found the same storage', function (): void {
    $nas = Storages::network($this->server);
    $this->actingAs($this->admin)->post(route('storage.servers.connect', [$nas, $this->other]))->assertSessionHasNoErrors();
    $row = StorageServer::query()->where('server_id', $this->other->id)->sole();
    $task = DaemonTask::query()->whereKey($row->connect_task_id)->sole();
    expect($row->connected)->toBeFalse()
        ->and(specOf($task)['action'])->toBe('adopt')
        ->and(specOf($task)['expect']['storage'])->toBe($nas->public_id)
        ->and(declaredOn($this->other->refresh()))->toBe([]);

    setupEnds($task->id, ['action' => 'adopt'], 'denied');
    expect($row->refresh()->connect_message)->toContain('refuses fsn-2')->and(declaredOn($this->other))->toBe([]);

    $this->post(route('storage.servers.connect', [$nas, $this->other]))->assertSessionHasNoErrors();
    setupEnds($row->refresh()->connect_task_id, ['action' => 'adopt']);
    expect(declaredOn($this->other->refresh())[0]->id)->toBe($nas->public_id);

    $this->delete(route('storage.servers.disconnect', [$nas, $this->other]))->assertSessionHasNoErrors();
    expect(declaredOn($this->other->refresh()))->toBe([]);
    $this->delete(route('storage.servers.disconnect', [$nas, $this->server]))->assertSessionHasErrors();
});

it('keeps a server connected while data of its services is there', function (): void {
    $nas = Storages::network($this->server);
    Storages::seen($nas, $this->other);
    onNas($nas);
    $this->actingAs($this->admin)->delete(route('storage.servers.disconnect', [$nas, $this->server]))->assertSessionHasErrors();
    $this->delete(route('storage.servers.disconnect', [$nas, $this->other]))->assertSessionHasNoErrors();
});

it('offers to connect when the folder already is a storage of the team, or to use an earlier one again', function (): void {
    $nas = Storages::network($this->server, host: '192.168.1.20');
    $marker = fn (string $storage, ?string $installation = null): array => ['marker' => ['version' => 1, 'storage' => $storage, 'installation' => $installation ?? InstanceSettings::instanceId()]];
    $try = function (string $path, array $result) {
        $id = ($this->add)(['host' => 'nas.example.com', 'path' => $path, 'name' => 'found'.substr($path, 1)], $this->other)->assertOk()->json('id');
        setupEnds(Storage::query()->where('public_id', $id)->sole()->setup_task_id, $result, 'marker_exists');

        return $this->getJson(route('storage.setup', $id))->assertOk();
    };

    $found = $try('/a', $marker($nas->public_id))->assertJson(['joinId' => $nas->public_id, 'joinName' => 'nas', 'canAdopt' => false])->json('id');
    $this->postJson(route('storage.servers.connect', [$nas, $this->other]), ['found' => $found])->assertOk();
    expect(Storage::query()->where('public_id', $found)->sole()->status)->toBe(StorageStatus::Removed);
    setupEnds(StorageServer::query()->where('server_id', $this->other->id)->where('storage_id', $nas->id)->sole()->connect_task_id, ['action' => 'adopt']);

    // Another team's storage, or another installation's, is named nowhere.
    [$theirs] = Storages::server(Team::factory()->create());
    $foreign = Storages::network($theirs, 'secret-name');
    $try('/b', $marker($foreign->public_id))->assertJson(['joinId' => null, 'canAdopt' => false])->assertDontSee('secret-name');
    $foreign->transitionTo(StorageStatus::Removed);
    $try('/c', $marker($foreign->public_id))->assertJson(['joinId' => null, 'canAdopt' => false]);
    $try('/d', $marker($nas->public_id, 'ins_01J9Z8X7W6V5T4S3R2Q1P0N9M0'))->assertJson(['joinId' => null, 'canAdopt' => false]);

    $old = Storages::network($this->server, 'old', '192.168.1.30');
    $old->transitionTo(StorageStatus::Removed);
    $id = $try('/e', $marker($old->public_id))->assertJson(['joinId' => null, 'canAdopt' => true])->json('id');
    $again = ($this->add)(['name' => 'again', 'host' => 'nas.example.com', 'path' => '/e', 'replaces' => $id, 'adopt' => true], $this->other)->assertOk()->json('id');
    $spec = DaemonTask::query()->whereKey(Storage::query()->where('public_id', $again)->sole()->setup_task_id)->sole();
    expect(specOf($spec)['action'])->toBe('adopt')->and(specOf($spec)['expect']['storage'])->toBe($old->public_id);
});

it('changes the address: finds the storage there, stops the services, then switches', function (): void {
    $nas = Storages::network($this->server);
    onNas($nas);
    $this->actingAs($this->admin)->put(route('storage.address.update', $nas), ['host' => '192.168.1.99', 'path' => '/volume1/apps', 'port' => 2049])->assertSessionHasNoErrors();
    $change = StorageAddressChange::query()->sole();
    expect($change->status)->toBe(StorageAddressChangeStatus::Checking)
        ->and(StorageAddressHolds::active())->toBe([])
        ->and($nas->refresh()->host)->toBe('192.168.1.20');

    setupEnds($change->daemon_task_id, ['action' => 'adopt', 'address' => '192.168.1.99']);
    expect($change->refresh()->status)->toBe(StorageAddressChangeStatus::Stopping)
        ->and(StorageAddressHolds::active()[0]->instanceIds)->toBe([$this->files->id])
        ->and($nas->refresh()->host)->toBe('192.168.1.20');

    resolve(AdvanceStorageAddressChanges::class)->handle();
    expect($nas->refresh()->host)->toBe('192.168.1.20');
    Placement::query()->where('service_instance_id', $this->files->id)->update(['phase' => 'stopped', 'observed_at' => now()->addSecond()]);
    StorageAddressChange::query()->update(['stopping_since' => now()->subMinute()]);
    Placement::query()->where('service_instance_id', $this->files->id)->delete();
    resolve(AdvanceStorageAddressChanges::class)->handle();

    expect($change->refresh()->status)->toBe(StorageAddressChangeStatus::Done)
        ->and($nas->refresh()->host)->toBe('192.168.1.99')
        ->and($nas->source)->toBe('192.168.1.99:/volume1/apps')
        ->and(StorageAddressHolds::active())->toBe([]);
});

it('keeps the address when another storage answers, and when someone cancels', function (): void {
    $nas = Storages::network($this->server);
    onNas($nas);
    $ask = fn () => $this->actingAs($this->admin)->put(route('storage.address.update', $nas), ['host' => '192.168.1.99', 'path' => '/volume1/apps', 'port' => 2049]);
    $ask()->assertSessionHasNoErrors();
    setupEnds(StorageAddressChange::query()->sole()->daemon_task_id, ['action' => 'adopt'], 'marker_mismatch');
    expect(StorageAddressChange::query()->sole()->status)->toBe(StorageAddressChangeStatus::Failed);
    $this->get(route('storage.show', $nas))->assertOk()->assertInertia(fn ($page) => $page->where('page.addressChange.status', 'failed')->where('page.storage.address.host', '192.168.1.20'));

    $ask()->assertSessionHasNoErrors();
    $change = StorageAddressChange::query()->latest('id')->first();
    setupEnds($change?->daemon_task_id, ['action' => 'adopt']);
    $ask()->assertSessionHasErrors();
    $this->delete(route('storage.address.cancel', $nas))->assertSessionHasNoErrors();
    expect(StorageAddressHolds::active())->toBe([])->and($nas->refresh()->host)->toBe('192.168.1.20');
});

it('names both addresses when the storage moved and its server still waits for the old one', function (): void {
    $nas = Storages::network($this->server, host: 'nas.example.com');
    Storages::seen($nas, $this->server, 'missing');
    $says = fn (array $fields) => Storages::report($this->server, ['storages' => [['id' => $nas->public_id, 'state' => 'missing', 'since' => '2026-12-26T11:00:00Z', 'inUse' => true, 'address' => '192.168.1.20', 'message' => 'it moved from 192.168.1.20 to 192.168.1.99, and this server still waits for the old address', ...$fields]]]);
    $says(['moved' => ['from' => '192.168.1.20', 'to' => '192.168.1.99']]);
    $this->actingAs($this->admin)->get(route('storage.show', $nas))->assertOk()->assertInertia(fn ($page) => $page
        ->where('page.storage.servers.0.problem', "{$nas->name} moved from 192.168.1.20 to 192.168.1.99")
        ->where('page.storage.servers.0.hint', fn (string $hint): bool => str_contains($hint, 'Give the storage 192.168.1.20 back, or restart '.$this->server->name)));

    // An older launchroomd only has the sentence, which nothing reads.
    $says([]);
    $this->get(route('storage.show', $nas))->assertOk()->assertInertia(fn ($page) => $page->where('page.storage.servers.0.problem', fn (string $problem): bool => ! str_contains($problem, '192.168.1.99')));
});

it('says what blocks a new address while the old one is silent', function (): void {
    $nas = Storages::network($this->server);
    Storages::seen($nas, $this->server, 'missing');
    $this->actingAs($this->admin)->put(route('storage.address.update', $nas), ['host' => '192.168.1.99', 'path' => '/volume1/apps', 'port' => 2049])->assertSessionHasNoErrors();
    $change = StorageAddressChange::query()->sole();
    setupEnds($change->daemon_task_id, ['action' => 'adopt'], 'unreachable');
    expect($change->refresh()->message)->toContain('may still wait for the old address');
});

it('doesn’t change the address while a server with its data is offline', function (): void {
    $nas = Storages::network($this->server);
    Storages::seen($nas, $this->other);
    onNas($nas);
    $this->server->forceFill(['status' => 'unreachable'])->save();
    $this->actingAs($this->admin)->put(route('storage.address.update', $nas), ['host' => '192.168.1.99', 'path' => '/volume1/apps', 'port' => 2049])->assertSessionHasErrors();
    expect(StorageAddressChange::query()->count())->toBe(0);
});

it('leaves network storage out for a server that can’t mount it, and keeps the state of one with data on it', function (): void {
    $nas = Storages::network($this->server);
    $without = array_values(array_filter(array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases()), static fn (string $feature): bool => $feature !== 'networkStorage'));
    $this->server->forceFill(['daemon_features' => $without])->save();
    expect(stateOf($this->server)['storages'] ?? [])->toBe([]);

    onNas($nas);
    $before = $this->server->refresh()->desired_version;
    resolve(RenderNodeState::class)->handle($this->server);
    expect($this->server->refresh()->desired_version)->toBe($before)
        ->and(json_encode($this->server->render_error))->toContain('network storage');
});

it('shows a private network’s address that stops working before a second server joins', function (): void {
    Storages::network($this->server, 'nas', '100.101.102.103');
    expect(NetworkStorages::lostInPrivateNetwork($this->team->id))->toBe(['nas'])
        ->and(NetworkStorages::lostInPrivateNetwork(Team::factory()->create()->id))->toBe([]);
    $this->actingAs($this->admin)->post(route('servers.enrollments.store'), ['roles' => ['runtime']])->assertSessionHasErrors('losesStorageAck');
    $this->post(route('servers.enrollments.store'), ['roles' => ['runtime'], 'losesStorageAck' => true])->assertSessionHasNoErrors();
});

it('plans data on network storage with its limits', function (): void {
    $nas = Storages::network($this->server, attributes: ['checks' => ['xattr' => false, 'lock' => false]]);
    $plan = fn (StorageItemKind $kind): StoragePlanItemData => resolve(StoragePlanner::class)->plan(new StoragePlanRequest(
        $this->server->refresh(),
        StoragePlanPurpose::Move,
        [new StoragePlanItem(key: 'x', name: 'x', kind: $kind, bytes: 0, source: StorageSizeSource::Empty, chosen: $nas->public_id)],
    ))->items[0];

    expect($plan(StorageItemKind::Database)->warnings)->toContain(StoragePlanWarning::NetworkDatabase, StoragePlanWarning::NoLock)
        ->and($plan(StorageItemKind::Bucket)->refusal)->toBe(StoragePlanRefusal::Unsuitable)
        ->and($plan(StorageItemKind::Bucket)->refusalText)->toContain('NFS 4.2')
        ->and($plan(StorageItemKind::Files)->warnings)->not->toContain(StoragePlanWarning::NoLock);
});

it('judges addresses like the servers do', function (): void {
    expect(NfsAddress::isPublic('203.0.113.50'))->toBeTrue()
        ->and(NfsAddress::isPublic('2a01:4f8::1'))->toBeTrue()
        ->and(NfsAddress::isPublic('172.20.1.1'))->toBeFalse()
        ->and(NfsAddress::isPublic('fd12::1'))->toBeFalse()
        ->and(NfsAddress::isPublic('100.64.1.1'))->toBeFalse()
        ->and(NfsAddress::isPublic('nas.example.com'))->toBeFalse()
        ->and(NfsAddress::label('fd00::20', 2050, '/a'))->toBe('[fd00::20]:2050:/a');
});
