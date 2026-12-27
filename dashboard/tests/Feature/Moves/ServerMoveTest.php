<?php

declare(strict_types=1);

use App\Actions\Backups\StartServiceBackup;
use App\Actions\Connections\CreateConnection;
use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\AttemptRedeploy;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Moves\AdvanceServerMoves;
use App\Actions\Moves\PrebuildForPlatform;
use App\Actions\Moves\StopMoveItem;
use App\Actions\Servers\RetireServer;
use App\Actions\Services\StopService;
use App\Actions\Transfers\AdvanceImports;
use App\Contracts\DnsResolver;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Servers\HostFactsData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupSubject;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentStatus;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\Transfers\ImportRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditEvent;
use App\Models\Backups\BackupRun;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Transfers\DataExportRun;
use App\Models\Transfers\DataImportRun;
use App\Models\Volume;
use App\Queries\ServicesOnServer;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Moves\MovePlanner;
use App\Services\Transfers\ImportTarget;
use App\Support\Refusal;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\AppUpdates;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\Transfers;
use Tests\Support\VolumeServices;
use Tests\TestCase;

/*
| Move to another server (D56, docs/14 §13.2): everything on an online
| server moves to another one while it keeps running. Stateless services
| are redeployed first (the source drains); then each database stops its
| apps, is copied through the dashboard with the D55 export/import tasks
| and starts on the target; finally the source is retired.
*/

function movable(Server $server): Server
{
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::PreparedVolumes->value]])->save();

    return $server->refresh();
}

/**
 * Reports every server with its workloads (draining ones stop), a few times
 * so deployments and moves can follow each other.
 *
 * @param  list<Server>  $servers
 * @param  array<string, string>  $phases
 */
function settleServers(array $servers, int $rounds = 3, array $phases = []): void
{
    for ($i = 0; $i < $rounds; $i++) {
        foreach ($servers as $server) {
            Projects::report($server, phases: $phases);
            Projects::loadsImages($server);
        }

        resolve(AdvanceServerMoves::class)->handle();
    }
}

/**
 * launchroomd on $server leases the export, uploads $bytes and finishes it.
 */
function daemonExports(TestCase $test, Server $server, string $bytes): void
{
    $task = VolumeServices::lease($server, DaemonTaskType::DbExport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    $daemon = Transfers::daemon($server);

    foreach (str_split($bytes, Transfers::CHUNK) as $index => $chunk) {
        $daemon->send($test, 'PUT', "/daemon/v1/transfers/{$spec['transfer']['id']}/chunks/{$index}", $chunk, ['Content-Type' => 'application/octet-stream'])->assertNoContent();
    }

    VolumeServices::finish($server, $task, 'succeeded', ['dataExport' => ['format' => 'postgres_custom', 'sizeBytes' => strlen($bytes), 'chunks' => count(str_split($bytes, Transfers::CHUNK)), 'sha256' => Transfers::digest($bytes), 'durationMs' => 900]]);
}

/**
 * launchroomd stopped every workload of $instance (it was held).
 */
function stopped(ServiceInstance $instance): void
{
    $placements = Placement::query()->where('service_instance_id', $instance->id)->with('server')->get();

    foreach ($placements->groupBy('server_id') as $onServer) {
        Projects::report($onServer->first()->server, phases: $onServer->mapWithKeys(fn (Placement $placement): array => [$placement->workload_id => 'exited'])->all());
    }

    resolve(AdvanceServerMoves::class)->handle();
}

/**
 * Every workload of $instance reported stopped.
 *
 * @return array<string, string>
 */
function exited(ServiceInstance $instance): array
{
    return Placement::query()->where('service_instance_id', $instance->id)->pluck('workload_id')->mapWithKeys(fn (string $id): array => [$id => 'exited'])->all();
}

function workloadOn(ServiceInstance $instance, Server $server): ?Placement
{
    return Placement::query()->where('service_instance_id', $instance->id)->where('server_id', $server->id)->first();
}

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    Transfers::useTempStore();

    $this->team = Team::factory()->create();
    [$source] = Projects::server($this->team);
    $this->source = movable($source);
    $this->source->forceFill(['name' => 'droplet', 'labels' => ['zone' => 'ams3']])->save();
    Projects::inMesh($this->source, '100.64.0.1');
    $project = Projects::create($this->team, 'shop');
    $postgres = Projects::postgres($project);
    $web = Projects::image($project, 'web');
    resolve(CreateConnection::class)->handle($web, $postgres, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    $environment = $project->production()->sole();
    resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());

    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->source);
    }

    $this->postgres = ServiceInstance::query()->where('service_id', $postgres->id)->sole();
    $this->web = ServiceInstance::query()->where('service_id', $web->id)->sole();
    [$target] = Projects::server($this->team, [ServerRole::Runtime, ServerRole::Build], ip: '203.0.113.8');
    $this->target = movable($target);
    $this->target->forceFill(['name' => 'netcup'])->save();
    Projects::inMesh($this->target, '100.64.0.2');
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now()])->save();
    $this->owner = memberOf($this->team, TeamRole::Owner);
});

