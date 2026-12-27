<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CopyEnvironmentIntent;
use App\Actions\Servers\PrepareNodeStateRender;
use App\Actions\Servers\RecordReport;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\Report;
use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\DiskUsageData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\HostStatusData;
use App\Data\Servers\Host\VolumeUsageData;
use App\Enums\Alerts\AlertKind;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertStatus;
use App\Enums\AuditAction;
use App\Enums\Buckets\BucketStandbyStatus;
use App\Enums\DaemonFeature;
use App\Enums\EnvironmentKind;
use App\Enums\Mesh\MeshMode;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\AuditEvent;
use App\Models\Buckets\BucketStandby;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\Buckets\BucketStorageView;
use Carbon\CarbonImmutable;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;
use Tests\Support\Storages;

/*
| A standby copy of a Bucket service on another server (D160): who can set
| it up where, the copy's workload and the primary's mirror in the two
| NodeStates, reports that move it along, alerts, and the switch to the copy
| while the bucket's server is offline.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now(), 'mesh_mode' => MeshMode::Embedded])->save();
    $features = [DaemonFeature::BucketService->value, DaemonFeature::BucketMirror->value];

    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    [$a] = Projects::server($this->team);
    [$b] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.9');
    $a->forceFill(['name' => 'server-1', 'mesh_ip' => '100.64.0.1', 'daemon_features' => $features])->save();
    $b->forceFill(['name' => 'server-2', 'mesh_ip' => '100.64.0.2', 'daemon_features' => $features])->save();
    $this->a = $a->refresh();
    $this->b = $b->refresh();

    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->actingAs($this->developer)->post(route('projects.services.store', [$this->project, $this->production]), [
        'name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'uploads'], ['name' => 'avatars', 'public' => true]],
    ])->assertRedirect();
    $this->storage = Service::query()->where('slug', 'storage')->sole();
    $this->instance = ServiceInstance::query()->where('service_id', $this->storage->id)->sole();

    // Deployed on server-1 (server-2 runs no apps while it's placed).
    $this->b->forceFill(['roles' => [ServerRole::Build->value]])->save();
    resolve(DeployEnvironment::class)->handle($this->production->refresh(), null, AuditActor::system());

    for ($i = 0; $i < 3; $i++) {
        Projects::report($this->a);
    }

    $this->b->forceFill(['roles' => [ServerRole::Runtime->value]])->save();
    $this->b->refresh();
    $this->instance->refresh();
    $this->route = [$this->project, $this->production, $this->storage];
});

/**
 * @return array<string, mixed>
 */
function bsRender(Server $server): array
{
    resolve(PrepareNodeStateRender::class)->handle($server->refresh());
    $render = resolve(RenderNodeState::class)->handle($server->refresh());
    expect($render->error)->toBeNull();
    $document = $render->version->document;
    expect(ProtocolSchemas::errors('node-state', $document))->toBe([]);

    return json_decode($document, true, 64, JSON_THROW_ON_ERROR);
}

function bsPrimary(ServiceInstance $instance): Placement
{
    return Placement::query()->where('service_instance_id', $instance->id)->where('deployment_id', $instance->refresh()->active_deployment_id)->sole();
}

/**
 * Report.bucketMirrors of $server for $instance.
 *
 * @param  array<string, mixed>  $mirror
 */
function bsReport(Server $server, ServiceInstance $instance, array $mirror): void
{
    resolve(RecordReport::class)->handle($server->refresh(), Report::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1',
        'kind' => 'Report',
        'serverId' => $server->public_id,
        'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'seq' => (int) (microtime(true) * 1_000_000),
        'full' => true,
        'appliedVersion' => $server->desired_version,
        'workloads' => [],
        'bucketMirrors' => [[
            'id' => $instance->public_id, 'state' => 'idle', 'objects' => 100, 'bytes' => 4096,
            'objectsBehind' => 0, 'bytesBehind' => 0, 'pendingDeletes' => 0, ...$mirror,
        ]],
    ]));
}

function bsKeep(object $test, ?Server $server = null): BucketStandby
{
    $test->actingAs($test->developer)
        ->post(route('projects.services.copy.store', $test->route), ['server' => ($server ?? $test->b)->public_id])
        ->assertRedirect()->assertSessionHasNoErrors();

    return BucketStandby::query()->sole();
}

