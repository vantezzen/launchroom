<?php

declare(strict_types=1);

use App\Actions\Connections\CreateConnection;
use App\Actions\Databases\AdvanceDatabaseUpgrades;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Services\DatabaseSource;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\DomainKind;
use App\Enums\TeamRole;
use App\Enums\VolumeRetirementStatus;
use App\Models\AuditEvent;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Holds\Holds;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Major database upgrades (D148, docs/14 §15): the offer and its refusals,
| a run from the safety backup to the switch, a failed copy that leaves the
| old version running, cancel, roll back and keep, and who may do what.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

/**
 * A running Postgres $version with a web app connected to it, on a server
 * that can upgrade databases.
 *
 * @return array{Team, Server, ServiceInstance, ServiceInstance}
 */
function dbuDatabase(string $engine = 'postgres', string $version = '16'): array
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::DbUpgrade->value, DaemonFeature::FinalCopy->value]])->save();
    $project = Projects::create($team, 'shop-'.bin2hex(random_bytes(3)));
    $database = Projects::database($project, $engine, $version, 'db');
    $web = Projects::image($project);
    resolve(CreateConnection::class)->handle($web, $database, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    $environment = $project->production()->sole();

    resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);

    $db = ServiceInstance::query()->where('service_id', $database->id)->where('environment_id', $environment->id)->sole();
    $app = ServiceInstance::query()->where('service_id', $web->id)->where('environment_id', $environment->id)->sole();

    expect($db->active_deployment_id)->not->toBeNull()->and($app->active_deployment_id)->not->toBeNull();

    return [$team, $server->refresh(), $db, $app];
}

/** Reports the server with the held app's workloads gone. */
function dbuReportHeld(Server $server, ServiceInstance $app): void
{
    $phases = Placement::query()->where('service_instance_id', $app->id)->pluck('workload_id')->mapWithKeys(static fn (string $id): array => [$id => 'removed'])->all();
    Projects::report($server, phases: $phases);
}

function dbuAdvance(): void
{
    resolve(AdvanceDatabaseUpgrades::class)->handle();
}

/**
 * Starts an upgrade to $to and takes it to the switch: the safety backup,
 * the new version ready, the apps stopped, the copy verified.
 */
function dbuToCopy(Server $server, ServiceInstance $db, ServiceInstance $app, string $to = '18'): DatabaseUpgradeRun
{
    test()->postJson(route('transfers.services.upgrade.store', $db), ['version' => $to, 'confirmation' => 'db'])->assertSuccessful();
    $run = DatabaseUpgradeRun::query()->where('service_instance_id', $db->id)->latest('id')->firstOrFail();

    if ($run->safety_run_ids !== []) {
        VolumeServices::backedUp($server, str_repeat('ab', 32));
    }

    Projects::report($server);
    Projects::report($server);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Holding);

    dbuReportHeld($server, $app);
    dbuAdvance();

    return $run->refresh();
}

test('a database is offered the newer majors with what the review needs', function (): void {
    [$team, , $db] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    Backups::destination($team, $owner);

    $this->actingAs($owner)->getJson(route('transfers.services.upgrade.show', $db))
        ->assertOk()
        ->assertJsonPath('engine', 'PostgreSQL')
        ->assertJsonPath('current', '16')
        ->assertJsonPath('targets', ['17', '18'])
        ->assertJsonPath('refusal', null)
        ->assertJsonPath('canManage', true)
        ->assertJsonPath('dependents', ['web'])
        ->assertJsonPath('backupDestination', true)
        ->assertJsonPath('retentionDays', 7)
        ->assertJsonPath('run', null);

    $this->actingAs(memberOf($team, TeamRole::Developer))->getJson(route('transfers.services.upgrade.show', $db))
        ->assertOk()->assertJsonPath('canManage', false);
    $this->actingAs(memberOf($team, TeamRole::Viewer))->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'db'])->assertForbidden();
    $this->actingAs(memberOf($team, TeamRole::Developer))->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'db'])->assertForbidden();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->getJson(route('transfers.services.upgrade.show', $db))->assertNotFound();
    expect(DatabaseUpgradeRun::query()->count())->toBe(0);
});