test('the plan moves stateless services without downtime and stops each database briefly', function (): void {
    $this->actingAs($this->owner)->get(route('servers.move', [$this->source, 'target' => $this->target->public_id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/move')
            ->where('targetId', $this->target->public_id)
            ->where('plan.blockers', [])
            ->where('plan.addsEdge', true)
            ->where('plan.items.0.instanceId', $this->web->public_id)
            ->where('plan.items.0.kind', MoveItemKind::Stateless->value)
            ->where('plan.items.0.downtimeSeconds', 0)
            ->where('plan.items.1.instanceId', $this->postgres->public_id)
            ->where('plan.items.1.kind', MoveItemKind::Dump->value)
            ->where('plan.items.1.stops', ['web'])
            ->where('plan.dns', [])
            ->where('move', null));

    $this->actingAs(memberOf($this->team, TeamRole::Developer))->get(route('servers.move', $this->source))->assertForbidden();
});

test('a database too large for a dump goes as files between equal servers, and says why it can’t otherwise', function (): void {
    foreach ([$this->source, $this->target] as $server) {
        Storages::enable($server, 1_000_000, 900_000);
    }

    Volume::query()->where('service_instance_id', $this->postgres->id)->update(['size_bytes' => 300 * 1024 ** 3]);
    $source = DatabaseWorkloads::source($this->postgres);
    $digest = resolve(DatabaseEngines::class)->image($source)->digest;
    $item = fn () => collect(resolve(MovePlanner::class)->plan($this->source->refresh(), $this->target->refresh())->items)->firstWhere('service', 'postgres');
    $blockers = fn (): string => implode(' ', resolve(MovePlanner::class)->plan($this->source->refresh(), $this->target->refresh())->blockers);
    expect($digest)->not->toBeNull()->and($item()->kind)->toBe(MoveItemKind::Files)->and($blockers())->toBe('');

    // Another image there would open files it may not know.
    $deployment = Deployment::query()->findOrFail($this->postgres->active_deployment_id);
    $image = $deployment->image;
    $deployment->forceFill(['image' => 'docker.io/library/postgres@sha256:'.str_repeat('0', 64)])->saveQuietly();
    // Without a backup nobody knows how large its dump gets.
    $plan = resolve(MovePlanner::class)->plan($this->source->refresh(), $this->target->refresh());
    expect($plan->blockers)->toBe([])->and(implode(' ', $plan->warnings))->toContain('postgres may be too large');
    $destination = Backups::destination($this->team, $this->owner, makeDefault: true);
    $run = BackupRun::query()->create(['team_id' => $this->team->id, 'destination_id' => $destination->id, 'subject' => BackupSubject::Database, 'service_instance_id' => $this->postgres->id, 'reason' => BackupReason::Manual]);
    $run->forceFill(['status' => 'succeeded', 'size_bytes' => 200 * 1024 ** 3, 'finished_at' => now()])->saveQuietly();
    expect($item()->kind)->toBe(MoveItemKind::Dump)->and($blockers())->toContain('postgres is too large')->toContain('Redeploy it first')->toContain('Restore a backup on netcup instead');
    $deployment->forceFill(['image' => $image])->saveQuietly();

    $facts = $this->target->facts;
    $this->target->forceFill(['facts' => [...(array) $facts?->toArray(), 'arch' => 'riscv64']])->save();
    expect($blockers())->toContain('different processors');
    $this->target->forceFill(['facts' => $facts])->save();

    // Older launchroomd versions send nothing directly.
    movable($this->target);
    expect($blockers())->toContain('Settings → Updates');
});

test('a move is refused onto a server that can’t take it', function (): void {
    $planner = resolve(MovePlanner::class);

    // No apps there.
    $this->target->forceFill(['roles' => [ServerRole::Build->value]])->save();
    expect($planner->plan($this->source, $this->target->refresh())->blockers)->toContain('netcup doesn’t run apps. Turn on Run apps in its settings first.');

    // Too little disk for what the database's last backup weighed.
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value], 'host_status' => ['cpus' => 2, 'memoryMb' => 4096, 'diskTotalMb' => 1024, 'diskFreeMb' => 512, 'daemonVersion' => '0.4.0']])->save();
    Backups::destination($this->team, $this->owner, makeDefault: true);
    resolve(StartServiceBackup::class)->handle($this->postgres, BackupReason::Manual, $this->owner, AuditActor::user($this->owner));
    VolumeServices::backedUp($this->source, str_repeat('ab', 32));
    BackupRun::query()->update(['size_bytes' => 2_000_000_000]);
    expect(implode(' ', $planner->plan($this->source, $this->target->refresh())->blockers))->toContain('netcup has 537 MB free');

    // An old launchroomd that can't receive data.
    $this->target->forceFill(['host_status' => null, 'daemon_features' => []])->save();
    expect(implode(' ', $planner->plan($this->source, $this->target->refresh())->blockers))->toContain('netcup runs an older version');

    // The dashboard's own server moves through Settings → Move launchroom.
    movable($this->target);
    $this->source->forceFill(['is_control_plane' => true])->save();
    expect(implode(' ', $planner->plan($this->source->refresh(), $this->target->refresh())->blockers))->toContain('Settings → Move launchroom');
    $this->source->forceFill(['is_control_plane' => false])->save();

    // An offline source: that is Replace server.
    $this->source->refresh()->transitionTo(ServerStatus::Offline);
    expect(implode(' ', $planner->plan($this->source->refresh(), $this->target)->blockers))->toContain('use Replace server');

    // And the form refuses what the plan refuses.
    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertSessionHasErrors('target');
    expect(ServerMove::query()->exists())->toBeFalse();
});

test('the private network must be on before services move between servers', function (): void {
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => null])->save();

    expect(implode(' ', resolve(MovePlanner::class)->plan($this->source, $this->target)->blockers))->toContain('private network');
});

