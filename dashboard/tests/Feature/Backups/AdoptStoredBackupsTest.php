<?php

declare(strict_types=1);

use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\TeamRole;
use App\Models\Backups\BackupRun;
use App\Models\ServiceInstance;
use App\Queries\ServerReplacementPlan;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Backups;
use Tests\Support\Projects;

/*
| After `install.sh --restore` (D194): backups made after launchroom's own
| last backup are in the storage, but not in the restored database.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    [$this->team, , , $this->instance] = Backups::runningPostgres();
    $this->destination = Backups::destination($this->team, memberOf($this->team, TeamRole::Owner));
    $this->dir = sys_get_temp_dir().'/lr-adopt-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700);
    file_put_contents($this->dir.'/restic', <<<SH
        #!/bin/sh
        [ -f {$this->dir}/fail ] && { echo "Fatal: unable to open repository" >&2; exit 1; }
        cat "{$this->dir}/\$4.json" 2>/dev/null || echo '[]'
        SH);
    chmod($this->dir.'/restic', 0700);
    config(['launchroom.backups.restic_binary' => $this->dir.'/restic', 'launchroom.backups.restic_cache_dir' => $this->dir.'/cache']);

    $this->known = backupRunAt($this, '2026-12-31 10:50:00', 'aaaaaaaa');
});

afterEach(function (): void {
    foreach (glob($this->dir.'/*.json') ?: [] as $file) {
        unlink($file);
    }

    @unlink($this->dir.'/fail');
    unlink($this->dir.'/restic');
    @rmdir($this->dir.'/cache');
    rmdir($this->dir);
});

function backupRunAt(object $test, string $at, string $snapshot): BackupRun
{
    $run = new BackupRun;
    $run->forceFill(['team_id' => $test->team->id, 'destination_id' => $test->destination->id, 'subject' => BackupSubject::Database, 'service_instance_id' => $test->instance->id,
        'reason' => BackupReason::Scheduled, 'status' => BackupRunStatus::Succeeded, 'snapshot_id' => $snapshot, 'size_bytes' => 5000, 'created_at' => $at, 'started_at' => $at, 'finished_at' => $at])->save();

    return $run;
}

/** @return array<string, mixed> */
function storedSnapshot(ServiceInstance $instance, string $id, string $time, string $reason = 'scheduled', int $size = 9000): array
{
    $instance->loadMissing(['service', 'environment']);

    return ['id' => str_pad($id, 64, '0'), 'time' => $time, 'paths' => ['/db.dump'], 'summary' => ['total_bytes_processed' => $size],
        'tags' => ['kind:database', 'service:'.$instance->service->public_id, 'environment:'.$instance->environment->public_id, 'reason:'.$reason]];
}

test('the recovery restores a backup made after launchroom’s own', function (): void {
    [, , , $foreign] = Backups::runningPostgres();
    file_put_contents($this->dir.'/kind:database.json', json_encode([
        storedSnapshot($this->instance, 'aaaaaaaa', '2026-12-31T10:50:00Z'),
        storedSnapshot($this->instance, 'bbbbbbbb', '2026-12-31T11:00:15.5+01:00'),
        storedSnapshot($this->instance, 'cccccccc', '2026-12-31T10:59:44Z'),
        storedSnapshot($this->instance, 'dddddddd', '2026-12-31T11:02:00Z', 'pre_restore'),
        storedSnapshot($this->instance, 'eeeeeeee', '2026-12-31T11:03:00Z', size: 3),
        storedSnapshot($foreign, 'ffffffff', '2026-12-31T11:04:00Z'),
    ]));

    // In the restored database the first of them is still running.
    $running = backupRunAt($this, '2026-12-31 10:59:40', 'x');
    $running->forceFill(['status' => BackupRunStatus::Pending, 'snapshot_id' => null, 'started_at' => null, 'finished_at' => null])->save();

    expect(Artisan::call('launchroom:backups:adopt'))->toBe(0)
        ->and(Artisan::output())->toContain('Found 2 newer backups.');

    [$source] = ServerReplacementPlan::latestBackup($this->instance);
    expect($source?->snapshot)->toBe('cccccccc')
        ->and($source?->restoresTo?->toIso8601ZuluString())->toBe('2026-12-31T10:59:44Z')
        ->and(BackupRun::query()->where('service_instance_id', $this->instance->id)->pluck('snapshot_id')->sort()->values()->all())->toBe(['aaaaaaaa', 'bbbbbbbb', 'cccccccc'])
        ->and($running->refresh()->status)->toBe(BackupRunStatus::Succeeded);

    // Run again, nothing is recorded twice.
    Artisan::call('launchroom:backups:adopt');
    expect(Artisan::output())->toContain('Found 0 newer backups.');
});

test('a storage that can’t be read fails with its name', function (): void {
    touch($this->dir.'/fail');

    expect(Artisan::call('launchroom:backups:adopt'))->toBe(1)
        ->and(Artisan::output())->toContain('Could not read '.$this->destination->name);
});