test('an upgrade backs up, starts the new version beside, holds the apps, copies, switches and keeps the old volume', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    Backups::destination($team, $owner);
    $oldVolume = Volume::query()->where('service_instance_id', $db->id)->sole();
    $oldDeployment = $db->active_deployment_id;

    // Staging has its own database on 16: it stays there.
    $staging = resolve(CreateEnvironment::class)->handle($db->environment->project, new CreateEnvironmentData('staging'), null, AuditActor::system());
    resolve(DeployEnvironment::class)->handle($staging, null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);
    $stagingDb = ServiceInstance::query()->where('service_id', $db->service_id)->where('environment_id', $staging->id)->sole();

    $this->actingAs($owner)->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'nope'])
        ->assertStatus(422)->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Type db'));
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '15', 'confirmation' => 'db'])->assertStatus(422);

    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'db'])
        ->assertSuccessful()
        ->assertJsonPath('run.status', 'preparing')
        ->assertJsonPath('run.to', 'PostgreSQL 18')
        ->assertJsonPath('run.steps.0.state', 'current')
        ->assertJsonPath('run.canCancel', true);
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'db'])->assertStatus(409);

    $run = DatabaseUpgradeRun::query()->sole();
    $target = Deployment::query()->whereKey($run->target_deployment_id)->sole();
    $newVolume = Volume::query()->whereKey($run->new_volume_id)->sole();

    expect($target->purpose)->toBe(DeploymentPurpose::DatabaseUpgrade)
        ->and($target->hold_traffic)->toBeTrue()
        ->and($newVolume->pending_at)->not->toBeNull()
        ->and($newVolume->server_id)->toBe($oldVolume->server_id)
        ->and($newVolume->mount_path)->toBe('/var/lib/postgresql')
        ->and($run->old_volume_public_id)->toBe($oldVolume->public_id)
        // The service's intent doesn't have the pending volume.
        ->and($db->refresh()->volumes->modelKeys())->toBe([$oldVolume->id]);

    // The new version runs beside the old one, each on its own volume; the old one keeps serving.
    Projects::report($server);
    Projects::report($server);
    expect($target->refresh()->status)->toBe(DeploymentStatus::Ready)
        ->and($db->refresh()->active_deployment_id)->toBe($oldDeployment);
    $workloads = collect(Projects::nodeState($server)['workloads'])->keyBy('id');
    $oldWl = Placement::query()->where('deployment_id', $oldDeployment)->sole()->workload_id;
    $newWl = Placement::query()->where('deployment_id', $target->id)->sole()->workload_id;
    expect(array_column($workloads[$oldWl]['mounts'], 'volume'))->toBe([$oldVolume->public_id])
        ->and(array_column($workloads[$newWl]['mounts'], 'volume'))->toBe([$newVolume->public_id])
        ->and($workloads[$newWl]['image'])->toContain('postgres@sha256:77f585114c32fbca283dc835b0596f4e52b51b4c6662d7810b2f4084f60a1873');

    // Waits for the safety backup, then holds the app.
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Preparing);
    VolumeServices::backedUp($server, str_repeat('ab', 32));
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Holding)
        ->and($run->backed_up_at)->not->toBeNull()
        ->and(Holds::instanceIds())->toHaveKey($app->id);

    // The app is still up: no copy yet.
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Holding);
    dbuReportHeld($server, $app);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Copying);

    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($task->purpose)->toBe(DaemonTaskPurpose::DatabaseUpgrade)
        ->and($spec['workload'])->toBe($newWl)
        ->and($spec['source'])->toBe(['kind' => 'workload', 'workload' => $oldWl])
        ->and($spec['replace'])->toBeTrue()
        ->and($task->required_features)->toContain(DaemonFeature::DbUpgrade->value);

    $this->postJson(route('transfers.services.upgrade.cancel', $db))->assertStatus(409);

    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'tables' => 3, 'rows' => 120, 'databases' => 1, 'verified' => true, 'serverVersion' => '18.1', 'durationMs' => 4000]]);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Switching)
        ->and($run->result)->toMatchArray(['tables' => 3, 'rows' => 120, 'databases' => 1]);

    // The old version stops first; then the rows switch and the new deployment is routed.
    Projects::report($server);
    dbuAdvance();
    Projects::report($server);
    Projects::report($server);
    dbuAdvance();

    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Succeeded)
        ->and($run->retain_until?->isFuture())->toBeTrue()
        ->and($target->refresh()->status)->toBe(DeploymentStatus::Active)
        ->and($db->refresh()->active_deployment_id)->toBe($target->id)
        ->and($db->database_version)->toBeNull()
        ->and(Service::query()->whereKey($db->service_id)->sole()->source)->toEqual(new DatabaseSource(DatabaseEngine::Postgres, '18'))
        ->and($stagingDb->refresh()->database_version)->toBe('16')
        ->and($db->volumes->modelKeys())->toBe([$newVolume->id])
        ->and($newVolume->refresh()->pending_at)->toBeNull()
        ->and(Volume::query()->whereKey($oldVolume->id)->exists())->toBeFalse()
        ->and(Holds::instanceIds())->not->toHaveKey($app->id);

    $retirement = VolumeRetirement::query()->where('volume_public_id', $oldVolume->public_id)->sole();
    expect($retirement->reason)->toBe('database_upgraded')
        ->and($retirement->status)->toBe(VolumeRetirementStatus::Retained)
        ->and($retirement->final_backup_snapshot)->toBe(str_repeat('ab', 32))
        ->and($retirement->retain_until->isFuture())->toBeTrue();

    // Nothing shows as a staged change: the applied revision has the new version and volume.
    $applied = $db->environment->refresh()->lastAppliedRevision->spec->service($db->service->public_id);
    $current = resolve(CurrentEnvironmentSpec::class)->get($db->environment)->service($db->service->public_id);
    expect($applied?->source)->toBe($current?->source)
        ->and(array_keys($applied->volumes ?? []))->toBe([$newVolume->public_id])
        ->and(array_keys($current->volumes ?? []))->toBe([$newVolume->public_id])
        ->and(resolve(CurrentEnvironmentSpec::class)->get($staging)->service($db->service->public_id)?->source['version'])->toBe('16');

    $this->getJson(route('transfers.services.upgrade.show', $db))
        ->assertJsonPath('current', '18')
        ->assertJsonPath('targets', [])
        ->assertJsonPath('run.status', 'succeeded')
        ->assertJsonPath('run.canRollBack', true)
        ->assertJsonPath('run.rows', 120);
    // Staging is offered the upgrade on its own.
    $this->getJson(route('transfers.services.upgrade.show', $stagingDb))->assertJsonPath('current', '16')->assertJsonPath('targets', ['17', '18']);

    expect(AuditEvent::query()->where('action', 'database.upgrade_started')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'database.upgrade_finished')->value('meta'))->toMatchArray(['outcome' => 'succeeded', 'from' => '16', 'to' => '18']);
});