test('everything moves: apps first, then the database with a short stop, then the source is retired', function (): void {
    $url = route('servers.move.store', $this->source);
    $this->actingAs($this->owner)->post($url, ['target' => $this->target->public_id, 'confirmation' => 'nope'])->assertSessionHasErrors('confirmation');
    $this->actingAs($this->owner)
        ->post($url, ['target' => $this->target->public_id, 'backupFirst' => false, 'confirmation' => 'droplet'])
        ->assertRedirect(route('servers.move', $this->source));

    $move = ServerMove::query()->sole();
    [$webItem, $dbItem] = ServerMoveItem::query()->orderBy('position')->get()->all();
    expect($move->status)->toBe(ServerMoveStatus::Running)
        ->and($move->edge_added)->toBeTrue()
        ->and($this->target->refresh()->hasRole(ServerRole::Edge))->toBeTrue()
        ->and($webItem->status)->toBe(MoveItemStatus::Starting)
        // The database waits until its app runs on the target.
        ->and($dbItem->status)->toBe(MoveItemStatus::Pending)
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveStarted->value)->exists())->toBeTrue();

    // The web service starts on the target (the source drains); the old copy serves until then.
    settleServers([$this->target, $this->source]);
    expect($webItem->refresh()->status)->toBe(MoveItemStatus::Done)
        ->and(workloadOn($this->web, $this->target))->not->toBeNull()
        ->and($dbItem->refresh()->status)->toBe(MoveItemStatus::Stopping);

    // Its app is held while the database is copied.
    $webWorkload = workloadOn($this->web, $this->target);
    expect(collect(Projects::nodeState($this->target)['workloads'] ?? [])->pluck('id')->all())->not->toContain($webWorkload?->workload_id);
    stopped($this->web);
    expect($dbItem->refresh()->status)->toBe(MoveItemStatus::Exporting);

    // launchroomd on the source dumps it into the dashboard: no S3 involved.
    $bytes = Transfers::pgCustom('18.1', '18.1', Transfers::CHUNK + 321);
    daemonExports($this, $this->source, $bytes);
    resolve(AdvanceServerMoves::class)->handle();

    // Cutover: the volume belongs to the target; the database starts there empty.
    expect($dbItem->refresh()->status)->toBe(MoveItemStatus::Preparing)
        ->and($dbItem->copied_bytes)->toBe(strlen($bytes))
        ->and(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($this->target->id)
        ->and(workloadOn($this->postgres, $this->source))->toBeNull();

    // (Its app stays stopped: launchroomd reports it so.)
    settleServers([$this->target, $this->source], phases: exited($this->web));
    expect($dbItem->refresh()->status)->toBe(MoveItemStatus::Importing);
    $import = DataImportRun::query()->sole();
    expect($import->replace)->toBeTrue()
        ->and($import->server_id)->toBe($this->target->id);
    resolve(AdvanceImports::class)->handle();
    expect($import->refresh()->status)->toBe(ImportRunStatus::Importing);

    // launchroomd on the target reads the same file through the dashboard.
    $task = VolumeServices::lease($this->target, DaemonTaskType::DbImport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    $transfer = DataExportRun::query()->sole()->transfer;
    expect($spec['source']['file']['id'])->toBe($transfer?->public_id);
    $chunk = Transfers::daemon($this->target)->send($this, 'GET', "/daemon/v1/transfers/{$transfer?->public_id}/chunks/0")->assertOk();
    expect($chunk->getContent())->toBe(substr($bytes, 0, Transfers::CHUNK));
    // The source can't read it (no import task of its own).
    Transfers::daemon($this->source)->send($this, 'GET', "/daemon/v1/transfers/{$transfer?->public_id}/chunks/0")->assertNotFound();

    VolumeServices::finish($this->target, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'tables' => 3, 'sizeBytes' => 1000, 'serverVersion' => '18.1', 'format' => 'postgres_custom', 'readBytes' => strlen($bytes), 'durationMs' => 500]]);
    resolve(AdvanceServerMoves::class)->handle();

    expect($dbItem->refresh()->status)->toBe(MoveItemStatus::Done)
        ->and($move->refresh()->status)->toBe(ServerMoveStatus::Ready)
        // The app starts again, now against the database on the target.
        ->and(collect(Projects::nodeState($this->target)['workloads'] ?? [])->pluck('id')->all())->toContain($webWorkload?->workload_id)
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveItemFinished->value)->count())->toBe(2);

    // Retire: typed name, recent password; the target takes the source's place.
    $retire = route('servers.move.retire', [$this->source, $move->public_id]);
    $this->actingAs($this->owner)->post($retire, ['confirmation' => 'x'])->assertSessionHasErrors('confirmation');
    $this->actingAs($this->owner)->post($retire, ['confirmation' => 'droplet'])->assertRedirect();

    expect($move->refresh()->status)->toBe(ServerMoveStatus::Completed)
        ->and($this->source->refresh()->status)->toBe(ServerStatus::Revoked)
        ->and($this->source->replaced_by_server_id)->toBe($this->target->id)
        ->and($this->target->refresh()->roles->map(fn (ServerRole $role): string => $role->value)->sort()->values()->all())->toBe(['build', 'edge', 'runtime'])
        ->and($this->target->labels)->toBe(['zone' => 'ams3'])
        ->and(Projects::nodeState($this->source)['workloads'] ?? [])->toBe([])
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveCompleted->value)->exists())->toBeTrue();
});

