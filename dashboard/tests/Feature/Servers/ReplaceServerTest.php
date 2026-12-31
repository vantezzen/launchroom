<?php

declare(strict_types=1);

use App\Actions\Backups\AdvancePointInTime;
use App\Actions\Backups\RunBackupTick;
use App\Actions\Backups\StartServiceBackup;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\SweepDeployments;
use App\Data\Audit\AuditActor;
use App\Data\Servers\HostFactsData;
use App\Enums\AuditAction;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Backups\WalArchiveState;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\Mesh\MeshCredentialPurpose;
use App\Enums\Mesh\MeshMode;
use App\Enums\ReplacedServiceStatus;
use App\Enums\ServerReplacementStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\Backups\WalArchive;
use App\Models\Deployment;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServerReplacement;
use App\Models\ServiceInstance;
use App\Models\Storage\VolumeCopy;
use App\Models\Volume;
use App\Queries\ServerReplacementPlan;
use App\Services\Backups\DataToRestore;
use App\Services\Mesh\MeshSecrets;
use Tests\Support\Backups;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;
use Tests\Support\VolumeServices;

/*
| "Replace server" (docs/14 §5.3, §9.14): a dead server's roles move to a
| replacement, its databases and volumes are restored there from their
| latest backups, the other services are re-placed after them, and the dead
| server is revoked (it may only fetch its empty decommission state).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    [$this->team, $this->old, , $this->postgres] = Backups::runningPostgres();
    $this->old->forceFill(['labels' => ['zone' => 'fsn1'], 'name' => 'old-box'])->save();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Backups::destination($this->team, $this->owner, makeDefault: true);

    // The database is backed up; a web service runs next to it.
    resolve(StartServiceBackup::class)->handle($this->postgres, BackupReason::Manual, $this->owner, AuditActor::user($this->owner));
    VolumeServices::backedUp($this->old, str_repeat('ab', 32));
    $this->web = ServiceInstance::query()->where('service_id', Projects::image($this->postgres->environment->project, 'web')->id)->sole();
    resolve(DeployEnvironment::class)->handle($this->postgres->environment, null, AuditActor::system());
    Projects::report($this->old);
    Projects::report($this->old);

    [$this->new, $this->newKeypair] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    $this->new->forceFill(['name' => 'new-box'])->save();

    $this->fake = new FakeDaemon;
    $this->old->forceFill(['signing_public_key' => $this->fake->signingKey()])->save();
    $this->fake->as($this->old->public_id);
    $this->old->refresh()->transitionTo(ServerStatus::Offline);
});

test('the wizard shows what lived on the dead server and who can take over', function (): void {
    $this->actingAs($this->owner)->get(route('servers.show', $this->old))
        ->assertInertia(fn ($page) => $page->where('replace.available', true));

    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('servers/replace')
            ->where('blockedReason', null)
            ->where('candidates.0.id', $this->new->public_id)
            ->where('plan', fn ($plan): bool => collect($plan)->firstWhere('instanceId', $this->postgres->public_id)['restore']['snapshot'] === 'abababab'
                && collect($plan)->firstWhere('instanceId', $this->web->public_id)['stateful'] === false));

    $this->actingAs(memberOf($this->team, TeamRole::Developer))->get(route('servers.replace', $this->old))->assertForbidden();
});

test('an online or control-plane server is not replaced from the wizard', function (): void {
    $this->actingAs($this->owner)->get(route('servers.replace', $this->new))
        ->assertInertia(fn ($page) => $page->where('blockedReason', fn (string $reason): bool => str_contains($reason, 'is online')));

    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->new), ['replacement' => $this->old->public_id])
        ->assertSessionHasErrors('replacement');
});

test('the server page lists the data that lives on a server, for the revoke dialog', function (): void {
    $this->actingAs($this->owner)->get(route('servers.tab', [$this->old->public_id, 'settings']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('placement.volumes', 1)
            ->where('placement.volumes.0', fn (string $name): bool => str_starts_with($name, $this->postgres->service->name.' (')));
});

test('replacing moves roles, labels and data, revokes the dead server and restores the database before re-placing the rest', function (): void {
    $url = route('servers.replace.store', $this->old);
    $this->actingAs($this->owner)
        ->post($url, ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect(route('servers.replace', $this->old));

    $old = $this->old->refresh();
    $new = $this->new->refresh();
    $replacement = ServerReplacement::query()->sole();

    expect($new->roles->map(fn (ServerRole $role): string => $role->value)->sort()->values()->all())->toBe(['build', 'edge', 'runtime'])
        ->and($new->labels)->toBe(['zone' => 'fsn1'])
        ->and($old->status)->toBe(ServerStatus::Revoked)
        ->and($old->replaced_by_server_id)->toBe($new->id)
        ->and(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($new->id)
        ->and(Placement::query()->where('server_id', $old->id)->exists())->toBeFalse()
        ->and(Projects::nodeState($old)['workloads'] ?? [])->toBe([])
        ->and(AuditEvent::query()->where('action', AuditAction::ServerReplaced->value)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', AuditAction::ServerRevoked->value)->exists())->toBeTrue();

    // The progress strip draws both machines: the dead one and its replacement.
    $this->actingAs($this->owner)->get(route('servers.replace', $old))
        ->assertInertia(fn ($page) => $page->where('replacement.newServerId', $new->public_id)
            ->has('devices.'.$new->public_id)
            ->has('devices.'.$old->public_id));

    $restore = RestoreRun::query()->sole();
    expect($restore->server_replacement_id)->toBe($replacement->id)
        ->and($restore->mode)->toBe(RestoreMode::InPlace)
        ->and($restore->subject)->toBe(BackupSubject::Database)
        ->and($restore->snapshot_id)->toBe(str_repeat('ab', 32))
        ->and($restore->status)->toBe(RestoreRunStatus::WaitingForTarget);

    // The database starts on the replacement first; the web service waits for it.
    expect(Placement::query()->where('service_instance_id', $this->postgres->id)->where('server_id', $new->id)->exists())->toBeTrue()
        ->and(Placement::query()->where('service_instance_id', $this->web->id)->exists())->toBeFalse();

    Projects::report($new);
    Projects::report($new);
    resolve(RunBackupTick::class)->handle();
    expect($restore->refresh()->status)->toBe(RestoreRunStatus::Restoring);

    $task = VolumeServices::lease($new, DaemonTaskType::Restore);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($spec['kind'])->toBe('database')
        ->and($spec['mode'])->toBe('in_place');
    VolumeServices::finish($new, $task, 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3]]);
    resolve(RunBackupTick::class)->handle();

    expect(collect(ServerReplacement::query()->sole()->services->toArray())->firstWhere('instance', $this->postgres->public_id)['status'])->toBe('restored')
        ->and(Placement::query()->where('service_instance_id', $this->web->id)->where('server_id', $new->id)->exists())->toBeTrue();

    Projects::report($new);
    Projects::report($new);
    resolve(RunBackupTick::class)->handle();

    expect(ServerReplacement::query()->sole()->status)->toBe(ServerReplacementStatus::Completed);
});

test('a redeploy superseded by a newer live deployment still completes the replacement', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => []])
        ->assertRedirect();
    Projects::report($this->new);
    Projects::report($this->new);
    resolve(RunBackupTick::class)->handle();
    resolve(RunBackupTick::class)->handle();

    $web = collect(ServerReplacement::query()->sole()->services->items())->firstWhere('instance', $this->web->public_id);
    $redeploy = Deployment::query()->where('public_id', $web?->deployment)->sole();
    $newer = resolve(RedeployService::class)->handle($this->web, null, null, AuditActor::system());
    $redeploy->forceFill(['status' => DeploymentStatus::Superseded, 'superseded_by_id' => $newer->id])->save();
    $newer->forceFill(['status' => DeploymentStatus::Active])->save();

    resolve(RunBackupTick::class)->handle();

    $replacement = ServerReplacement::query()->sole();
    expect(collect($replacement->services->items())->firstWhere('instance', $this->web->public_id)?->status)->toBe(ReplacedServiceStatus::Done)
        ->and($replacement->status)->toBe(ServerReplacementStatus::Completed);
});

test('a replaced server may only fetch its empty decommission state', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => []])
        ->assertRedirect();

    $state = $this->fake->send($this, 'GET', '/daemon/v1/state?have=0')->assertOk();
    $document = json_decode($state->getContent() ?: '{}', true, 64, JSON_THROW_ON_ERROR);
    expect($document['workloads'] ?? [])->toBe([])
        ->and($document['serverId'])->toBe($this->old->public_id);

    $this->fake->send($this, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 1, 'types' => ['backup']])->assertUnauthorized();
    $this->fake->send($this, 'GET', '/daemon/v1/config')->assertUnauthorized();
    // No registry tokens either (docs/09 R25).
    $tokenRequest = ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'RegistryTokenRequest', 'scopes' => [['repository' => 'mirror/docker.io/library/node', 'actions' => ['pull']]]];
    $this->fake->send($this, 'POST', '/daemon/v1/registry-token', $tokenRequest)->assertUnauthorized();

    // A server revoked on purpose (not replaced) gets nothing at all.
    $other = new FakeDaemon;
    [$retired] = Projects::server($this->team, ip: '203.0.113.9');
    $retired->forceFill(['signing_public_key' => $other->signingKey()])->save();
    $retired->transitionTo(ServerStatus::Revoked);
    $other->as($retired->public_id)->send($this, 'GET', '/daemon/v1/state?have=0')->assertUnauthorized();
    $other->send($this, 'POST', '/daemon/v1/registry-token', $tokenRequest)->assertUnauthorized();
});

test('the decommission state turns the mesh client off and carries no key (review L9)', function (): void {
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now(), 'mesh_mode' => MeshMode::OwnTailscale, 'mesh_login_server' => 'https://login.tailscale.com'])->save();
    resolve(MeshSecrets::class)->put(MeshSecrets::instanceScope(), MeshCredentialPurpose::TailscaleAuthKey, 'tskey-auth-SECRET');

    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => []])
        ->assertRedirect();

    $state = $this->fake->send($this, 'GET', '/daemon/v1/state?have=0')->assertOk();
    $document = json_decode($state->getContent() ?: '{}', true, 64, JSON_THROW_ON_ERROR);

    expect($document['system']['tailscale']['enabled'] ?? null)->toBeFalse()
        ->and($document['system']['tailscale'])->not->toHaveKey('authKey');
});

test('services without a backup start empty and are reported so', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => []])
        ->assertRedirect();

    expect(RestoreRun::query()->exists())->toBeFalse();
    $services = collect(ServerReplacement::query()->sole()->services->toArray());
    expect($services->firstWhere('instance', $this->postgres->public_id)['message'])->toContain('starts empty');
});

test('removed services are not brought back by a replacement', function (): void {
    $this->web->forceFill(['removed_at' => now()])->save();

    $plan = resolve(ServerReplacementPlan::class)->for($this->old);

    expect(collect($plan)->map(fn (array $entry): string => $entry['instance']->public_id)->all())->toBe([$this->postgres->public_id]);
});

/*
| Point-in-time recovery (docs/14 §10): the newest archived change comes back
| instead of the latest backup, whenever the archive can be used.
*/