test('a failed copy leaves the old version running and takes the new one away', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    $this->actingAs($owner);
    $oldVolume = Volume::query()->where('service_instance_id', $db->id)->sole();
    $oldDeployment = $db->active_deployment_id;

    // No backup storage: no safety backup, the old database is the way back.
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '17', 'confirmation' => 'db'])->assertSuccessful();
    $run = DatabaseUpgradeRun::query()->sole();
    expect($run->safety_note)->toContain('no backup destination')->and($run->backed_up_at)->not->toBeNull();

    Projects::report($server);
    Projects::report($server);
    dbuAdvance();
    dbuReportHeld($server, $app);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Copying);

    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $task, 'failed', ['error' => 'copying app: psql failed (exit 3): ERROR:  extension "vector" is not available']);
    dbuAdvance();

    $target = Deployment::query()->whereKey($run->target_deployment_id)->sole();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Failed)
        ->and($run->error)->toContain('Copying the data failed')->toContain('vector')->toContain('keeps running PostgreSQL 16')
        ->and($target->status)->toBe(DeploymentStatus::Cancelled)
        ->and(Volume::query()->whereKey($run->new_volume_id)->exists())->toBeFalse()
        ->and(VolumeRetirement::query()->where('reason', 'upgrade_abandoned')->count())->toBe(1)
        ->and($db->refresh()->active_deployment_id)->toBe($oldDeployment)
        ->and($db->database_version)->toBeNull()
        ->and($db->volumes->modelKeys())->toBe([$oldVolume->id])
        ->and(Service::query()->whereKey($db->service_id)->sole()->source->version ?? null)->toBe('16')
        ->and(Holds::instanceIds())->not->toHaveKey($app->id);

    $this->getJson(route('transfers.services.upgrade.show', $db))
        ->assertJsonPath('run.status', 'failed')
        ->assertJsonPath('run.steps.3.state', 'failed')
        ->assertJsonPath('targets', ['17', '18']);
});