test('a failed copy after the cutover puts the database back on the source, and a retry starts over', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertRedirect();
    settleServers([$this->target, $this->source]);
    $webWorkload = workloadOn($this->web, $this->target);
    stopped($this->web);
    daemonExports($this, $this->source, Transfers::pgCustom('18.1', '18.1'));
    resolve(AdvanceServerMoves::class)->handle();
    settleServers([$this->target, $this->source], phases: exited($this->web));
    resolve(AdvanceImports::class)->handle();

    $task = VolumeServices::lease($this->target, DaemonTaskType::DbImport);
    VolumeServices::finish($this->target, $task, 'failed', ['error' => 'pg_restore failed: out of disk space']);
    resolve(AdvanceServerMoves::class)->handle();

    $item = ServerMoveItem::query()->where('kind', MoveItemKind::Dump->value)->sole();
    expect($item->status)->toBe(MoveItemStatus::RollingBack)
        ->and($item->failed_step)->toBe('importing')
        ->and(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($this->source->id);

    settleServers([$this->source, $this->target]);
    expect($item->refresh()->status)->toBe(MoveItemStatus::Failed)
        ->and($item->message)->toContain('out of disk space')->toContain('runs on droplet again')
        ->and(workloadOn($this->postgres, $this->source))->not->toBeNull()
        ->and(workloadOn($this->postgres, $this->target))->toBeNull()
        // Its app is released (it runs against the database on the source again).
        ->and(collect(Projects::nodeState($this->target)['workloads'] ?? [])->pluck('id')->all())->toContain($webWorkload?->workload_id);

    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->source, ServerMove::query()->sole()->public_id, $item->public_id]))->assertRedirect();
    settleServers([$this->target], rounds: 1);
    expect($item->refresh()->status)->toBe(MoveItemStatus::Stopping)
        ->and($item->attempts)->toBe(2)
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveItemRetried->value)->exists())->toBeTrue();
});

test('cancelling before the copy keeps the database on the source; moved apps stay moved', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertRedirect();
    settleServers([$this->target, $this->source]);
    $move = ServerMove::query()->sole();

    $this->actingAs($this->owner)->post(route('servers.move.cancel', [$this->source, $move->public_id]))->assertRedirect();

    expect($move->refresh()->status)->toBe(ServerMoveStatus::Cancelled)
        ->and(ServerMoveItem::query()->where('kind', MoveItemKind::Stateless->value)->sole()->status)->toBe(MoveItemStatus::Done)
        ->and(ServerMoveItem::query()->where('kind', MoveItemKind::Dump->value)->sole()->status)->toBe(MoveItemStatus::Cancelled)
        ->and(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveCancelled->value)->count())->toBe(2);
    // Nothing is held any more, and the source takes new services again.
    expect(collect(Projects::nodeState($this->target)['workloads'] ?? [])->pluck('id')->all())->toContain(workloadOn($this->web, $this->target)?->workload_id);
});

test('a service with files is held while its volume is created on the target and copied in', function (): void {
    // Deployed on the source only.
    $this->target->forceFill(['roles' => [ServerRole::Build->value]])->save();
    [, , , $app] = VolumeServices::runningApp($this->team, $this->source, 'unused');
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value, ServerRole::Build->value]])->save();
    $this->target->refresh();
    $plan = resolve(MovePlanner::class)->plan($this->source, $this->target);
    $item = collect($plan->items)->firstWhere('instanceId', $app->public_id);
    expect($item?->kind)->toBe(MoveItemKind::Files);

    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertRedirect();

    // Simulate its turn: the database moved already.
    $files = ServerMoveItem::query()->where('service_instance_id', $app->id)->sole();
    ServerMoveItem::query()->where('kind', '!=', MoveItemKind::Files->value)->get()->each(function (ServerMoveItem $other): void {
        $other->forceFill(['status' => MoveItemStatus::Skipped->value])->saveQuietly();
    });
    resolve(AdvanceServerMoves::class)->handle();
    Projects::loadsImages($this->target);
    resolve(AdvanceServerMoves::class)->handle();
    expect($files->refresh()->status)->toBe(MoveItemStatus::Stopping)
        ->and(collect(Projects::nodeState($this->source)['workloads'] ?? [])->pluck('id')->all())->not->toContain(workloadOn($app, $this->source)?->workload_id);

    stopped($app);
    expect($files->refresh()->status)->toBe(MoveItemStatus::Exporting);

    $task = VolumeServices::lease($this->source, DaemonTaskType::VolumeExport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    $volume = Volume::query()->where('service_instance_id', $app->id)->sole();
    expect($spec['volume'])->toBe($volume->public_id);
    $tar = str_repeat('t', 4096);
    Transfers::daemon($this->source)->send($this, 'PUT', "/daemon/v1/transfers/{$spec['transfer']['id']}/chunks/0", $tar, ['Content-Type' => 'application/octet-stream'])->assertNoContent();
    VolumeServices::finish($this->source, $task, 'succeeded', ['dataExport' => ['format' => 'tar', 'compressed' => true, 'sizeBytes' => 4096, 'chunks' => 1, 'sha256' => Transfers::digest($tar), 'durationMs' => 10]]);
    resolve(AdvanceServerMoves::class)->handle();

    // The volume is declared on the target before the service runs there.
    expect($files->refresh()->status)->toBe(MoveItemStatus::Preparing)
        ->and(collect(Projects::nodeState($this->target)['volumes'] ?? [])->pluck('id')->all())->toContain($volume->public_id)
        ->and(workloadOn($app, $this->target))->toBeNull();
});

test('Redis and Valkey move as a copy of their stopped volume, though they take imports', function (): void {
    $project = Projects::create($this->team, 'cache');
    $valkey = Projects::database($project, 'valkey', '8');
    resolve(DeployEnvironment::class)->handle($project->production()->sole(), null, AuditActor::system());

    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->source);
    }

    $instance = ServiceInstance::query()->where('service_id', $valkey->id)->sole();
    // Its data lives on the source, wherever the scheduler put the new service.
    Volume::query()->where('service_instance_id', $instance->id)->update(['server_id' => $this->source->id]);

    expect(ImportTarget::accepts(DatabaseEngine::Valkey))->toBeTrue()
        ->and(MovePlanner::kindOf($instance->load('volumes'), $this->source))->toBe(MoveItemKind::Files)
        ->and(MovePlanner::kindOf($this->postgres->load('volumes'), $this->source))->toBe(MoveItemKind::Dump);
});

test('the source drains: new deployments go to the target while the move is open', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertRedirect();

    expect(workloadOn($this->web, $this->target))->not->toBeNull();
    // Another move of the same source is refused meanwhile.
    expect(implode(' ', resolve(MovePlanner::class)->plan($this->source, $this->target)->blockers))->toContain('already part of a move');
});