/** Archiving on, a base backup, and changes archived until just before the server was last seen. */
function archivedPostgres(ServiceInstance $postgres, Server $old, array $archive = [], int $baseHoursAgo = 5): WalArchive
{
    $old->forceFill(['last_seen_at' => now()->subHour()])->save();
    $dump = BackupRun::query()->where('service_instance_id', $postgres->id)->where('subject', BackupSubject::Database->value)->sole();
    $dump->forceFill(['finished_at' => now()->subHours(10)])->save();

    $base = $dump->replicate(['public_id', 'daemon_task_id'])->forceFill([
        'subject' => BackupSubject::BaseBackup, 'snapshot_id' => str_repeat('cd', 32),
        'created_at' => now()->subHours($baseHoursAgo), 'finished_at' => now()->subHours($baseHoursAgo),
    ]);
    $base->save();

    $wal = new WalArchive(['team_id' => $postgres->team_id, 'service_instance_id' => $postgres->id, 'destination_id' => $dump->destination_id, 'enabled_at' => now()->subDays(3), 'base_cron' => '0 7 * * *']);
    $wal->forceFill(['state' => WalArchiveState::Active, 'checked_at' => now()->subHour(), 'last_archived_at' => now()->subHours(2), 'last_base_run_at' => now()->subMinute(), ...$archive])->save();

    return $wal;
}