test('the bucket runs on server-1 with the mirror feature', function (): void {
    expect(bsPrimary($this->instance)->server_id)->toBe($this->a->id)
        ->and(Volume::query()->where('service_instance_id', $this->instance->id)->sole()->server_id)->toBe($this->a->id);
});

test('a copy is refused for viewers, the bucket\'s own server, previews, older servers, a provider and too little disk', function (): void {
    $url = route('projects.services.copy.store', $this->route);

    $this->actingAs($this->viewer)->post($url, ['server' => $this->b->public_id])->assertForbidden();
    $this->actingAs($this->developer)->post($url, ['server' => $this->a->public_id])->assertSessionHasErrors(['server' => 'The bucket’s files are already on server-1. Pick another server.']);

    $this->b->forceFill(['daemon_features' => [DaemonFeature::BucketService->value]])->save();
    $this->actingAs($this->developer)->post($url, ['server' => $this->b->public_id])->assertSessionHasErrors(['server' => 'Update launchroom on server-2 first.']);
    $this->b->forceFill(['daemon_features' => [DaemonFeature::BucketService->value, DaemonFeature::BucketMirror->value]])->save();

    $this->b->forceFill(['roles' => [ServerRole::Build->value]])->save();
    $this->actingAs($this->developer)->post($url, ['server' => $this->b->public_id])->assertSessionHasErrors(['server' => 'server-2 doesn’t run apps.']);
    $this->b->forceFill(['roles' => [ServerRole::Runtime->value]])->save();

    $this->b->forceFill(['status' => ServerStatus::Offline])->save();
    $this->actingAs($this->developer)->post($url, ['server' => $this->b->public_id])->assertSessionHasErrors(['server' => 'server-2 is offline.']);
    $this->b->forceFill(['status' => ServerStatus::Online])->save();

    // The bucket holds 10 GB; server-2 has 5 GB free.
    $volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $this->a->forceFill(['host_status' => new HostStatusData(4, 8192, 40000, 20000, '0.9.0', health: new HostHealthData(disk: new DiskBreakdownData(now()->toIso8601String(), [new VolumeUsageData($volume->public_id, 10240)])))])->save();
    $this->b->forceFill(['host_status' => new HostStatusData(4, 8192, 20000, 5000, '0.9.0', health: new HostHealthData(dockerDisk: new DiskUsageData(20000, 5000)))])->save();
    $this->actingAs($this->developer)->post($url, ['server' => $this->b->public_id])->assertSessionHasErrors(['server' => 'server-2 has too little free disk.']);
    $settings = resolve(BucketStorageView::class)->for($this->instance->refresh(), $this->developer);
    expect($settings?->copy?->sizeMb)->toBe(10240)
        ->and($settings?->copy?->servers[0]->needMb)->toBe((int) ceil(10240 * 1.1) + 1024)
        ->and($settings?->copy?->servers[0]->freeMb)->toBe(5000);

    // Files at a provider keep no copy.
    $this->instance->forceFill(['storage_provider' => 'r2'])->save();
    $this->actingAs($this->developer)->post($url, ['server' => $this->b->public_id])->assertSessionHasErrors(['server' => 'A provider keeps these files, so there is no copy on another server.']);

    expect(BucketStandby::query()->count())->toBe(0);
});

test('previews never keep a copy', function (): void {
    $preview = Environment::query()->create([
        'team_id' => $this->team->id, 'project_id' => $this->project->id, 'name' => 'pr-1', 'slug' => 'pr-1',
        'kind' => EnvironmentKind::Preview, 'base_environment_id' => $this->production->id, 'network_subnet' => '10.231.40.0/24',
    ]);
    resolve(CopyEnvironmentIntent::class)->handle($this->production, $preview);
    $instance = ServiceInstance::query()->where('environment_id', $preview->id)->where('service_id', $this->storage->id)->sole();

    $this->actingAs($this->developer)->post(route('projects.services.copy.store', [$this->project, $preview, $this->storage]), ['server' => $this->b->public_id])
        ->assertSessionHasErrors(['server' => 'Previews don’t keep a copy on another server.']);
    expect(resolve(BucketStorageView::class)->for($instance, $this->developer)?->copy)->toBeNull();
});