test('an architecture change rebuilds apps built from source for the target, and needs a builder for it', function (): void {
    $planner = resolve(MovePlanner::class);
    $this->source->forceFill(['facts' => new HostFactsData('host', 'linux', 'amd64', 4, 8192)])->save();
    $app = $this->web->service;
    $app->forceFill(['kind' => ServiceKind::App])->saveQuietly();
    Deployment::query()->whereKey($this->web->refresh()->active_deployment_id)->update(['plan' => json_encode(['platform' => 'linux/amd64'])]);

    $plan = $planner->plan($this->source->refresh(), $this->target);
    expect($plan->platformFrom)->toBe('linux/amd64')
        ->and($plan->platformTo)->toBe('linux/arm64')
        ->and(collect($plan->items)->firstWhere('instanceId', $this->web->public_id)?->rebuild)->toBeTrue()
        ->and($plan->blockers)->toBe([]);

    // Without a server that builds arm64, the move is refused up front.
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value]])->save();
    $this->source->forceFill(['roles' => [ServerRole::Edge->value, ServerRole::Runtime->value]])->save();
    expect(implode(' ', $planner->plan($this->source->refresh(), $this->target->refresh())->blockers))->toContain('No build server builds linux/arm64');

    expect(resolve(PrebuildForPlatform::class)->handle($this->web, 'linux/s390x', null))->toEqual(Refusal::on('platform', 'Unknown platform.'));
});

test('apps built from source are deployed again on the target, so the move needs an online build server even without an architecture change', function (): void {
    $planner = resolve(MovePlanner::class);
    $this->web->service->forceFill(['kind' => ServiceKind::App])->saveQuietly();
    $this->source->forceFill(['roles' => [ServerRole::Edge->value, ServerRole::Runtime->value]])->save();
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value]])->save();

    $blockers = $planner->plan($this->source->refresh(), $this->target->refresh())->blockers;
    expect(implode(' ', $blockers))->toContain('No build server is online. The move deploys 1 app from droplet again on netcup')
        ->and(implode(' ', $blockers))->toContain('turn on Build for netcup in Servers');

    // Refused when it starts, too (a server can go away after the plan was shown).
    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet'])
        ->assertSessionHasErrors('target');
    expect(ServerMove::query()->exists())->toBeFalse();

    // The target can build for itself once it has the role.
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value, ServerRole::Build->value]])->save();
    expect($planner->plan($this->source->refresh(), $this->target->refresh())->blockers)->toBe([]);
});

/**
 * Starts the move and fails the web service's deployment on the target
 * (its build broke there); returns the web item.
 */
function failWebOnTarget(TestCase $test): ServerMoveItem
{
    $test->actingAs($test->owner)
        ->post(route('servers.move.store', $test->source), ['target' => $test->target->public_id, 'backupFirst' => false, 'confirmation' => 'droplet'])
        ->assertRedirect();
    $item = ServerMoveItem::query()->where('service_instance_id', $test->web->id)->sole();
    Deployment::query()->whereKey($item->deployment_id)->update(['status' => DeploymentStatus::Failed->value, 'failure_message' => 'The build failed.']);
    resolve(AdvanceServerMoves::class)->handle();

    return $item->refresh();
}

test('a failed service can be left stopped from the move page: it stops with its processes and the move goes on without it', function (): void {
    $item = failWebOnTarget($this);
    expect($item->status)->toBe(MoveItemStatus::Failed);
    $move = ServerMove::query()->sole();
    $dbItem = ServerMoveItem::query()->where('kind', MoveItemKind::Dump->value)->sole();

    $this->actingAs($this->owner)->get(route('servers.move', $this->source))
        ->assertInertia(fn ($page) => $page->where('move.items.0.canStop', true)
            ->where('move.items.0.canRetry', true)
            ->where('move.items.0.processes', [])
            ->where('move.items.0.href', fn (string $href): bool => str_contains($href, $this->web->service->public_id))
            ->where('move.items.1.canStop', false));

    // Only a failed service, and only one without data on the old server.
    $this->actingAs($this->owner)->post(route('servers.move.stop', [$this->source, $move->public_id, $dbItem->public_id]))->assertSessionHasErrors();
    $dbItem->forceFill(['status' => MoveItemStatus::Failed->value])->save();
    $this->actingAs($this->owner)->post(route('servers.move.stop', [$this->source, $move->public_id, $dbItem->public_id]))
        ->assertSessionHasErrors(['general' => 'postgres keeps its data on droplet, so it can’t be left behind. Retry it instead.']);
    $this->actingAs(memberOf($this->team, TeamRole::Developer))->post(route('servers.move.stop', [$this->source, $move->public_id, $item->public_id]))->assertForbidden();

    $this->actingAs($this->owner)->post(route('servers.move.stop', [$this->source, $move->public_id, $item->public_id]))->assertRedirect(route('servers.move', $this->source));

    expect($item->refresh()->status)->toBe(MoveItemStatus::Stopped)
        ->and($item->status->isSettled())->toBeTrue()
        ->and($item->message)->toBe('Stopped. It stays stopped until you start it from its page; it then starts on netcup.')
        ->and($this->web->refresh()->stopped_at)->not->toBeNull()
        ->and(Placement::query()->where('service_instance_id', $this->web->id)->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('action', AuditAction::ServerMoveItemStopped->value)->exists())->toBeTrue()
        // A stopped service can't be stopped again from here.
        ->and(fn () => resolve(StopMoveItem::class)->handle($move, $item, $this->owner, AuditActor::system()))->toThrow(DomainRuleViolation::class);
});