test('a database with point-in-time recovery comes back to its newest archived change', function (): void {
    archivedPostgres($this->postgres, $this->old);
    $this->new->forceFill(['daemon_features' => ['pointInTime']])->save();

    // Before anyone confirms: what is lost, and what a server that can't replay would use.
    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))
        ->assertInertia(fn ($page) => $page->where('replayRefusals', [])->where('plan', function ($plan): bool {
            $item = collect($plan)->firstWhere('instanceId', $this->postgres->public_id);

            return $item['restore']['pointInTime'] === true && $item['restore']['completeTo'] !== null
                && $item['fallback']['snapshot'] === 'abababab' && $item['archiveReason'] === null;
        }));

    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect();

    $restore = RestoreRun::query()->sole();
    expect($restore->subject)->toBe(BackupSubject::BaseBackup)
        ->and($restore->snapshot_id)->toBe(str_repeat('cd', 32))
        ->and($restore->point_in_time)->toBeNull()
        ->and($restore->volume_id)->toBe(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->id);

    Projects::report($this->new);
    Projects::report($this->new);
    resolve(RunBackupTick::class)->handle();

    $task = VolumeServices::lease($this->new, DaemonTaskType::Restore);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($spec['kind'])->toBe('base_backup')
        ->and($spec)->not->toHaveKey('pointInTime')
        ->and($spec['walTags'])->toContain('kind:wal');
    VolumeServices::finish($this->new, $task, 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3, 'restoredTo' => '2026-12-20T10:00:00Z']]);
    resolve(RunBackupTick::class)->handle();

    $service = collect(ServerReplacement::query()->sole()->services->toArray())->firstWhere('instance', $this->postgres->public_id);
    expect($service['status'])->toBe('restored')
        ->and($service['restore']['restoredTo'])->toStartWith('2026-12-20T10:00:00');
});

