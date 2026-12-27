<?php

declare(strict_types=1);

use App\Actions\Servers\RenderNodeState;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Storage\StorageStatus;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\InstanceSettings;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageServer;
use App\Models\Team;
use App\Models\Volume;
use Illuminate\Contracts\Database\Query\Builder;
use Tests\Support\Projects;
use Tests\Support\Storages;

/*
| Using a server's disks (D170, contract §2, §3.5, §11.1).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    [$this->server] = Storages::server($this->team);
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->add = fn (array $body) => $this->actingAs($this->admin)->from('/storage')->post(route('servers.storage.store', $this->server), ['name' => 'fast disk', ...$body]);
});

function mountedDisk(array $extra = []): array
{
    return ['kind' => 'disk', 'name' => 'sdc', 'device' => '8:32', 'sizeBytes' => 2_000_000_000_000, 'sharing' => 'one_server', 'filesystem' => 'ext4', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'temporary' => false, ...$extra];
}

function storageUsed(Storage $storage): array
{
    return ['storages' => [['id' => $storage->public_id, 'state' => 'ready', 'since' => now()->utc()->format('Y-m-d\\TH:i:s\\Z'), 'inUse' => true, 'totalMb' => 1_900_000, 'freeMb' => 1_800_000]]];
}

it('tries the first speed test again quietly, then says that it didn’t work in its own words', function (): void {
    $storage = Storages::ready($this->server, 'data');
    Storages::report($this->server, storageUsed($storage));
    // One that was there before isn't tested by itself.
    expect($storage->refresh()->test_task_id)->toBeNull();

    $storage->forceFill(['first_test_due_at' => now()])->save();
    $page = fn () => $this->actingAs($this->admin)->get(route('storage.show', $storage))->assertOk();

    foreach ([1, 2, 3] as $try) {
        $this->travel($try)->minutes();
        Storages::report($this->server, storageUsed($storage));
        $task = DaemonTask::query()->whereKey($storage->refresh()->test_task_id)->sole();
        expect($task->status->isTerminal())->toBeFalse();
        $page()->assertInertia(fn ($page) => $page->where('page.storage.testing', true)->where('page.testFailed', false));
        Storages::finish($task, 'failed', ['error' => 'waiting for its disk: raw words']);
        // Not before a minute or two have passed.
        Storages::report($this->server, storageUsed($storage));
        expect($storage->refresh()->test_task_id)->toBe($task->id);
    }

    $page()->assertInertia(fn ($page) => $page->where('page.storage.testing', false)->where('page.testFailed', true))->assertDontSee('raw words');
    $this->travel(1)->hours();
    Storages::report($this->server, storageUsed($storage));
    expect(DaemonTask::query()->where('type', DaemonTaskType::ServerTest->value)->count())->toBe(3);
});

it('uses a disk with a filesystem, then tests it', function (): void {
    Storages::report($this->server, ['found' => [mountedDisk()]]);
    ($this->add)(['action' => 'create', 'found' => ['kind' => 'disk', 'device' => '8:32', 'uuid' => mountedDisk()['uuid']]])->assertSessionHasNoErrors()->assertRedirect('/storage');

    $storage = Storage::query()->sole();
    expect($storage->status)->toBe(StorageStatus::SettingUp)->and($storage->owner_server_id)->toBe($this->server->id)
        // Its state must not name a storage that isn't set up.
        ->and($storage->newQuery()->declaredOn($this->server)->count())->toBe(0);

    $task = DaemonTask::query()->where('type', DaemonTaskType::StorageSetup->value)->sole();
    Storages::finish($task, 'succeeded', ['storageSetup' => ['action' => 'create', 'durationMs' => 40, 'totalMb' => 1_900_000, 'freeMb' => 1_800_000]]);

    expect($storage->refresh()->status)->toBe(StorageStatus::Ready)
        // Its server doesn't use it yet, so it can't be tested.
        ->and($storage->test_task_id)->toBeNull()
        ->and(Projects::nodeState($this->server)['storages'][0]['id'])->toBe($storage->public_id)
        ->and(AuditEvent::query()->where('action', AuditAction::StorageCreated->value)->count())->toBe(1);

    Storages::report($this->server, storageUsed($storage));
    Storages::finish(DaemonTask::query()->whereKey($storage->refresh()->test_task_id)->sole(), 'succeeded', ['serverTest' => ['disk' => ['writeMbps' => 900, 'readMbps' => 1200, 'randomReadIops' => 60000, 'fsyncP99Ms' => 0.6], 'durationMs' => 9000, 'arch' => 'arm64', 'startedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z')]]);
    $this->actingAs($this->admin)->get(route('storage.show', $storage))->assertOk()->assertInertia(fn ($page) => $page
        ->component('storage/show')->where('page.storage.speed.rating', 'fast')->where('page.storage.testing', false)->where('page.can.manage', true)->where('page.removeBlocked', null));
});

it('formats a blank disk only with its name typed', function (): void {
    Storages::report($this->server, ['found' => [Storages::blank()]]);
    $body = ['action' => 'format', 'found' => ['kind' => 'disk', 'device' => '8:16']];

    ($this->add)($body)->assertSessionHasErrors('confirmName');
    ($this->add)([...$body, 'confirmName' => 'sda'])->assertSessionHasErrors('confirmName');
    expect(Storage::query()->count())->toBe(0)->and(DaemonTask::query()->count())->toBe(0);

    ($this->add)([...$body, 'confirmName' => 'sdb'])->assertSessionHasNoErrors();
    $spec = json_decode(json_encode(DaemonTask::query()->sole()->spec), true);
    // Which disk comes from the server's own report, never from the request.
    expect($spec)->toMatchArray(['action' => 'format'])
        ->and($spec['disk'])->toMatchArray(['device' => '8:16', 'sizeBytes' => 500_000_000_000, 'serial' => 'vol-1'])
        ->and(AuditEvent::query()->where('action', AuditAction::StorageFormatted->value)->count())->toBe(1);

    // Until the server reports it, the disk still looks blank: it can't be formatted twice.
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('page.servers.0.found.0.action', null));
    ($this->add)([...$body, 'name' => 'again', 'confirmName' => 'sdb'])->assertSessionHasErrors('found');
    expect(Storage::query()->count())->toBe(1);
});

it('refuses disks that changed, disappeared or are in use', function (array $found, array $body, string $error): void {
    Storages::report($this->server, ['found' => $found]);
    ($this->add)($body)->assertSessionHasErrors($error);
    expect(Storage::query()->count())->toBe(0);
})->with([
    'gone' => [[], ['action' => 'format', 'confirmName' => 'sdb', 'found' => ['kind' => 'disk', 'device' => '8:16']], 'found'],
    'has a filesystem now' => [[['kind' => 'disk', 'name' => 'sdb', 'device' => '8:16', 'sizeBytes' => 1000, 'sharing' => 'one_server', 'filesystem' => 'ext4', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000001', 'temporary' => false]], ['action' => 'format', 'confirmName' => 'sdb', 'found' => ['kind' => 'disk', 'device' => '8:16', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000001']], 'found'],
    'blocked' => [[['kind' => 'disk', 'name' => 'sdb', 'device' => '8:16', 'sizeBytes' => 1000, 'sharing' => 'one_server', 'temporary' => false, 'blocked' => 'system']], ['action' => 'format', 'confirmName' => 'sdb', 'found' => ['kind' => 'disk', 'device' => '8:16']], 'found'],
    'deleted by the provider' => [[['kind' => 'disk', 'name' => 'sdb', 'device' => '8:16', 'sizeBytes' => 1000, 'sharing' => 'one_server', 'temporary' => true]], ['action' => 'format', 'confirmName' => 'sdb', 'found' => ['kind' => 'disk', 'device' => '8:16']], 'found'],
]);

it('offers what fits what is on a disk', function (array $found, ?string $action): void {
    Storages::report($this->server, ['found' => [Storages::blank($found)]]);
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')
        ->where('page.servers.0.found.0.action', $action)
        ->where('page.servers.0.found.0.label', $found['label'] ?? null)
        ->where('page.servers.0.found.0.suggestedName', $found['label'] ?? 'data-disk'));

    if ($action !== 'format') {
        ($this->add)(['action' => 'format', 'confirmName' => 'sdb', 'found' => ['kind' => 'disk', 'device' => '8:16', 'uuid' => $found['uuid'] ?? null]])->assertSessionHasErrors('found');
        expect(DaemonTask::query()->count())->toBe(0);
    }
})->with([
    'blank' => [[], 'format'],
    'a filesystem without an id' => [['filesystem' => 'ext4'], null],
    'a filesystem launchroom can’t use, without an id' => [['filesystem' => 'ntfs'], null],
    'a filesystem launchroom can’t use' => [['filesystem' => 'vfat', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000005'], null],
    'not blank, and the server says so' => [['blocked' => 'unreadable'], null],
    'ext4, not mounted' => [['filesystem' => 'ext4', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000002', 'label' => 'photos'], 'create'],
    'xfs, not mounted' => [['filesystem' => 'xfs', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000003'], 'create'],
    'btrfs, not mounted' => [['filesystem' => 'btrfs', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000004'], 'create'],
]);

it('joins and adopts a disk that isn’t mounted', function (): void {
    [$other] = Storages::server($this->team);
    $shared = Storages::ready($other, 'shared', attributes: ['sharing' => 'shared']);
    $marker = static fn (string $storage): array => ['filesystem' => 'ext4', 'uuid' => 'aaaaaaaa-0000-4000-8000-000000000002', 'marker' => ['version' => 1, 'storage' => $storage, 'installation' => InstanceSettings::instanceId()]];
    $action = fn () => $this->actingAs($this->admin)->get('/storage')->viewData('page')['props']['page']['servers'];
    $of = fn (): ?string => array_find($action(), fn (array $host): bool => $host['id'] === $this->server->public_id)['found'][0]['action'];

    Storages::report($this->server, ['found' => [Storages::blank($marker($shared->public_id))]]);
    expect($of())->toBe('join');
    Storages::report($this->server, ['found' => [Storages::blank($marker('sto_01JZZZZZZZZZZZZZZZZZZZZZZZ'))]]);
    expect($of())->toBe('adopt');
});

it('says why a setup failed and tries again', function (): void {
    Storages::report($this->server, ['found' => [mountedDisk()]]);
    ($this->add)(['action' => 'create', 'found' => ['kind' => 'disk', 'device' => '8:32', 'uuid' => mountedDisk()['uuid']]]);
    Storages::finish(DaemonTask::query()->sole(), 'failed', ['error' => 'refused', 'storageSetup' => ['action' => 'create', 'durationMs' => 4, 'refusal' => 'folder_exists']]);
    $storage = Storage::query()->sole();
    expect($storage->status)->toBe(StorageStatus::Failed)->and($storage->failure_message)->not->toBeEmpty();

    $this->actingAs($this->admin)->post(route('storage.retry', $storage))->assertSessionHasNoErrors();
    expect($storage->refresh()->status)->toBe(StorageStatus::SettingUp)->and($storage->setup_task_id)->not->toBeNull();
});

it('uses the data of a disk launchroom set up before', function (): void {
    Storages::report($this->server, ['found' => [mountedDisk(['marker' => ['version' => 1, 'storage' => 'sto_01JZZZZZZZZZZZZZZZZZZZZZZZ', 'installation' => InstanceSettings::instanceId()]])]]);
    ($this->add)(['action' => 'adopt', 'found' => ['kind' => 'disk', 'device' => '8:32', 'uuid' => mountedDisk()['uuid']]])->assertSessionHasNoErrors();
    expect(DaemonTask::query()->sole()->spec->expect->storage)->toBe('sto_01JZZZZZZZZZZZZZZZZZZZZZZZ');
});

it('offers nothing for a disk of another launchroom', function (): void {
    Storages::report($this->server, ['found' => [mountedDisk(['marker' => ['version' => 1, 'storage' => 'sto_01JZZZZZZZZZZZZZZZZZZZZZZZ', 'installation' => 'ins_01JZZZZZZZZZZZZZZZZZZZZZZZ']])]]);
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('page.servers.0.found.0.action', null)->whereNot('page.servers.0.found.0.reason', null));
});

it('takes the state of its storages from the report', function (): void {
    $storage = Storages::ready($this->server);
    $status = ['id' => $storage->public_id, 'state' => 'mismatch', 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'inUse' => true];
    Storages::report($this->server, ['storages' => [$status]]);
    expect(StorageServer::query()->sole()->state->value)->toBe('mismatch')
        // The last known size stays.
        ->and(StorageServer::query()->sole()->total_mb)->toBe(1_000_000);
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('storageAttention', 1)->where('page.storages.0.servers.0.state', 'mismatch')->whereNot('page.storages.0.servers.0.problem', null));

    Storages::report($this->server, ['unavailable' => 'docker_version']);
    expect(StorageServer::query()->sole()->state)->toBeNull();
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->whereNot('page.servers.0.unavailable', null)->where('storageAttention', 0));
});

it('ignores a storage in a report that the server doesn’t use', function (): void {
    [$other] = Storages::server($this->team);
    $storage = Storages::ready($other);
    Storages::report($this->server, ['storages' => [['id' => $storage->public_id, 'state' => 'missing', 'since' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'inUse' => false]]]);
    expect(StorageServer::query()->sole()->state->value)->toBe('ready');
});

it('shows a one-server disk that two servers see as a conflict', function (): void {
    $storage = Storages::ready($this->server);
    [$other] = Storages::server($this->team);
    Storages::report($other, ['found' => [mountedDisk(['uuid' => $storage->uuid, 'marker' => ['version' => 1, 'storage' => $storage->public_id, 'installation' => InstanceSettings::instanceId()]])]]);
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('page.storages.0.conflict', [$other->name])->where('storageAttention', 1));

    // Its own server lost it: it was moved, which is no conflict.
    Storages::seen($storage, $this->server, 'missing');
    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('page.storages.0.conflict', []));
});

it('disconnects and removes a storage only without data', function (): void {
    $storage = Storages::ready($this->server);
    $service = Projects::postgres(Projects::create($this->team));
    $volume = Volume::query()->whereHas('serviceInstance', fn (Builder $q) => $q->where('service_id', $service->id))->first();
    $volume->forceFill(['server_id' => $this->server->id, 'storage_id' => $storage->id])->save();

    $this->actingAs($this->admin)->from('/storage')->post(route('storage.detach', $storage))->assertRedirect();
    expect($storage->refresh()->status)->toBe(StorageStatus::Ready);
    $this->actingAs($this->admin)->get(route('storage.show', $storage))->assertInertia(fn ($page) => $page->component('storage/show')->whereNot('page.removeBlocked', null)->where('page.storage.services.0.name', 'postgres'));

    $volume->forceFill(['storage_id' => null])->save();
    $this->post(route('storage.detach', $storage));
    expect($storage->refresh()->status)->toBe(StorageStatus::Detached)->and(StorageServer::query()->sole()->in_use)->toBeTrue();
    Storages::report($this->server, ['storages' => []]);
    // The server let go of it: now it is safe to take out.
    expect(StorageServer::query()->sole()->in_use)->toBeFalse();
    $this->post(route('storage.attach', $storage));
    expect($storage->refresh()->status)->toBe(StorageStatus::Ready);
    $this->delete(route('storage.destroy', $storage))->assertRedirect(route('storage.index'));
    expect($storage->refresh()->status)->toBe(StorageStatus::Removed);
    $this->get(route('storage.show', $storage))->assertNotFound();
});

it('gives a server without storages the same state as before', function (): void {
    $document = function (): string {
        $state = Projects::nodeState($this->server);
        unset($state['version'], $state['issuedAt']);

        return json_encode($state, JSON_THROW_ON_ERROR);
    };
    Projects::postgres(Projects::create($this->team));
    resolve(RenderNodeState::class)->handle($this->server);
    $with = $document();
    $this->server->refresh()->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features, [DaemonFeature::Storage->value]))])->save();
    resolve(RenderNodeState::class)->handle($this->server);

    expect($document())->toBe($with)->and($with)->not->toContain('storage');
});

it('creates no new state while a server with data on a storage can’t use it', function (): void {
    $storage = Storages::ready($this->server);
    $service = Projects::postgres(Projects::create($this->team));
    Volume::query()->whereHas('serviceInstance', fn (Builder $q) => $q->where('service_id', $service->id))->update(['server_id' => $this->server->id, 'storage_id' => $storage->id]);
    resolve(RenderNodeState::class)->handle($this->server);
    $before = $this->server->refresh()->desired_version;
    expect($before)->toBeGreaterThan(0);
    $this->server->forceFill(['daemon_features' => []])->save();
    resolve(RenderNodeState::class)->handle($this->server);

    expect($this->server->refresh()->desired_version)->toBe($before);
});

it('suggests a name no other storage has', function (): void {
    Storages::ready($this->server, 'data-disk');
    Storages::report($this->server, ['found' => [Storages::blank()]]);

    $this->actingAs($this->admin)->get('/storage')->assertInertia(fn ($page) => $page->component('storage/index')->where('page.servers.0.found.0.suggestedName', 'data-disk-2'));
});