test('an upgrade can be cancelled before the copy, rolled back in its window, or kept', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    Backups::destination($team, $owner);
    $this->actingAs($owner);
    $oldVolume = Volume::query()->where('service_instance_id', $db->id)->sole();

    // Cancel while preparing.
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '17', 'confirmation' => 'db'])->assertSuccessful();
    $this->postJson(route('transfers.services.upgrade.cancel', $db))->assertSuccessful()->assertJsonPath('run.status', 'cancelled');
    expect(Deployment::query()->where('purpose', DeploymentPurpose::DatabaseUpgrade->value)->sole()->status)->toBe(DeploymentStatus::Cancelled);
    expect(AuditEvent::query()->where('action', 'database.upgrade_cancelled')->count())->toBe(1);
    // Its safety backup finishes on its own.
    VolumeServices::backedUp($server, str_repeat('cd', 32));

    // Upgrade, then roll back.
    $run = dbuToCopy($server, $db, $app, '17');
    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'tables' => 1, 'rows' => 5, 'databases' => 1, 'verified' => true, 'durationMs' => 100]]);
    dbuAdvance();
    Projects::report($server);
    dbuAdvance();
    Projects::report($server);
    Projects::report($server);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Succeeded);
    $newVolume = Volume::query()->whereKey($run->new_volume_id)->sole();

    // Another upgrade waits for the decision.
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '18', 'confirmation' => 'db'])->assertStatus(409);

    $this->postJson(route('transfers.services.upgrade.rollback', $db), ['confirmation' => 'nope'])->assertStatus(422);
    $this->postJson(route('transfers.services.upgrade.rollback', $db), ['confirmation' => 'db'])->assertSuccessful()->assertJsonPath('run.status', 'rolling_back');
    expect(Holds::instanceIds())->toHaveKey($app->id);

    dbuReportHeld($server, $app);
    dbuAdvance();
    $rollback = Deployment::query()->whereKey($run->refresh()->rollback_deployment_id)->sole();
    expect($rollback->rollback_of_id)->toBe($run->old_deployment_id)
        ->and(Volume::query()->where('public_id', $oldVolume->public_id)->exists())->toBeTrue()
        ->and(VolumeRetirement::query()->where('volume_public_id', $oldVolume->public_id)->exists())->toBeFalse()
        ->and($newVolume->refresh()->removed_at)->not->toBeNull()
        ->and($db->refresh()->database_version)->toBe('16');

    // The new version stops first, then the old one starts on its own volume.
    for ($i = 0; $i < 4; $i++) {
        dbuReportHeld($server, $app);
    }
    expect($rollback->refresh()->status)->toBe(DeploymentStatus::Active);
    $workloads = collect(Projects::nodeState($server)['workloads'])->keyBy('id');
    $back = Placement::query()->where('deployment_id', $rollback->id)->sole()->workload_id;
    expect(array_column($workloads[$back]['mounts'], 'volume'))->toBe([$oldVolume->public_id]);

    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::RolledBack)
        ->and(Holds::instanceIds())->not->toHaveKey($app->id);
    $this->getJson(route('transfers.services.upgrade.show', $db))->assertJsonPath('current', '16')->assertJsonPath('run.status', 'rolled_back');

    // Upgrade again and keep it: the old volume's retirement is due now.
    $run = dbuToCopy($server, $db, $app, '17');
    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'databases' => 1, 'verified' => true, 'durationMs' => 100]]);
    dbuAdvance();
    Projects::report($server);
    dbuAdvance();
    Projects::report($server);
    Projects::report($server);
    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Succeeded);

    $this->postJson(route('transfers.services.upgrade.keep', $db))->assertSuccessful()->assertJsonPath('run.status', 'completed');
    expect(VolumeRetirement::query()->where('volume_public_id', $run->old_volume_public_id)->sole()->isDue())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'database.upgrade_kept')->count())->toBe(1);
});

test('a copy that wasn’t checked never switches', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $this->actingAs(memberOf($team, TeamRole::Owner));

    $run = dbuToCopy($server, $db, $app, '17');
    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'durationMs' => 100]]);
    dbuAdvance();

    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Failed)
        ->and($run->error)->toContain('couldn’t be checked')
        ->and($db->refresh()->database_version)->toBeNull()
        ->and(Service::query()->whereKey($db->service_id)->sole()->source->version ?? null)->toBe('16');
});