test('the latest backup is used when the archive isn’t usable, and the page says why', function (Closure $break, string $reason): void {
    $archive = archivedPostgres($this->postgres, $this->old);
    $break($archive, $this->old);

    $entry = collect(resolve(ServerReplacementPlan::class)->for($this->old))->firstWhere('instance.id', $this->postgres->id);

    expect($entry['restore']->pointInTime())->toBeFalse()
        ->and($entry['restore']->shortId())->toBe('abababab')
        ->and($entry['archiveReason'])->toContain($reason);
})->with([
    'nothing archived' => [fn (WalArchive $archive) => $archive->forceFill(['last_archived_at' => null])->save(), 'No changes were archived'],
    'turned on again after the base backup' => [fn (WalArchive $archive) => $archive->forceFill(['enabled_at' => now()->subHours(3)])->save(), 'no finished base backup'],
    'stopped before the latest backup' => [function (WalArchive $archive): void {
        BackupRun::query()->where('service_instance_id', $archive->service_instance_id)->where('subject', BackupSubject::Database->value)->update(['finished_at' => now()->subMinutes(90)]);
        $archive->forceFill(['state' => WalArchiveState::Failing])->save();
    }, 'Archiving stopped'],
]);

test('an archive that fell behind is restored as far as it goes', function (): void {
    $archive = archivedPostgres($this->postgres, $this->old, ['state' => WalArchiveState::Failing]);

    $entry = collect(resolve(ServerReplacementPlan::class)->for($this->old))->firstWhere('instance.id', $this->postgres->id);

    expect($entry['restore']->pointInTime())->toBeTrue()
        ->and($entry['restore']->completeTo)->toBeNull()
        ->and($entry['restore']->restoresTo->timestamp)->toBe($archive->last_archived_at->timestamp);
});

test('a server that can’t replay archived changes restores the latest backup', function (array $server, string $reason): void {
    archivedPostgres($this->postgres, $this->old);
    $facts = $this->old->facts;
    $this->new->forceFill(['daemon_features' => $server['features'], 'facts' => $facts === null ? null : [...$facts->toArray(), 'arch' => $server['arch']]])->save();
    $this->old->forceFill(['facts' => $facts === null ? null : [...$facts->toArray(), 'arch' => 'amd64']])->save();

    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))
        ->assertInertia(fn ($page) => $page->where('replayRefusals.'.$this->new->public_id, fn (string $text): bool => str_contains($text, $reason)));
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect();

    expect(RestoreRun::query()->sole()->subject)->toBe(BackupSubject::Database);
})->with([
    'older launchroomd' => [['features' => [], 'arch' => 'amd64'], 'needs an update'],
    'another processor type' => [['features' => ['pointInTime'], 'arch' => 'arm64'], 'different processor type'],
]);

