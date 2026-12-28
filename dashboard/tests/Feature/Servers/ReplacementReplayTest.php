<?php

declare(strict_types=1);

use App\Actions\Backups\RecordWalArchives;
use App\Actions\Backups\RunBackupMaintenance;
use App\Actions\Backups\RunBackupTick;
use App\Actions\Backups\StartServiceBackup;
use App\Actions\Daemons\RequeueExpiredLeases;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\AdvanceServerReplacements;
use App\Actions\Servers\ReplaceServer;
use App\Data\Audit\AuditActor;
use App\Data\Servers\ReplacedServiceData;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\Backups\WalArchiveState;
use App\Enums\DaemonTaskType;
use App\Enums\ReplacedServiceStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\Storage\VolumeCopyStatus;
use App\Enums\TeamRole;
use App\Models\Backups\BackupRun;
use App\Models\Backups\BackupSchedule;
use App\Models\Backups\RestoreRun;
use App\Models\Backups\WalArchive;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServerReplacement;
use App\Models\ServiceInstance;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\ServerReplacementPlan;
use App\Services\Backups\DataToRestore;
use App\Support\Refusal;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\VolumeServices;

/*
| What can go wrong while "Replace server" brings data back (D176, docs/14
| §9.14): backups of the still empty database, a replay that is cut off,
| and archives of a database that was never filled.
*/

const REPLAY_DUMP = 'ab';
const REPLAY_BASE = 'cd';

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    [$this->team, $this->old, , $this->postgres] = Backups::runningPostgres();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    Backups::destination($this->team, $this->owner, makeDefault: true);
    resolve(StartServiceBackup::class)->handle($this->postgres, BackupReason::Manual, $this->owner, AuditActor::user($this->owner));
    VolumeServices::backedUp($this->old, str_repeat(REPLAY_DUMP, 32));
    $this->web = ServiceInstance::query()->where('service_id', Projects::image($this->postgres->environment->project, 'web')->id)->sole();
    resolve(DeployEnvironment::class)->handle($this->postgres->environment, null, AuditActor::system());
    Projects::report($this->old);
    Projects::report($this->old);

    $dump = BackupRun::query()->sole();
    $dump->forceFill(['created_at' => now()->subHours(10), 'finished_at' => now()->subHours(10)])->save();
    $base = $dump->replicate(['public_id', 'daemon_task_id'])->forceFill([
        'subject' => BackupSubject::BaseBackup, 'snapshot_id' => str_repeat(REPLAY_BASE, 32), 'created_at' => now()->subHours(5), 'finished_at' => now()->subHours(5),
    ]);
    $base->save();
    $this->archive = new WalArchive(['team_id' => $this->team->id, 'service_instance_id' => $this->postgres->id, 'destination_id' => $dump->destination_id, 'enabled_at' => now()->subDays(3), 'base_cron' => '0 7 * * *']);
    $this->archive->forceFill(['state' => WalArchiveState::Active, 'checked_at' => now()->subMinutes(70), 'last_archived_at' => now()->subHours(2), 'last_base_run_at' => now()->subMinute()])->save();
    $this->old->forceFill(['last_seen_at' => now()->subHour()])->save();
    $this->old->refresh()->transitionTo(ServerStatus::Offline);
    $this->new = replayServer($this->team);
});

function replayServer(Team $team, string $ip = '203.0.113.8'): Server
{
    [$server] = Projects::server($team, [ServerRole::Runtime], ip: $ip);
    $server->forceFill(['daemon_features' => ['pointInTime']])->save();

    return $server;
}

function replayReplace(?Server $old = null, ?Server $new = null): RestoreRun
{
    $test = test();
    resolve(ReplaceServer::class)->handle($old ?? $test->old, $new ?? $test->new, [$test->postgres->public_id], $test->owner, AuditActor::user($test->owner));

    return RestoreRun::query()->latest('id')->firstOrFail();
}

/** The empty database runs on the replacement and the replay is under way. */
function replayStarted(): RestoreRun
{
    $run = replayReplace();
    replayTick('healthy', 2);
    expect($run->refresh()->status)->toBe(RestoreRunStatus::Restoring)->and($run->daemon_task_id)->not->toBeNull();

    return $run;
}

function replayTick(string $phase = 'healthy', int $reports = 1): void
{
    for ($i = 0; $i < $reports; $i++) {
        Projects::report(test()->new, $phase);
    }

    resolve(RunBackupTick::class)->handle();
}