test('upgrades are refused where they can’t run and offered one series at a time for MySQL', function (): void {
    [$team, $server, $db] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    $this->actingAs($owner);

    // An older launchroomd.
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value]])->save();
    $this->getJson(route('transfers.services.upgrade.show', $db))->assertJsonPath('refusal', fn (string $refusal): bool => str_contains($refusal, 'Settings → Updates'));
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '17', 'confirmation' => 'db'])->assertStatus(422);
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::DbUpgrade->value]])->save();

    // A stopped database.
    $db->forceFill(['stopped_at' => now()])->save();
    $this->getJson(route('transfers.services.upgrade.show', $db))->assertJsonPath('refusal', 'db is stopped. Start it, then upgrade it.');
    $db->forceFill(['stopped_at' => null])->save();

    // MySQL 8.4 goes to 9.7 only; Redis has no upgrades; the newest version has nothing to offer.
    [, , $mysql] = dbuDatabase('mysql', '8.4');
    $this->actingAs(memberOf($mysql->team()->firstOrFail(), TeamRole::Owner))->getJson(route('transfers.services.upgrade.show', $mysql))->assertJsonPath('targets', ['9.7']);
    [, , $redis] = dbuDatabase('redis', '7');
    $this->actingAs(memberOf($redis->team()->firstOrFail(), TeamRole::Owner))->getJson(route('transfers.services.upgrade.show', $redis))->assertNotFound();
    [, , $newest] = dbuDatabase('postgres', '18');
    $this->actingAs(memberOf($newest->team()->firstOrFail(), TeamRole::Owner))->getJson(route('transfers.services.upgrade.show', $newest))
        ->assertJsonPath('targets', [])
        ->assertJsonPath('refusal', 'PostgreSQL 18 is the newest version launchroom offers.');
});

test('the held apps wait with their deployments and their domains show the maintenance page', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $this->actingAs(memberOf($team, TeamRole::Owner));

    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '17', 'confirmation' => 'db'])->assertSuccessful();
    Projects::report($server);
    Projects::report($server);
    dbuAdvance();

    $hold = Holds::blocking($app->id);
    expect($hold?->reason)->toBe('db is being upgraded')
        ->and($hold?->cancelMessage())->toContain('Deploy again once the upgrade has finished');
    resolve(RenderNodeState::class)->handle($server->refresh());
    $workloads = collect(Projects::nodeState($server)['workloads'])->pluck('service')->all();
    expect($workloads)->not->toContain($app->service->public_id);

    // The app's launchroom address shows the maintenance page meanwhile.
    $generated = Domain::query()->where('service_instance_id', $app->id)->where('kind', DomainKind::Generated->value)->sole();
    $route = collect(Projects::domainRoutes($server))->first(static fn (array $route): bool => in_array($generated->hostname, $route['hosts'], true));
    expect($route)->toMatchArray(['maintenance' => true, 'upstreams' => []]);
});

test('the new version is next to the old one on its storage, and rolling back finds the old data there (D170)', function (): void {
    [$team, $server, $db, $app] = dbuDatabase();
    $owner = memberOf($team, TeamRole::Owner);
    Backups::destination($team, $owner);
    $this->actingAs($owner);
    $features = $server->daemon_features;
    Storages::enable($server);
    $storage = Storages::ready($server, 'fast-disk');
    $old = Volume::query()->where('service_instance_id', $db->id)->sole();
    $old->forceFill(['storage_id' => $storage->id, 'docker_name' => Volume::freshDockerName(), 'size_bytes' => 5_000_000_000])->save();
    $name = $old->dockerName();
    $server->refresh()->forceFill(['daemon_features' => [...$features, DaemonFeature::Storage->value]])->save();

    // No room for both versions: said on the card and refused.
    Storages::seen($storage, $server, freeMb: 1_000);
    $this->getJson(route('transfers.services.upgrade.show', $db))->assertJsonPath('refusal', fn (?string $text): bool => str_contains((string) $text, 'next to each other') && str_contains((string) $text, 'fast-disk'));
    $this->postJson(route('transfers.services.upgrade.store', $db), ['version' => '17', 'confirmation' => 'db'])->assertStatus(422);
    Storages::seen($storage, $server);

    $run = dbuToCopy($server, $db, $app, '17');
    $new = Volume::query()->whereKey($run->new_volume_id)->sole();
    expect($new->storage_id)->toBe($storage->id);
    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'tables' => 1, 'rows' => 5, 'databases' => 1, 'verified' => true, 'durationMs' => 100]]);

    foreach (range(1, 3) as $ignored) {
        dbuAdvance();
        Projects::report($server);
        Projects::report($server);
    }

    dbuAdvance();
    expect($run->refresh()->status)->toBe(DatabaseUpgradeStatus::Succeeded);
    $this->postJson(route('transfers.services.upgrade.rollback', $db), ['confirmation' => 'db'])->assertSuccessful();
    dbuReportHeld($server, $app);
    dbuAdvance();
    $back = Volume::query()->where('public_id', $old->public_id)->sole();
    expect($back->storage_id)->toBe($storage->id)->and($back->dockerName())->toBe($name);
});
