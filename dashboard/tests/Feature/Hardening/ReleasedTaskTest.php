<?php

declare(strict_types=1);

use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\ServerRole;
use App\Events\DaemonTaskFinished;
use App\Models\DaemonTask;
use App\Models\Server;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeDaemon;
use Tests\Support\ProtocolSchemas;

/*
| A launchroomd restart hands running tasks back ("released", docs/03 §7):
| they are retried, not failed or cancelled, without using up an attempt.
*/

beforeEach(function (): void {
    $seed = random_bytes(32);
    $this->server = Server::factory()->withSigningSeed($seed)->online()->create(['roles' => [ServerRole::Runtime]]);
    $this->daemon = new FakeDaemon($seed)->as($this->server->public_id);
    $this->task = DaemonTask::query()->create([
        'team_id' => $this->server->team_id, 'type' => DaemonTaskType::Logs, 'max_attempts' => 1,
        'spec' => (object) ['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'tail' => 100, 'follow' => false],
    ]);
    $this->lease = fn (): TestResponse => $this->daemon->send($this, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['logs']]);
    $this->release = fn (int $attempt): TestResponse => $this->daemon->send($this, 'POST', "/daemon/v1/tasks/{$this->task->public_id}/complete",
        ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $attempt, 'outcome' => 'released', 'error' => 'launchroomd stopped before the task finished: context canceled'],
        ['Idempotency-Key' => "{$this->task->public_id}:{$attempt}"]);
});

test('the protocol fixture is schema-valid', function (): void {
    expect(ProtocolSchemas::errors('task-completion', (string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-completion.released.json')))->toBe([]);
});

test('a released task is requeued at once and keeps its attempt budget', function (): void {
    ($this->lease)();
    ($this->release)(1)->assertNoContent();

    $task = $this->task->refresh();
    expect($task->status)->toBe(DaemonTaskStatus::Pending)
        ->and($task->server_id)->toBeNull()
        ->and($task->max_attempts)->toBe(2);

    // Leased again (attempt 2) and completed normally.
    expect(($this->lease)()->json('tasks.0.attempt'))->toBe(2);
    $this->daemon->send($this, 'POST', "/daemon/v1/tasks/{$this->task->public_id}/complete",
        ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => 2, 'outcome' => 'succeeded'],
        ['Idempotency-Key' => "{$this->task->public_id}:2"])->assertNoContent();

    expect($this->task->refresh()->status)->toBe(DaemonTaskStatus::Succeeded);
});

test('a released task past its deadline fails instead', function (): void {
    ($this->lease)();
    $this->task->refresh()->forceFill(['deadline_at' => now()->subSecond()])->save();

    ($this->release)(1)->assertNoContent();

    expect($this->task->refresh()->status)->toBe(DaemonTaskStatus::Failed)
        ->and($this->task->error)->toContain('launchroomd stopped');
});

/*
| Work that must not start over (RELIABILITY-3): a release, seed or sanitize
| command, a restore, an import or a cron's run now that launchroomd stopped
| part-way fails with a sentence instead of running again from the start.
*/

dataset('tasks that run once', [
    'release command' => [DaemonTaskType::RunOnce, DaemonTaskPurpose::Release],
    'seed command' => [DaemonTaskType::RunOnce, DaemonTaskPurpose::Seed],
    'sanitize command' => [DaemonTaskType::RunOnce, DaemonTaskPurpose::Sanitize],
    'restore' => [DaemonTaskType::Restore, null],
    'database import' => [DaemonTaskType::DbImport, null],
    'database upgrade copy' => [DaemonTaskType::DbImport, DaemonTaskPurpose::DatabaseUpgrade],
    'volume import' => [DaemonTaskType::VolumeImport, null],
    'cron run now' => [DaemonTaskType::CronRequest, null],
]);

/**
 * A task of $type leased to the test server as attempt 1 (the spec is never read here).
 */
function leasedOnce(Server $server, DaemonTaskType $type, ?DaemonTaskPurpose $purpose): DaemonTask
{
    $task = DaemonTask::query()->create([
        'team_id' => $server->team_id, 'type' => $type, 'purpose' => $purpose, 'max_attempts' => 1, 'spec' => (object) [],
    ]);
    $task->forceFill([
        'server_id' => $server->id, 'pinned_to_server' => true, 'attempt' => 1, 'leased_at' => now(),
        'lease_expires_at' => now()->addMinute(), 'deadline_at' => now()->addHour(),
    ]);
    $task->transitionTo(DaemonTaskStatus::Leased);

    return $task;
}

test('a released task that must not start over fails instead of being requeued', function (DaemonTaskType $type, ?DaemonTaskPurpose $purpose): void {
    Event::fake([DaemonTaskFinished::class]);
    $task = leasedOnce($this->server, $type, $purpose);

    $this->daemon->send($this, 'POST', "/daemon/v1/tasks/{$task->public_id}/complete",
        ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => 1, 'outcome' => 'released'],
        ['Idempotency-Key' => "{$task->public_id}:1"])->assertNoContent();

    $task->refresh();
    expect($task->status)->toBe(DaemonTaskStatus::Failed)
        ->and($task->completed_attempt)->toBe(1)
        ->and($task->max_attempts)->toBe(1)
        ->and($task->error)->toContain('not started again');
})->with('tasks that run once');

test('a released start check of a generated Dockerfile is requeued', function (): void {
    $task = leasedOnce($this->server, DaemonTaskType::RunOnce, DaemonTaskPurpose::DockerfileCheck);

    $this->daemon->send($this, 'POST', "/daemon/v1/tasks/{$task->public_id}/complete",
        ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => 1, 'outcome' => 'released'],
        ['Idempotency-Key' => "{$task->public_id}:1"])->assertNoContent();

    expect($task->refresh()->status)->toBe(DaemonTaskStatus::Pending)
        ->and($task->max_attempts)->toBe(2);
});