function replayService(): ReplacedServiceData
{
    return collect(ServerReplacement::query()->latest('id')->firstOrFail()->services->items())->firstWhere('instance', test()->postgres->public_id);
}

function replayLease(): DaemonTask
{
    return VolumeServices::lease(test()->new, DaemonTaskType::Restore);
}

test('the fallback is the backup that was confirmed, not one of the empty database', function (): void {
    replayStarted();
    // However it got there: a newer backup, taken on the replacement.
    $empty = BackupRun::query()->where('subject', BackupSubject::Database->value)->sole()->replicate(['public_id', 'daemon_task_id']);
    $empty->forceFill(['snapshot_id' => str_repeat('ee', 32), 'server_id' => $this->new->id, 'finished_at' => now()])->save();

    VolumeServices::finish($this->new, replayLease(), 'failed', ['error' => 'snapshot not found', 'failure' => ['class' => 'archive_unusable', 'retryable' => false]]);
    resolve(RunBackupTick::class)->handle();

    $dump = RestoreRun::query()->latest('id')->firstOrFail();
    expect($dump->subject)->toBe(BackupSubject::Database)->and($dump->snapshot_id)->toBe(str_repeat(REPLAY_DUMP, 32));
});

test('a database isn’t backed up while its data is still to be restored', function (): void {
    replayReplace();
    Projects::report($this->new);
    Projects::report($this->new);
    $schedule = BackupSchedule::query()->where('service_instance_id', $this->postgres->id)->sole();
    $schedule->forceFill(['last_run_at' => now()->subDays(2)])->save();
    $runs = BackupRun::query()->count();
    resolve(RunBackupTick::class)->handle();

    // Neither taken nor reported as failed: the slot runs once the data is back.
    expect(BackupRun::query()->count())->toBe($runs)
        ->and($schedule->refresh()->last_run_at->lt(now()->subDay()))->toBeTrue()
        ->and(resolve(StartServiceBackup::class)->handle($this->postgres, BackupReason::Manual, $this->owner, AuditActor::user($this->owner)))->toBeInstanceOf(Refusal::class);

    VolumeServices::finish($this->new, replayLease(), 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3]]);
    replayTick();
    replayTick();
    expect(BackupRun::query()->count())->toBeGreaterThan($runs);
});

test('retention waits while a backup may still be needed', function (): void {
    replayStarted();
    $schedule = BackupSchedule::query()->where('service_instance_id', $this->postgres->id)->sole();
    resolve(RunBackupMaintenance::class)->handle($schedule);

    expect(DaemonTask::query()->where('type', DaemonTaskType::BackupMaintenance->value)->where('server_id', $this->new->id)->where('spec->operation', 'forget')->exists())->toBeFalse();
});

test('a replay that was cut off is tried again and the database stays held', function (Closure $cut): void {
    $run = replayStarted();
    $first = replayLease();
    $cut($this->new, $first);
    resolve(RunBackupTick::class)->handle();

    expect($run->refresh()->status)->toBe(RestoreRunStatus::Restoring)
        ->and(RestoreRun::query()->count())->toBe(1)
        ->and(replayService()->status)->toBe(ReplacedServiceStatus::Restoring);
    $this->travel(20)->minutes();
    replayTick('exited');

    expect(Placement::query()->where('service_instance_id', $this->web->id)->exists())->toBeFalse();
    VolumeServices::finish($this->new, replayLease(), 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3]]);
    resolve(RunBackupTick::class)->handle();
    expect(replayService()->status)->toBe(ReplacedServiceStatus::Restored)->and($run->refresh()->error)->toBeNull();
})->with([
    'the lease ran out' => [function (Server $server, DaemonTask $task): void {
        $task->forceFill(['lease_expires_at' => now()->subSecond()])->save();
        resolve(RequeueExpiredLeases::class)->handle();
    }],
    'launchroom restarted on the server' => [fn (Server $server, DaemonTask $task) => VolumeServices::finish($server, $task, 'released')],
    'the storage didn’t answer' => [fn (Server $server, DaemonTask $task) => VolumeServices::finish($server, $task, 'failed', ['error' => 'restic dump: dial tcp: i/o timeout'])],
]);