test('retrying a service that was stopped elsewhere settles it as stopped', function (): void {
    $item = failWebOnTarget($this);
    resolve(StopService::class)->handle($this->web, true, $this->owner, AuditActor::system());

    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->source, ServerMove::query()->sole()->public_id, $item->public_id]))->assertRedirect();

    expect($item->refresh()->status)->toBe(MoveItemStatus::Stopped)
        ->and($item->message)->toBe('Stopped. It stays stopped until you start it from its page; it then starts on netcup.');
});

test('retrying a service that runs on no server says so instead of "already runs on another server"', function (): void {
    $item = failWebOnTarget($this);
    Placement::query()->where('service_instance_id', $this->web->id)->delete();

    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->source, ServerMove::query()->sole()->public_id, $item->public_id]))->assertRedirect();

    expect($item->refresh()->status)->toBe(MoveItemStatus::Skipped)
        ->and($item->message)->toBe('It doesn’t run on any server, so there is nothing to move.');
});

test('a leftover row of a container launchroomd already removed doesn’t block retiring; a running service is named with its project', function (): void {
    $retire = resolve(RetireServer::class);
    $refusal = $retire->handle($this->source, $this->target, AuditActor::system());

    expect($refusal?->message)->toContain('keeps its data on droplet')
        ->toContain('(shop / production)')
        ->toContain('1 more service is still on droplet. Move, stop or remove it first.');

    // The database moved; the web service's row on the source is a leftover (its container is gone).
    Volume::query()->where('service_instance_id', $this->postgres->id)->update(['server_id' => $this->target->id]);
    Placement::query()->where('service_instance_id', $this->postgres->id)->update(['server_id' => $this->target->id]);
    $leftover = workloadOn($this->web, $this->source);
    expect(collect(ServicesOnServer::blocking($this->source))->pluck('reason')->all())->toBe(['runs']);
    $leftover?->forceFill(['phase' => 'removed'])->save();
    expect(ServicesOnServer::blocking($this->source))->toBe([])
        ->and(collect(resolve(MovePlanner::class)->services($this->source))->map(fn (array $entry): int => $entry['instance']->id)->all())->not->toContain($this->web->id);

    expect($retire->handle($this->source, $this->target, AuditActor::system()))->toBeNull()
        ->and(Placement::query()->whereKey($leftover?->id)->exists())->toBeFalse()
        ->and($this->source->refresh()->status)->toBe(ServerStatus::Revoked);
});

test('a bucket whose files live at a provider moves only the volume it left behind, and nothing is deployed for it (D150)', function (): void {
    Http::fake(['*' => Http::response('<ListBucketResult/>', 200)]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return ['93.184.216.34'];
        }
    });
    $features = [DaemonFeature::DataTransfer->value, DaemonFeature::PreparedVolumes->value, DaemonFeature::BucketService->value];
    $this->source->forceFill(['daemon_features' => $features])->save();
    $this->target->forceFill(['daemon_features' => $features])->save();
    $project = $this->web->environment->project;
    $environment = $this->web->environment;
    $developer = memberOf($this->team, TeamRole::Developer);

    // On the server first, then at a provider without copying: the deploy
    // removes its workload and keeps its volume (the files from before).
    $this->actingAs($developer)->post(route('projects.services.store', [$project, $environment]), ['name' => 'storage', 'kind' => 'bucket', 'buckets' => [['name' => 'uploads']]])->assertRedirect();
    $storage = Service::query()->where('slug', 'storage')->sole();
    // Deployed on the source only.
    $this->target->forceFill(['roles' => [ServerRole::Build->value]])->save();
    resolve(DeployEnvironment::class)->handle($environment->refresh(), null, AuditActor::system());
    settleServers([$this->source]);
    $this->target->forceFill(['roles' => [ServerRole::Runtime->value, ServerRole::Build->value]])->save();
    $this->target->refresh();
    $bucket = ServiceInstance::query()->where('service_id', $storage->id)->sole();
    expect(workloadOn($bucket, $this->source))->not->toBeNull();

    $this->actingAs($developer)->post(route('projects.services.storage.store', [$project, $environment, $storage]), [
        'provider' => 'r2', 'endpoint' => 'https://acct.r2.cloudflarestorage.com', 'region' => 'auto', 'pathStyle' => true,
        'accessKeyId' => 'AKIAEXAMPLEKEY1234', 'secretAccessKey' => 'bk-secret-value-never-shown-0123456789',
        'buckets' => [['name' => 'uploads', 'remote' => 'shop-uploads']], 'copyFiles' => false,
    ])->assertRedirect()->assertSessionHasNoErrors();
    resolve(DeployEnvironment::class)->handle($environment->refresh(), null, AuditActor::system());
    settleServers([$this->source], phases: exited($bucket));
    settleServers([$this->source]);
    $volume = Volume::query()->where('service_instance_id', $bucket->id)->whereNull('removed_at')->sole();
    expect($bucket->refresh()->storedAtProvider())->toBeTrue()
        ->and(collect(Projects::nodeState($this->source)['workloads'] ?? [])->pluck('service')->all())->not->toContain($storage->public_id)
        ->and($volume->server_id)->toBe($this->source->id)
        ->and(collect(resolve(MovePlanner::class)->plan($this->source, $this->target)->items)->firstWhere('instanceId', $bucket->public_id)?->kind)->toBe(MoveItemKind::Files)
        // A redeploy (from a move, a page or the API) refuses instead of throwing.
        ->and(resolve(AttemptRedeploy::class)->handle($bucket, null, null, AuditActor::system())?->message)->toBe('Its files are stored at Cloudflare R2, so nothing of it runs on a server.');

    // By id, not created_at: timestamps are second-granular and the deploy above may share the move's second.
    $lastDeploymentId = (int) Deployment::query()->where('service_instance_id', $bucket->id)->max('id');

    $this->actingAs($this->owner)
        ->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'backupFirst' => false, 'confirmation' => 'droplet'])
        ->assertRedirect();
    $item = ServerMoveItem::query()->where('service_instance_id', $bucket->id)->sole();
    ServerMoveItem::query()->whereKeyNot($item->id)->get()->each(function (ServerMoveItem $other): void {
        $other->forceFill(['status' => MoveItemStatus::Skipped->value])->saveQuietly();
    });

    // Nothing runs to stop; the volume is copied off the source.
    resolve(AdvanceServerMoves::class)->handle();
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Exporting);
    $task = VolumeServices::lease($this->source, DaemonTaskType::VolumeExport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($spec['volume'])->toBe($volume->public_id);
    $tar = str_repeat('t', 4096);
    Transfers::daemon($this->source)->send($this, 'PUT', "/daemon/v1/transfers/{$spec['transfer']['id']}/chunks/0", $tar, ['Content-Type' => 'application/octet-stream'])->assertNoContent();
    VolumeServices::finish($this->source, $task, 'succeeded', ['dataExport' => ['format' => 'tar', 'compressed' => true, 'sizeBytes' => 4096, 'chunks' => 1, 'sha256' => Transfers::digest($tar), 'durationMs' => 10]]);
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Preparing);

    // The volume is loaded on the target; the bucket still runs nowhere.
    settleServers([$this->target]);
    expect($item->refresh()->status)->toBe(MoveItemStatus::Importing);
    resolve(AdvanceImports::class)->handle();
    $import = VolumeServices::lease($this->target, DaemonTaskType::VolumeImport);
    VolumeServices::finish($this->target, $import, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'files' => 2, 'sizeBytes' => 5, 'format' => 'tar', 'durationMs' => 300]]);
    resolve(AdvanceServerMoves::class)->handle();

    expect($item->refresh()->status)->toBe(MoveItemStatus::Done)
        ->and($item->message)->toBe('Its files are stored at Cloudflare R2. The volume it left on droplet is on netcup now.')
        ->and($item->deployment_id)->toBeNull()
        ->and($volume->refresh()->server_id)->toBe($this->target->id)
        ->and(Deployment::query()->where('service_instance_id', $bucket->id)->where('id', '>', $lastDeploymentId)->exists())->toBeFalse()
        ->and(collect(Projects::nodeState($this->target)['workloads'] ?? [])->pluck('service')->all())->not->toContain($storage->public_id)
        ->and(collect(ServicesOnServer::blocking($this->source))->pluck('instanceId')->all())->not->toContain($bucket->public_id);
});