test('the copy runs on server-2 without an alias, published on the mesh for server-1 only, and server-1 keeps it in sync', function (): void {
    $standby = bsKeep($this);

    expect($standby->status)->toBe(BucketStandbyStatus::Copying)
        ->and($standby->server_id)->toBe($this->b->id)
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceBucketCopyAdded->value)->sole()->meta)->toMatchArray(['server' => $this->b->public_id]);

    $copySide = bsRender($this->b);
    $standby->refresh();
    $workload = collect($copySide['workloads'])->firstWhere('id', $standby->workload_id);
    $volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $primary = bsPrimary($this->instance);
    $primaryWorkload = collect(bsRender($this->a)['workloads'])->firstWhere('id', $primary->workload_id);

    expect($standby->mesh_port)->toBeGreaterThanOrEqual(31000)
        ->and($workload)->not->toBeNull()
        ->and($workload['image'])->toBe($primaryWorkload['image'])
        ->and($workload['networks'][0]['aliases'])->toBe([])
        ->and($workload['publishOnMesh'])->toBe(['port' => $standby->mesh_port])
        ->and($workload['mounts'][0]['volume'])->toBe($volume->public_id)
        ->and($workload['buckets']['buckets'])->toBe($primaryWorkload['buckets']['buckets'])
        ->and(collect($copySide['volumes'])->firstWhere('id', $volume->public_id)['name'])->toBe($volume->dockerName())
        ->and($copySide['firewall']['meshAllow'])->toContain(['port' => $standby->mesh_port, 'from' => ['100.64.0.1']])
        ->and($copySide['bucketMirrors'] ?? null)->toBeNull();

    $primarySide = bsRender($this->a);
    expect($primarySide['bucketMirrors'])->toBe([[
        'id' => $this->instance->public_id,
        'workload' => $primary->workload_id,
        'target' => "100.64.0.2:{$standby->mesh_port}",
        'targetServer' => $this->b->public_id,
        'interval' => '1m',
    ]]);

    // Without the feature on server-1, no mirror is sent.
    $this->a->forceFill(['daemon_features' => [DaemonFeature::BucketService->value]])->save();
    expect(bsRender($this->a)['bucketMirrors'] ?? null)->toBeNull();
});

test('reports move the copy along: active after the first pass, the guard, a confirmation and failures', function (): void {
    $standby = bsKeep($this);
    bsRender($this->b);
    bsRender($this->a);

    // A pass runs: still copying.
    bsReport($this->a, $this->instance, ['state' => 'syncing', 'objectsBehind' => 40, 'bytesBehind' => 1024]);
    expect($standby->refresh()->status)->toBe(BucketStandbyStatus::Copying)->and($standby->objects_behind)->toBe(40);

    // A server that doesn't run the bucket can't report on it.
    bsReport($this->b, $this->instance, ['lastSyncedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z')]);
    expect($standby->refresh()->status)->toBe(BucketStandbyStatus::Copying);

    $synced = now()->subSeconds(20)->utc()->format('Y-m-d\TH:i:s\Z');
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $synced, 'lastPassAt' => $synced]);
    expect($standby->refresh()->status)->toBe(BucketStandbyStatus::Active)->and($standby->last_synced_at?->toIso8601ZuluString())->toBe($synced);

    // The guard holds 1,240 deletions back.
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $synced, 'guard' => true, 'pendingDeletes' => 1240]);
    expect($standby->refresh()->guard_since)->not->toBeNull()->and($standby->pending_deletes)->toBe(1240);

    $this->actingAs($this->viewer)->post(route('projects.services.copy.deletes', $this->route))->assertForbidden();
    $this->actingAs($this->developer)->post(route('projects.services.copy.deletes', $this->route))->assertRedirect()->assertSessionHasNoErrors();
    expect($standby->refresh()->approved_deletes)->toBe(1240)
        ->and(bsRender($this->a)['bucketMirrors'][0]['approvedDeletes'])->toBe(1240);

    // The next complete pass deleted them: the approval ends.
    $this->travel(2)->minutes();
    $later = now()->utc()->format('Y-m-d\TH:i:s\Z');
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $later]);
    expect($standby->refresh()->approved_deletes)->toBeNull()->and($standby->guard_since)->toBeNull()
        ->and(bsRender($this->a)['bucketMirrors'][0])->not->toHaveKey('approvedDeletes');

    // Failing.
    bsReport($this->a, $this->instance, ['state' => 'failing', 'lastSyncedAt' => $later, 'error' => 'can\'t reach the copy: connection refused', 'errorSince' => $later]);
    expect($standby->refresh()->error)->toBe('can\'t reach the copy: connection refused')->and($standby->error_since)->not->toBeNull();
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $later]);
    expect($standby->refresh()->error)->toBeNull();
});