test('archived changes that can’t be used fall back to the backup in an empty volume and the page says so', function (): void {
    archivedPostgres($this->postgres, $this->old);
    $this->new->forceFill(['daemon_features' => ['pointInTime']])->save();
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect();
    Projects::report($this->new);
    Projects::report($this->new);
    resolve(RunBackupTick::class)->handle();
    $broken = Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->dockerName();
    VolumeServices::finish($this->new, VolumeServices::lease($this->new, DaemonTaskType::Restore), 'failed', ['error' => 'snapshot not found', 'failure' => ['class' => 'archive_unusable', 'retryable' => false]]);
    resolve(RunBackupTick::class)->handle();

    $dump = RestoreRun::query()->latest('id')->firstOrFail();
    $service = collect(ServerReplacement::query()->sole()->services->toArray())->firstWhere('instance', $this->postgres->public_id);
    expect($dump->subject)->toBe(BackupSubject::Database)
        ->and($service['status'])->toBe('restoring')
        ->and($service['message'])->toContain('snapshot not found')
        ->and($service['restoreRuns'])->toBe([$dump->public_id]);

    // Held, stopped, switched to an empty volume, then started on it.
    foreach (['healthy', 'exited', 'healthy', 'healthy'] as $phase) {
        $this->travel(5)->seconds();
        Projects::report($this->new, $phase);
        resolve(RunBackupTick::class)->handle();
    }

    expect(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->dockerName())->not->toBe($broken);
    VolumeServices::finish($this->new, VolumeServices::lease($this->new, DaemonTaskType::Restore), 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3]]);
    resolve(RunBackupTick::class)->handle();

    $service = collect(ServerReplacement::query()->sole()->services->toArray())->firstWhere('instance', $this->postgres->public_id);
    expect($service['status'])->toBe('restored')
        ->and($service['message'])->toContain('snapshot not found')
        ->and(VolumeCopy::query()->where('docker_name', $broken)->sole()->status)->toBe(VolumeCopyStatus::Kept);
});

test('no base backup is taken of the empty database while its data is still to be restored', function (): void {
    $archive = archivedPostgres($this->postgres, $this->old, ['last_base_run_at' => now()->subDays(2)]);
    $this->new->forceFill(['daemon_features' => ['pointInTime']])->save();
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect();

    resolve(AdvancePointInTime::class)->handle();

    expect($archive->refresh()->last_base_run_at->lt(now()->subDay()))->toBeTrue();
});

test('a database whose data isn’t back yet starts on whichever server has room', function (): void {
    $this->actingAs($this->owner)
        ->post(route('servers.replace.store', $this->old), ['replacement' => $this->new->public_id, 'restore' => [$this->postgres->public_id]])
        ->assertRedirect();
    expect(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($this->new->id);

    // The replacement is too small, and a second server joins.
    $this->new->refresh()->forceFill(['facts' => new HostFactsData('host', 'linux', 'arm64', 4, 256), 'host_status' => null])->save();
    [$third] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.9');
    Projects::report($third);
    Deployment::query()->where('service_instance_id', $this->postgres->id)->latest('id')->firstOrFail()->fail(DeploymentFailureClass::RuntimeError, 'It ran out of memory.');
    Placement::query()->where('service_instance_id', $this->postgres->id)->delete();
    resolve(RedeployService::class)->handle($this->postgres->refresh(), null, null, AuditActor::system());
    resolve(SweepDeployments::class)->handle();

    expect(Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->server_id)->toBe($third->id)
        ->and(Placement::query()->where('service_instance_id', $this->postgres->id)->latest('id')->first()?->server_id)->toBe($third->id);

    // Its data goes where it runs; from then on it stays there.
    Projects::report($third);
    Projects::report($third);
    resolve(RunBackupTick::class)->handle();
    expect(RestoreRun::query()->sole()->status)->toBe(RestoreRunStatus::Restoring)
        ->and(VolumeServices::lease($third, DaemonTaskType::Restore)->server_id)->toBe($third->id)
        ->and(DataToRestore::mayStartAnywhere($this->postgres))->toBeFalse();
});