/** Moves droplet to netcup until its app runs there and the database waits for its image. */
function loadingDatabase(object $test): ServerMoveItem
{
    $test->actingAs($test->owner)->post(route('servers.move.store', $test->source), ['target' => $test->target->public_id, 'confirmation' => 'droplet'])->assertSessionHasNoErrors();

    for ($i = 0; $i < 3; $i++) {
        Projects::report($test->target);
        Projects::report($test->source);
        resolve(AdvanceServerMoves::class)->handle();
    }

    return ServerMoveItem::query()->where('service_instance_id', $test->postgres->id)->sole();
}

/** The database still runs on droplet: nothing holds or stops it. */
function untouched(object $test): void
{
    $workload = workloadOn($test->postgres, $test->source);
    expect($workload)->not->toBeNull()
        ->and(collect(Projects::nodeState($test->source)['workloads'] ?? [])->pluck('id')->all())->toContain($workload?->workload_id)
        ->and(Volume::query()->where('service_instance_id', $test->postgres->id)->sole()->server_id)->toBe($test->source->id)
        ->and(DataExportRun::query()->exists())->toBeFalse();
}

test('a service stops only once its image is on the target, and one that can’t load leaves it running', function (string $error, string $sentence): void {
    $item = loadingDatabase($this);
    $task = $item->imageTask;
    expect($item->status)->toBe(MoveItemStatus::Pending)
        ->and($item->loadingImage())->toBeTrue()
        ->and($task?->server_id)->toBe($this->target->id)
        ->and(((array) $task?->spec)['command'])->toBe(['true'])
        ->and($task?->max_attempts)->toBe(2);
    untouched($this);

    VolumeServices::finish($this->target, VolumeServices::lease($this->target, DaemonTaskType::RunOnce), 'failed', ['error' => $error]);

    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Failed)
        ->and($item->message)->toContain($sentence)->toContain('It still runs on droplet');
    untouched($this);

    // "Try again" loads it again, and only then it stops.
    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->source, $item->move->public_id, $item->public_id]))->assertSessionHasNoErrors();
    resolve(AdvanceServerMoves::class)->handle();
    untouched($this);
    Projects::loadsImages($this->target);
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Stopping);
})->with([
    'no registry' => ['pull failed: dial tcp 100.64.0.9:5443: connect: connection refused', 'didn’t reach the image registry'],
    'no space' => ['pull failed: write /var/lib/docker: no space left on device', 'disk is full'],
    'gone' => ['pull failed: manifest unknown', 'no longer has it'],
]);

test('an image without the program that starts it counts as loaded, one that can’t start doesn’t', function (int $exit, MoveItemStatus $status): void {
    $item = loadingDatabase($this);
    Projects::loadsImages($this->target, $exit);
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe($status);
})->with([[127, MoveItemStatus::Stopping], [126, MoveItemStatus::Stopping], [1, MoveItemStatus::Failed]]);