test('a copy behind for 30 minutes and held deletions alert, and resolve by themselves', function (): void {
    $standby = bsKeep($this);
    $synced = now()->utc()->format('Y-m-d\TH:i:s\Z');
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $synced]);

    resolve(EvaluateAlertConditions::class)->handle();
    expect(Alert::query()->where('rule', AlertRule::BucketCopy->value)->count())->toBe(0);

    $this->travel(31)->minutes();
    resolve(EvaluateAlertConditions::class)->handle();
    $behind = Alert::query()->where('rule', AlertRule::BucketCopy->value)->sole();
    expect($behind->status)->toBe(AlertStatus::Firing)
        ->and($behind->kind)->toBe(AlertKind::CopyBehind)
        ->and($behind->title)->toBe('The copy of storage on server-2 is 31 minutes behind');

    bsReport($this->a, $this->instance, ['lastSyncedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'guard' => true, 'pendingDeletes' => 50]);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($behind->refresh()->status)->toBe(AlertStatus::Resolved)
        ->and(Alert::query()->where('rule', AlertRule::BucketCopy->value)->where('status', AlertStatus::Firing->value)->sole()->kind)->toBe(AlertKind::DeletionsHeld);

    bsReport($this->a, $this->instance, ['lastSyncedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z')]);
    resolve(EvaluateAlertConditions::class)->handle();
    expect(Alert::query()->where('rule', AlertRule::BucketCopy->value)->where('status', AlertStatus::Firing->value)->count())->toBe(0)
        ->and($standby->refresh()->guard_since)->toBeNull();
});

test('the copy takes over while server-1 is offline, and server-1 becomes the copy when it returns', function (): void {
    $standby = bsKeep($this);
    bsRender($this->b);
    bsRender($this->a);
    $use = route('projects.services.copy.use', $this->route);

    // Not before a pass completed, and not while server-1 is online.
    $this->a->forceFill(['status' => ServerStatus::Offline, 'last_seen_at' => now()])->save();
    $this->actingAs($this->developer)->post($use)->assertSessionHasErrors();
    $this->a->forceFill(['status' => ServerStatus::Online])->save();
    $synced = now()->subMinutes(3)->utc()->format('Y-m-d\TH:i:s\Z');
    bsReport($this->a, $this->instance, ['lastSyncedAt' => $synced, 'objectsBehind' => 12, 'bytesBehind' => 40960]);
    $this->actingAs($this->developer)->post($use)->assertSessionHasErrors();
    $this->actingAs($this->viewer)->post($use)->assertForbidden();

    $this->a->forceFill(['status' => ServerStatus::Offline, 'last_seen_at' => now()->subMinute()])->save();
    $old = bsPrimary($this->instance);
    $this->actingAs($this->developer)->post($use)->assertRedirect()->assertSessionHasNoErrors();

    $placement = bsPrimary($this->instance);
    $standby->refresh();
    expect($placement->server_id)->toBe($this->b->id)
        ->and($placement->workload_id)->not->toBe($old->workload_id)
        ->and(Placement::query()->where('service_instance_id', $this->instance->id)->where('server_id', $this->a->id)->exists())->toBeFalse()
        ->and(Volume::query()->where('service_instance_id', $this->instance->id)->sole()->server_id)->toBe($this->b->id)
        ->and($standby->server_id)->toBe($this->a->id)
        ->and($standby->status)->toBe(BucketStandbyStatus::Rejoining)
        ->and($standby->reclaim)->toBeTrue()
        ->and($standby->failed_over_from_server_id)->toBe($this->a->id)
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceBucketCopyUsed->value)->sole()->meta)->toMatchArray(['objectsBehind' => 12, 'lastSyncedAt' => CarbonImmutable::parse($synced)->toIso8601String()]);

    // server-2 runs the bucket and syncs to server-1 with reclaim; server-1's state has the copy.
    $newPrimary = bsRender($this->b);
    $this->a->forceFill(['status' => ServerStatus::Online])->save();
    $copySide = bsRender($this->a);
    $standby->refresh();
    expect(collect($newPrimary['workloads'])->pluck('id')->all())->toContain($placement->workload_id)
        ->and(collect($copySide['workloads'])->pluck('id')->all())->toContain($standby->workload_id)->not->toContain($old->workload_id)
        ->and(collect($copySide['workloads'])->firstWhere('id', $standby->workload_id)['networks'][0]['aliases'])->toBe([]);
    $mirror = bsRender($this->b)['bucketMirrors'][0];
    expect($mirror['workload'])->toBe($placement->workload_id)
        ->and($mirror['target'])->toBe("100.64.0.1:{$standby->mesh_port}")
        ->and($mirror['reclaim'])->toBeTrue();

    // Reclaimed and a pass since: active again, no more reclaim.
    $this->travel(1)->minutes();
    $now = now()->utc()->format('Y-m-d\TH:i:s\Z');
    bsReport($this->b, $this->instance, ['lastSyncedAt' => $now, 'reclaimedAt' => $now, 'reclaimed' => 3]);
    expect($standby->refresh()->status)->toBe(BucketStandbyStatus::Active)
        ->and($standby->reclaim)->toBeFalse()
        ->and(bsRender($this->b)['bucketMirrors'][0])->not->toHaveKey('reclaim');
});