test('the replayed volume stays when the backup is used instead', function (): void {
    replayStarted();
    $replayed = Volume::query()->where('service_instance_id', $this->postgres->id)->sole()->dockerName();
    VolumeServices::finish($this->new, replayLease(), 'failed', ['error' => 'no base backup', 'failure' => ['class' => 'archive_unusable', 'retryable' => false]]);
    resolve(RunBackupTick::class)->handle();

    foreach (['healthy', 'exited', 'healthy', 'healthy'] as $phase) {
        $this->travel(5)->seconds();
        replayTick($phase);
    }

    VolumeServices::finish($this->new, replayLease(), 'succeeded', ['restore' => ['sizeBytes' => 10, 'durationMs' => 3]]);
    resolve(RunBackupTick::class)->handle();

    expect(replayService()->status)->toBe(ReplacedServiceStatus::Restored)
        ->and(VolumeCopy::query()->where('docker_name', $replayed)->sole()->status)->toBe(VolumeCopyStatus::Kept)
        ->and(VolumeCopy::query()->listed()->where('docker_name', $replayed)->exists())->toBeTrue();
});

test('what the empty database archives doesn’t count as its newest change', function (): void {
    replayReplace();
    Projects::report($this->new);
    Projects::report($this->new);
    $archived = $this->archive->refresh()->last_archived_at;
    $workload = Placement::query()->where('service_instance_id', $this->postgres->id)->sole()->workload_id;
    resolve(RecordWalArchives::class)->handle($this->new, [[
        'workload' => $workload, 'state' => 'active', 'checkedAt' => now()->toIso8601ZuluString(), 'lastArchivedAt' => now()->toIso8601ZuluString(), 'pendingSegments' => 0,
    ]]);

    // The replacement dies before its replay.
    $this->new->forceFill(['last_seen_at' => now()])->save();
    $this->new->refresh()->transitionTo(ServerStatus::Offline);
    $source = collect(resolve(ServerReplacementPlan::class)->for($this->new->refresh()))->firstWhere('instance.id', $this->postgres->id)['restore'];

    expect($source->snapshot)->toBe(str_repeat(REPLAY_BASE, 32))->and($source->restoresTo->timestamp)->toBe($archived->timestamp);
});

test('the newest archived change is shown with its own time', function (): void {
    $source = collect(resolve(ServerReplacementPlan::class)->for($this->old))->firstWhere('instance.id', $this->postgres->id)['restore'];

    expect($source->restoresTo->timestamp)->toBe($this->archive->refresh()->last_archived_at->timestamp);
});

test('someone can restore the backup instead of waiting for the next attempt', function (): void {
    $run = replayStarted();
    $post = fn () => $this->actingAs($this->owner)->postJson(route('servers.replace.backup', $this->old), ['instance' => $this->postgres->public_id]);

    // Not while an attempt runs.
    $post()->assertConflict();
    $this->actingAs(memberOf($this->team, TeamRole::Developer))->postJson(route('servers.replace.backup', $this->old), ['instance' => $this->postgres->public_id])->assertForbidden();
    expect($run->refresh()->status)->toBe(RestoreRunStatus::Restoring);

    VolumeServices::finish($this->new, replayLease(), 'failed', ['error' => 'dial tcp: i/o timeout']);
    resolve(AdvanceServerReplacements::class)->handle();
    $this->actingAs($this->owner)->get(route('servers.replace', $this->old))
        ->assertInertia(fn ($page) => $page->where('replacement.services', fn ($services): bool => collect($services)->firstWhere('instance', $this->postgres->public_id)['backupFrom'] !== null));
    $post()->assertRedirect();

    $dump = RestoreRun::query()->latest('id')->firstOrFail();
    expect($run->refresh()->status)->toBe(RestoreRunStatus::Failed)
        ->and($dump->snapshot_id)->toBe(str_repeat(REPLAY_DUMP, 32))
        ->and(replayService()->restoreRuns)->toBe([$dump->public_id])
        ->and(replayService()->status)->toBe(ReplacedServiceStatus::Restoring);
    $post()->assertConflict();
});