test('a target or source that dropped out of the private network stops nothing', function (string $which, string $name): void {
    $server = $this->{$which};
    $item = loadingDatabase($this);
    $lost = function () use ($server): void {
        Projects::inMesh($this->source->refresh(), '100.64.0.1');
        Projects::inMesh($this->target->refresh(), '100.64.0.2');
        $server->refresh()->forceFill(['mesh_status' => ['state' => 'needs_login'], 'mesh_status_at' => now(), 'mesh_login_lost_at' => now()])->save();
    };
    $lost();
    Projects::loadsImages($this->target);
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Pending)->and($item->message)->toContain("Waiting for {$name}");
    untouched($this);

    $this->travel(6)->minutes();
    $lost();
    resolve(AdvanceServerMoves::class)->handle();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Failed)->and($item->message)->toContain("{$name} isn’t connected")->toContain('It still runs on droplet');
    untouched($this);

    // The next plan says so before anything starts.
    expect(implode(' ', resolve(MovePlanner::class)->plan($this->source->refresh(), $this->target->refresh())->blockers))->toContain("{$name} isn’t connected to the private network right now");
})->with([['target', 'netcup'], ['source', 'droplet']]);

test('every image is loaded before the first service stops', function (): void {
    $project = $this->postgres->environment->project;
    Projects::postgres($project, 'orders');
    $roles = $this->target->roles;
    $this->target->forceFill(['roles' => [ServerRole::Build->value]])->save();
    resolve(DeployEnvironment::class)->handle($this->postgres->environment, null, AuditActor::system());
    $this->target->forceFill(['roles' => $roles])->save();

    for ($i = 0; $i < 4; $i++) {
        Projects::report($this->source);
    }

    loadingDatabase($this);
    $items = ServerMoveItem::query()->where('kind', MoveItemKind::Dump->value)->orderBy('position')->get();
    expect($items)->toHaveCount(2)->and($items->every(fn (ServerMoveItem $item): bool => $item->loadingImage()))->toBeTrue();

    $tasks = resolve(LeaseTasks::class)->handle($this->target, LeaseRequest::validateAndCreate(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 8, 'types' => ['run_once']]));
    $done = fn (string $id) => VolumeServices::finish($this->target, DaemonTask::query()->where('public_id', $id)->sole(), 'succeeded', ['runOnce' => ['exitCode' => 0, 'durationMs' => 40]]);
    expect($tasks)->toHaveCount(2);
    $done($tasks[0]->id);
    resolve(AdvanceServerMoves::class)->handle();
    expect($items->map->refresh()->map->status->unique()->all())->toBe([MoveItemStatus::Pending]);

    $done($tasks[1]->id);
    resolve(AdvanceServerMoves::class)->handle();
    expect($items->map->refresh()->map->status->all())->toBe([MoveItemStatus::Stopping, MoveItemStatus::Pending]);
});

test('cancelling while an image loads ends the task and stops nothing', function (): void {
    Exceptions::fake()->throwOnReport();
    $item = loadingDatabase($this);
    $this->actingAs($this->owner)->post(route('servers.move.cancel', [$this->source, $item->move->public_id]))->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Cancelled)->and($item->imageTask?->refresh()->status->isTerminal())->toBeTrue();
    untouched($this);
});

test('an image is asked for the other processor only when the processors differ', function (array|int $answer, string $outcome): void {
    $body = (string) json_encode(['schemaVersion' => 2, 'mediaType' => 'application/vnd.oci.image.index.v1+json', 'manifests' => array_map(static fn (string $arch): array => ['mediaType' => 'application/vnd.oci.image.manifest.v1+json', 'digest' => 'sha256:'.str_repeat('c', 64), 'size' => 1, ...($arch === '' ? [] : ['platform' => ['os' => 'linux', 'architecture' => $arch]])], is_int($answer) ? [] : $answer)]);
    Deployment::query()->whereKey($this->web->refresh()->active_deployment_id)->update(['image' => 'docker.io/library/nginx@sha256:'.hash('sha256', $body)]);
    AppUpdates::fakeDns();
    Http::fake(['*' => is_int($answer) ? Http::response('', $answer) : Http::response($body, 200, ['Content-Type' => 'application/vnd.oci.image.index.v1+json'])]);
    // The app keeps files, so it would stop for its move.
    $volume = Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->replicate(['public_id']);
    $volume->forceFill(['service_instance_id' => $this->web->id])->save();
    $facts = fn (Server $server, string $arch) => $server->forceFill(['facts' => [...(array) $server->facts?->toArray(), 'arch' => $arch]])->save();
    $facts($this->source, 'amd64');
    $facts($this->target, 'amd64');
    $plan = fn () => resolve(MovePlanner::class)->plan($this->source->refresh(), $this->target->refresh());
    expect($plan()->unknownImages)->toBe([]);
    Http::assertNothingSent();

    $facts($this->target, 'arm64');
    $result = $plan();
    $image = array_values(array_filter($result->blockers, static fn (string $text): bool => str_contains($text, 'image of web')));
    expect(match (true) {
        str_contains($image[0] ?? '', 'has no linux/arm64 version') => 'missing',
        str_contains($image[0] ?? '', 'gave no answer') && $result->checkAgain => 'unreachable',
        $result->unknownImages !== [] => 'unknown',
        default => 'fits',
    })->toBe($outcome);

    if ($outcome === 'unknown') {
        $start = fn (array $more) => $this->actingAs($this->owner)->post(route('servers.move.store', $this->source), ['target' => $this->target->public_id, 'confirmation' => 'droplet', ...$more]);
        $start([])->assertSessionHasErrors('acceptImages');
        $start(['acceptImages' => true])->assertSessionHasNoErrors();
        expect(ServerMove::query()->sole()->acceptsImages())->toBeTrue();
    }
})->with([
    'both' => [['amd64', 'arm64'], 'fits'],
    'only the old one' => [['amd64'], 'missing'],
    'names none' => [[''], 'unknown'],
    'gone' => [404, 'unknown'],
    'no answer' => [503, 'unreachable'],
]);
