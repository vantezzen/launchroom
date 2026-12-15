<?php

declare(strict_types=1);

use App\Actions\Daemons\StoreLogBatch;
use App\Actions\Logs\PruneBuildLogs;
use App\Data\Protocol\V1\LogBatch;
use App\Enums\DaemonTaskPurpose;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStatus;
use App\Enums\LogSourceKind;
use App\Models\DaemonTask;
use App\Models\LogChunk;
use App\Models\Placement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeploymentUi;
use Tests\Support\LogChunks;
use Tests\Support\Projects;

/*
| Build and deploy logs (not runtime) are bounded (docs/15 §7): pruned after
| `launchroom.logs.build_retention_days` once their deployment or task ended,
| and a server can't grow them without limit (late chunks and chunks beyond
| `max_source_mb` per deployment or task are dropped at ingest).
*/

beforeEach(fn () => Projects::useTestKek());

/**
 * @param  list<string>  $texts
 */
function buildLogBatch(LogSourceKind $kind, string $id, array $texts, int $seq): LogBatch
{
    return LogBatch::validateAndCreate(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LogBatch', 'chunks' => [[
        'source' => ['kind' => $kind->value, 'id' => $id],
        'seq' => $seq,
        'lines' => array_map(static fn (string $text): array => ['time' => '2026-10-18T12:00:00Z', 'stream' => 'stdout', 'text' => $text], $texts),
    ]]]);
}

function endedTask(DeploymentUi $world, CarbonImmutable $finished, ?DaemonTaskPurpose $purpose = null): DaemonTask
{
    $task = DaemonTask::query()->create([
        'team_id' => $world->team->id, 'server_id' => $world->server->id, 'type' => DaemonTaskType::Inventory,
        'spec' => (object) [], 'max_attempts' => 1, 'timeout_seconds' => 60, 'purpose' => $purpose,
    ]);
    DB::table('daemon_tasks')->where('id', $task->id)->update(['status' => DaemonTaskStatus::Succeeded->value, 'finished_at' => $finished]);

    return $task->refresh();
}

test('build logs of deployments that ended long ago are pruned; the live deployment and recent history stay', function (): void {
    $world = DeploymentUi::make();
    $ended = $world->latest($world->postgres);
    $live = $world->latest($world->web);
    $now = CarbonImmutable::now();

    expect($live->status)->toBe(DeploymentStatus::Active);

    $world->logs($ended, ['old build'], 101, 'build');
    $world->logs($live, ['live build'], 101, 'build');
    DB::table('deployments')->where('id', $ended->id)->update(['status' => DeploymentStatus::Failed->value]);
    DB::table('deployments')->whereIn('id', [$ended->id, $live->id])->update(['finished_at' => $now->subDays(200)]);

    $oldTask = endedTask($world, $now->subDays(200));
    $recentTask = endedTask($world, $now->subDays(2));
    $command = endedTask($world, $now->subDays(200), DaemonTaskPurpose::CommandRun);

    foreach ([$oldTask, $recentTask, $command] as $i => $task) {
        LogChunks::create([
            'team_id' => $world->team->id, 'server_id' => $world->server->id, 'daemon_task_id' => $task->id,
            'source_kind' => LogSourceKind::Task, 'source_id' => $task->public_id, 'seq' => 1 + $i,
            'lines' => [['time' => '2026-10-18T12:00:00Z', 'stream' => 'stdout', 'text' => "task {$i}"]],
        ]);
    }

    $texts = static fn (): array => LogChunk::query()->get()->flatMap(static fn (LogChunk $chunk): array => array_column($chunk->lines, 'text'))->all();

    // Within the newest deployments of the service: kept however old.
    config(['launchroom.logs.build_keep_deployments' => 10]);
    resolve(PruneBuildLogs::class)->handle($now);
    expect($texts())->toContain('old build', 'live build')->not->toContain('task 0');

    config(['launchroom.logs.build_keep_deployments' => 0]);
    expect(resolve(PruneBuildLogs::class)->handle($now))->toBeGreaterThan(0);
    expect($texts())->toContain('live build', 'task 1', 'task 2')
        ->not->toContain('old build', 'task 0');

    expect(resolve(PruneBuildLogs::class)->handle($now))->toBe(0);
});

test('the prune command deletes old build logs too', function (): void {
    $world = DeploymentUi::make();
    $task = endedTask($world, CarbonImmutable::now()->subDays(400));
    LogChunks::create([
        'team_id' => $world->team->id, 'server_id' => $world->server->id, 'daemon_task_id' => $task->id,
        'source_kind' => LogSourceKind::Task, 'source_id' => $task->public_id, 'seq' => 1,
        'lines' => [['time' => '2026-10-18T12:00:00Z', 'stream' => 'stdout', 'text' => 'ancient']],
    ]);

    $this->artisan('launchroom:logs:prune')->assertSuccessful();

    expect(LogChunk::query()->where('daemon_task_id', $task->id)->exists())->toBeFalse();
});

test('a server cannot ship build lines long after their task or deployment ended', function (): void {
    $world = DeploymentUi::make();
    $first = $world->latest($world->postgres);
    DB::table('deployments')->where('id', $first->id)->update(['status' => DeploymentStatus::Failed->value, 'finished_at' => now()->subMinutes(5)]);
    $store = resolve(StoreLogBatch::class);
    $task = endedTask($world, CarbonImmutable::now()->subMinutes(5));

    // Just ended: late lines are still welcome.
    $store->handle($world->server, buildLogBatch(LogSourceKind::Deployment, $first->public_id, ['draining'], 900));
    $store->handle($world->server, buildLogBatch(LogSourceKind::Task, $task->public_id, ['last words'], 900));
    expect(LogChunk::query()->where('seq', 900)->count())->toBe(2);

    DB::table('deployments')->where('id', $first->id)->update(['finished_at' => now()->subHours(3)]);
    DB::table('daemon_tasks')->where('id', $task->id)->update(['finished_at' => now()->subHours(3)]);

    $store->handle($world->server, buildLogBatch(LogSourceKind::Deployment, $first->public_id, ['refill'], 901));
    $store->handle($world->server, buildLogBatch(LogSourceKind::Task, $task->public_id, ['refill'], 901));
    expect(LogChunk::query()->where('seq', 901)->count())->toBe(0);
});

test('build lines beyond the per-deployment limit are dropped; runtime lines are not counted', function (): void {
    config(['launchroom.logs.max_source_mb' => 1]);
    $world = DeploymentUi::make();
    $live = $world->latest($world->web);
    $placement = Placement::query()->where('deployment_id', $live->id)->firstOrFail();
    $store = resolve(StoreLogBatch::class);

    $world->logs($live, ['big build'], 500, 'build');
    LogChunk::query()->where('deployment_id', $live->id)->where('seq', 500)->update(['bytes' => 1024 * 1024 - 10]);

    $store->handle($world->server, buildLogBatch(LogSourceKind::Deployment, $live->public_id, ['one line too many'], 501));
    expect(LogChunk::query()->where('seq', 501)->exists())->toBeFalse();

    // Increasing sequence numbers don't help either.
    $store->handle($world->server, buildLogBatch(LogSourceKind::Deployment, $live->public_id, ['again'], 502));
    expect(LogChunk::query()->where('seq', 502)->exists())->toBeFalse();

    // Runtime output is pruned on its own schedule and still stored.
    $store->handle($world->server, buildLogBatch(LogSourceKind::Workload, $placement->workload_id, ['listening on :80'], 503));
    expect(LogChunk::query()->where('seq', 503)->where('runtime', true)->exists())->toBeTrue();
});