test('after a day of failed attempts the restore needs attention, nothing is replaced by itself', function (): void {
    $run = replayStarted();
    $this->travel(25)->hours();
    VolumeServices::finish($this->new, replayLease(), 'failed', ['error' => 'dial tcp: i/o timeout']);
    resolve(AdvanceServerReplacements::class)->handle();

    expect($run->refresh()->status)->toBe(RestoreRunStatus::Failed)
        ->and(RestoreRun::query()->count())->toBe(1)
        ->and(replayService()->status)->toBe(ReplacedServiceStatus::Failed)
        ->and(DataToRestore::isUnderWay($this->postgres))->toBeFalse()
        // Scheduled backups wait, someone may still keep what is there.
        ->and(DataToRestore::refusal($this->postgres, BackupReason::Scheduled))->toBeInstanceOf(Refusal::class)
        ->and(DataToRestore::refusal($this->postgres, BackupReason::Manual))->toBeNull()
        ->and(DataToRestore::isMissing($this->postgres))->toBeTrue();

    $kept = BackupRun::query()->where('subject', BackupSubject::Database->value)->sole()->replicate(['public_id', 'daemon_task_id']);
    $kept->forceFill(['created_at' => now()->addMinute(), 'finished_at' => now()->addMinute(), 'status' => BackupRunStatus::Succeeded])->save();
    expect(DataToRestore::isMissing($this->postgres))->toBeFalse();
});

test('backups of every engine and of volumes wait for an open restore', function (BackupSubject $subject): void {
    $run = new RestoreRun([
        'team_id' => $this->team->id, 'destination_id' => $this->archive->destination_id, 'snapshot_id' => str_repeat('12', 32),
        'source_service_instance_id' => $this->web->id, 'target_service_instance_id' => $this->web->id,
        'mode' => RestoreMode::InPlace, 'subject' => $subject,
    ]);
    $run->status = RestoreRunStatus::WaitingForTarget;
    $run->save();

    expect(DataToRestore::refusal($this->web, BackupReason::Scheduled))->toBeInstanceOf(Refusal::class)
        ->and(DataToRestore::refusal($this->web, BackupReason::Manual))->toBeInstanceOf(Refusal::class)
        ->and(DataToRestore::refusal($this->web, BackupReason::PreRestore))->toBeNull();
    $run->transitionTo(RestoreRunStatus::Failed, 'x');
    expect(DataToRestore::refusal($this->web, BackupReason::Manual))->toBeNull();
})->with([BackupSubject::Database, BackupSubject::Volume]);

test('a replacement that fails before the replay hands everything on', function (): void {
    $run = replayStarted();
    $this->new->forceFill(['last_seen_at' => now()])->save();
    $this->new->refresh()->transitionTo(ServerStatus::Offline);
    $next = replayServer($this->team, '203.0.113.9');

    $again = replayReplace($this->new, $next);
    resolve(AdvanceServerReplacements::class)->handle();
    $first = ServerReplacement::query()->oldest('id')->firstOrFail();

    expect($run->refresh()->status)->toBe(RestoreRunStatus::Failed)
        ->and($again->snapshot_id)->toBe(str_repeat(REPLAY_BASE, 32))
        ->and($again->subject)->toBe(BackupSubject::BaseBackup)
        ->and($first->error)->toContain('takes over')
        ->and(RestoreRun::query()->count())->toBe(2)
        ->and(replayService()->fallback['snapshot'])->toBe(str_repeat(REPLAY_DUMP, 32))
        // The app that still waited for the database comes along.
        ->and(collect(ServerReplacement::query()->latest('id')->firstOrFail()->services->items())->pluck('instance')->all())->toContain($this->web->public_id);
});

test('what a successful restore replaced isn’t the latest backup', function (): void {
    $safety = BackupRun::query()->where('subject', BackupSubject::Database->value)->sole()->replicate(['public_id', 'daemon_task_id']);
    $safety->forceFill(['snapshot_id' => str_repeat('ee', 32), 'reason' => BackupReason::PreRestore, 'finished_at' => now()->subHours(3)])->save();
    $run = new RestoreRun([
        'team_id' => $this->team->id, 'destination_id' => $this->archive->destination_id, 'snapshot_id' => str_repeat(REPLAY_DUMP, 32),
        'source_service_instance_id' => $this->postgres->id, 'target_service_instance_id' => $this->postgres->id,
        'mode' => RestoreMode::InPlace, 'subject' => BackupSubject::Database,
    ]);
    $run->safety_backup_run_id = $safety->id;
    $run->status = RestoreRunStatus::Succeeded;
    $run->save();

    expect(ServerReplacementPlan::latestBackup($this->postgres)[0]?->snapshot)->toBe(str_repeat(REPLAY_DUMP, 32));
    // Still better than nothing.
    BackupRun::query()->whereKeyNot($safety->id)->delete();
    expect(ServerReplacementPlan::latestBackup($this->postgres)[0]?->snapshot)->toBe(str_repeat('ee', 32));
});
