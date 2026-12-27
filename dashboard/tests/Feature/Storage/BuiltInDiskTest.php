<?php

declare(strict_types=1);

use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\DiskUsageData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\HostStatusData;
use App\Enums\DaemonTaskStatus;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageMoveStatus;
use App\Enums\TeamRole;
use App\Jobs\Storage\AdvanceStorageMovesJob;
use App\Models\DaemonTask;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| The page of a server's built-in disk (D170, docs/08 §27): what is on that
| disk and only there, and who may see and change it.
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
    $this->url = route('storage.servers.show', $this->server);
    $this->copy = fn (?int $storage): bool => (new VolumeCopy)->forceFill([
        'team_id' => $this->team->id, 'server_id' => $this->server->id, 'storage_id' => $storage, 'volume_id' => $this->volume->id, 'volume_public_id' => $this->volume->public_id,
        'service_public_id' => 'svc_x', 'environment_public_id' => 'env_x', 'docker_name' => Volume::freshDockerName(), 'label' => 'web in Shop / production', 'reason' => 'moved', 'size_bytes' => 700,
    ])->save();
    $this->retired = fn (?int $storage) => VolumeRetirement::query()->create([
        'team_id' => $this->team->id, 'server_id' => $this->server->id, 'storage_id' => $storage, 'volume_public_id' => PublicId::generate(Volume::publicIdPrefix()), 'docker_name' => Volume::freshDockerName(),
        'label' => $storage === null ? 'old here' : 'old there', 'service_public_id' => 'svc_01MATM69AB3H48G449P0ZK9CGJ', 'environment_public_id' => 'env_01MATM693RJF6KETPWXPJCSSW5', 'mount_path' => '/data', 'reason' => 'service_removed', 'retain_until' => now()->addDays(7),
    ]);
});

it('shows what is on the built-in disk and nothing from other storage', function (): void {
    $storage = Storages::ready($this->server, 'fast-disk');
    ($this->copy)(null);
    ($this->copy)($storage->id);
    ($this->retired)(null);
    ($this->retired)($storage->id);
    $this->server->forceFill(['host_status' => new HostStatusData(4, 8192, 200_000, 20_000, '0.9.0', health: new HostHealthData(
        dockerDisk: new DiskUsageData(200_000, 20_000),
        buildCacheMb: 4_000,
        disk: new DiskBreakdownData(now()->toIso8601String(), []),
    ))])->save();

    $this->actingAs(memberOf($this->team, TeamRole::Admin))->get($this->url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('storage/built-in')
        ->where('page.host.name', $this->server->name)
        ->where('page.host.href', "/storage/servers/{$this->server->public_id}")
        ->where('page.host.serverHref', "/servers/{$this->server->public_id}")
        ->where('page.host.status', 'online')
        ->where('page.host.totalBytes', 200_000 * 1024 * 1024)
        ->has('page.host.services', 1)
        ->where('page.host.services.0.bytes', 5_000_000)
        ->has('page.host.copies', 1)
        ->has('page.retired', 1)
        ->where('page.retired.0.label', 'old here')
        ->where('page.disk.buildCacheMb', 4_000)
        ->where('page.disk.storages', [])
        ->where('page.moves', [])
        ->missing('suggestions'));
});

it('shows a move from or to it, and not one between other storages', function (): void {
    $storage = Storages::ready($this->server, 'fast-disk');
    $this->actingAs(memberOf($this->team, TeamRole::Admin));
    $this->post(route('services.storage-move.store', $this->instance), ['storage' => $storage->public_id])->assertSessionHasNoErrors();
    $this->get($this->url)->assertInertia(fn ($page) => $page->has('page.moves', 1));

    // Another server's built-in disk has nothing to do with it.
    [$other] = Storages::server($this->team);
    $this->get(route('storage.servers.show', $other))->assertInertia(fn ($page) => $page->where('page.moves', [])->where('page.host.services', []));

    DB::table('storage_move_volumes')->update(['from_storage_id' => $storage->id]);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('page.moves', []));
    DB::table('storage_moves')->update(['to_storage_id' => null]);
    $this->get($this->url)->assertInertia(fn ($page) => $page->has('page.moves', 1));
    DB::table('storage_moves')->update(['status' => StorageMoveStatus::Cancelled->value]);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('page.moves', []));
});

it('tests the speed with the server’s own test', function (): void {
    $this->actingAs(memberOf($this->team, TeamRole::Admin));
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('page.canTest', true)->where('page.testing', false)->where('page.host.speed', null));
    $this->post(route('servers.test.store', $this->server))->assertRedirect();
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('page.testing', true));
    DaemonTask::query()->where('type', 'server_test')->update(['status' => DaemonTaskStatus::Failed->value]);
    $this->get($this->url)->assertInertia(fn ($page) => $page->where('page.testing', false)->where('page.testFailed', true));
});

test('members see it, who manages servers changes it', function (TeamRole $role, bool $manage): void {
    $this->actingAs(memberOf($this->team, $role))->get($this->url)->assertOk()->assertInertia(fn ($page) => $page
        ->where('page.can.manage', $manage)
        ->where('page.can.move', $manage)
        ->where('page.canTest', $manage)
        ->where('page.disk.canFreeSpace', $manage));
})->with([
    [TeamRole::Owner, true],
    [TeamRole::Admin, true],
    [TeamRole::Developer, false],
    [TeamRole::Viewer, false],
]);

test('another team’s server, a revoked one and a storage’s id aren’t found', function (): void {
    $this->get($this->url)->assertRedirect(route('login'));
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->get($this->url)->assertNotFound();

    $this->actingAs(memberOf($this->team, TeamRole::Owner));
    $this->get('/storage/servers/'.Storages::ready($this->server, 'fast-disk')->public_id)->assertNotFound();
    $this->server->forceFill(['status' => ServerStatus::Revoked])->save();
    $this->get($this->url)->assertNotFound();
});

test('the page and the list ask a fixed number of queries for more services and disks', function (): void {
    $this->actingAs(memberOf($this->team, TeamRole::Admin));
    $count = function (string $url): int {
        $this->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    Storages::ready($this->server, 'fast-disk');
    ($this->copy)(null);
    ($this->retired)(null);
    $page = $count($this->url);
    $list = $count(route('storage.index'));

    [, , , $second] = VolumeServices::runningApp($this->team, ...Storages::server($this->team));
    Volume::query()->where('service_instance_id', $second->id)->update(['server_id' => $this->server->id]);
    Storages::ready($this->server, 'more-disk');
    ($this->copy)(null);
    ($this->retired)(null);
    DB::table('servers')->where('id', '!=', $this->server->id)->update(['status' => ServerStatus::Revoked->value]);

    expect($count($this->url))->toBe($page)
        ->and($page)->toBeLessThanOrEqual(50)
        ->and($count(route('storage.index')))->toBeLessThanOrEqual($list + 1);
});
