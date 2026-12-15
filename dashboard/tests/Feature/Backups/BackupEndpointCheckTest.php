<?php

declare(strict_types=1);

use App\Actions\Backups\StartDatabaseBackup;
use App\Actions\Daemons\LeaseTasks;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\ProtocolJson;
use App\Data\Protocol\V1\LeaseRequest;
use App\Data\Protocol\V1\TaskLease;
use App\Enums\Backups\BackupReason;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\TeamRole;
use App\Services\Backups\BackupTasks;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
 * launchroomd re-checks a backup endpoint's addresses before and while
 * restic runs (DATA-3, docs/14 §3). It allows private addresses only when
 * the signed destination says privateNetwork, which an instance owner's
 * override sets, and only servers that understand the field get it.
 */

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

test('privateNetwork is rendered only for an allowed destination on a server that checks endpoint addresses', function (): void {
    [$team, $server, , $instance] = Backups::runningPostgres();
    $owner = memberOf($team, TeamRole::Owner);
    $destination = Backups::destination($team, $owner);
    $tasks = resolve(BackupTasks::class);
    $announce = static fn () => $server->forceFill(['daemon_features' => [...($server->daemon_features ?? []), DaemonFeature::BackupEndpointCheck->value]])->save();

    // A public destination never carries it.
    $announce();
    expect($tasks->destination($destination, $server->refresh())->privateNetwork)->toBeNull();

    // An older launchroomd refuses the field (and checks nothing either).
    $destination->forceFill(['allow_private_network' => true])->save();
    $server->forceFill(['daemon_features' => array_values(array_diff($server->daemon_features ?? [], [DaemonFeature::BackupEndpointCheck->value]))])->save();
    expect($tasks->destination($destination, $server->refresh())->privateNetwork)->toBeNull();

    $announce();
    expect($tasks->destination($destination, $server->refresh())->privateNetwork)->toBeTrue();

    resolve(StartDatabaseBackup::class)->handle($instance, BackupReason::Manual, $owner, AuditActor::user($owner));
    $lease = resolve(LeaseTasks::class)->handle($server, LeaseRequest::validateAndCreate([
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => [DaemonTaskType::Backup->value],
    ]));
    $json = ProtocolJson::encode(new TaskLease($lease));

    expect(ProtocolSchemas::errors('task-lease', $json))->toBe([])
        ->and(json_decode($json, true, 32, JSON_THROW_ON_ERROR)['tasks'][0]['spec']['destination']['privateNetwork'])->toBeTrue();
});