test('stopping the copy drops its workload and the mirror', function (): void {
    $standby = bsKeep($this);
    bsRender($this->b);

    $this->actingAs($this->viewer)->delete(route('projects.services.copy.destroy', $this->route))->assertForbidden();
    $this->actingAs($this->developer)->delete(route('projects.services.copy.destroy', $this->route))->assertRedirect()->assertSessionHasNoErrors();

    expect(BucketStandby::query()->count())->toBe(0)
        ->and(collect(bsRender($this->b)['workloads'])->pluck('id')->all())->not->toContain($standby->workload_id)
        ->and(bsRender($this->a)['bucketMirrors'] ?? null)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceBucketCopyRemoved->value)->exists())->toBeTrue();
});

test('the settings show the copy, never more than the team sees', function (): void {
    bsKeep($this);
    $settings = resolve(BucketStorageView::class)->for($this->instance->refresh(), $this->viewer);

    expect($settings?->copy?->copy?->server)->toBe('server-2')
        ->and($settings?->copy?->copy?->status)->toBe(BucketStandbyStatus::Copying)
        ->and($settings?->copy?->primary)->toBe('server-1')
        ->and($settings?->copy?->canManage)->toBeFalse();
});

test('a copy that takes over is on the other server’s built-in disk, whatever storage the bucket was on (D170)', function (): void {
    bsKeep($this);
    bsRender($this->b);
    bsRender($this->a);
    Storages::enable($this->a);
    $storage = Storages::ready($this->a, 'cabinet');
    $volume = Volume::query()->where('service_instance_id', $this->instance->id)->sole();
    $volume->forceFill(['storage_id' => $storage->id, 'docker_name' => Volume::freshDockerName()])->save();
    $name = $volume->dockerName();
    bsReport($this->a, $this->instance, ['lastSyncedAt' => now()->subMinutes(3)->utc()->format('Y-m-d\TH:i:s\Z'), 'objectsBehind' => 0, 'bytesBehind' => 0]);
    $this->a->refresh()->forceFill(['status' => ServerStatus::Offline, 'last_seen_at' => now()->subMinute()])->save();
    $this->actingAs($this->developer)->post(route('projects.services.copy.use', $this->route))->assertSessionHasNoErrors();

    $volume->refresh();
    $copy = VolumeCopy::query()->sole();
    expect($volume->server_id)->toBe($this->b->id)->and($volume->storage_id)->toBeNull()->and($volume->dockerName())->toBe($volume->derivedDockerName())
        ->and($copy->docker_name)->toBe($name)->and($copy->storage_id)->toBe($storage->id)->and($copy->server_id)->toBe($this->a->id);
});
