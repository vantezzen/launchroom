<?php

declare(strict_types=1);

use App\Actions\Daemons\StoreLogBatch;
use App\Data\Protocol\V1\LogBatch;
use App\Enums\LogSourceKind;
use App\Enums\VariableType;
use App\Jobs\Logs\DetectRuntimeFindingsJob;
use App\Models\Deployment;
use App\Models\LogChunk;
use App\Models\Placement;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Deployments\DeploymentSnapshots;
use App\Support\PublicId;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
 * A running app ships a log batch every few seconds: which variables are
 * secret is remembered between batches, their values never are.
 */

beforeEach(fn () => Projects::useTestKek());

/**
 * One batch the way a request stores it: nothing left in memory from the one before.
 */
function shipLine(DeploymentUi $world, int $deploymentId, string $text, int $seq): string
{
    app()->forgetScopedInstances();
    $placement = Placement::query()->where('deployment_id', $deploymentId)->firstOrFail();
    resolve(StoreLogBatch::class)->handle($world->server, LogBatch::validateAndCreate(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LogBatch', 'chunks' => [[
        'source' => ['kind' => LogSourceKind::Workload->value, 'id' => $placement->workload_id],
        'seq' => $seq,
        'lines' => [['time' => '2026-10-18T12:00:0'.$seq.'Z', 'stream' => 'stdout', 'text' => $text]],
    ]]]));

    return LogChunk::query()->latest('id')->firstOrFail()->lines[0]['text'];
}

test('later batches stay masked without reading the revision, and no secret reaches the cache', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $world->variable('API_TOKEN', 'tok_live_9f8e7d6c5b4a', VariableType::Secret);
    $world->deploy();
    $deployment = $world->latest($world->web);

    expect(shipLine($world, $deployment->id, 'one tok_live_9f8e7d6c5b4a', 1))->toBe('one ***');

    $cached = Cache::get("launchroom:logs:secret-keys:{$deployment->id}:{$deployment->revision_id}");
    expect($cached)->toContain('API_TOKEN')
        ->and(json_encode($cached, JSON_THROW_ON_ERROR))->not->toContain('tok_live');

    DB::enableQueryLog();
    expect(shipLine($world, $deployment->id, 'two tok_live_9f8e7d6c5b4a', 2))->toBe('two ***')
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $sql): bool => str_contains($sql, '"environment_revisions"')))->toBeEmpty();
});

test('a secret that is added or changed is masked in the next batch', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $world->variable('API_TOKEN', 'tok_live_9f8e7d6c5b4a', VariableType::Secret);
    $world->deploy();
    $first = $world->latest($world->web);
    shipLine($world, $first->id, 'warm', 1);

    // A new value in the running deployment's own environment (a rotated password).
    $project = $first->environment->project;
    $env = resolve(ProjectKeyring::class)->decryptSnapshot($project, $first->public_id, (string) $first->env_snapshot);
    resolve(DeploymentSnapshots::class)->store($project, $first, [...$env, 'API_TOKEN' => 'tok_live_rotated_1']);
    expect(shipLine($world, $first->id, 'new tok_live_rotated_1', 2))->toBe('new ***');

    // A new secret comes with a new deployment.
    $world->variable('OTHER_KEY', 'other_1a2b3c4d5e', VariableType::Secret);
    $world->deploy();
    $second = $world->latest($world->web);
    expect($second->id)->not->toBe($first->id)
        ->and(shipLine($world, $second->id, 'both other_1a2b3c4d5e tok_live_9f8e7d6c5b4a', 3))->toBe('both *** ***');
});

test('a secret generated for the deployment itself is masked in its own logs', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $project = $deployment->environment->project;
    expect(shipLine($world, $deployment->id, 'before base64:generatedkey123', 1))->toBe('before base64:generatedkey123');

    DB::table('deployments')->where('id', $deployment->id)->update(['plan' => json_encode(['summary' => ['generatedSecrets' => [['name' => 'APP_KEY', 'length' => 32, 'encoding' => 'base64']]]])]);
    $env = resolve(ProjectKeyring::class)->decryptSnapshot($project, $deployment->public_id, (string) $deployment->refresh()->env_snapshot);
    resolve(DeploymentSnapshots::class)->store($project, $deployment, [...$env, 'APP_KEY' => 'base64:generatedkey123']);

    expect(shipLine($world, $deployment->id, 'key base64:generatedkey123', 2))->toBe('key ***');
});

test('several batches share one look for runtime findings, half a minute later', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    Queue::fake([DetectRuntimeFindingsJob::class]);

    foreach ([1, 2, 3] as $seq) {
        shipLine($world, $deployment->id, "line {$seq}", $seq);
    }

    Queue::assertPushedTimes(DetectRuntimeFindingsJob::class, 1);
    Queue::assertPushed(DetectRuntimeFindingsJob::class, static fn (DetectRuntimeFindingsJob $job): bool => $job->delay === DetectRuntimeFindingsJob::DELAY_SECONDS && $job instanceof ShouldBeUnique);
});

test('the lines of many containers cost no more queries than those of one', function (): void {
    $world = DeploymentUi::make();
    $first = Placement::query()->where('deployment_id', $world->latest($world->web)->id)->firstOrFail();
    $all = [$first];

    foreach (range(1, 5) as $n) {
        $deployment = $first->deployment->replicate()->forceFill(['public_id' => PublicId::generate(Deployment::publicIdPrefix())]);
        $deployment->save();
        $placement = $first->replicate()->forceFill(['workload_id' => PublicId::generate('wl'), 'deployment_id' => $deployment->id]);
        $placement->save();
        $all[] = $placement;
    }

    $ship = static function (array $placements, int $seq) use ($world): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        resolve(StoreLogBatch::class)->handle($world->server, LogBatch::validateAndCreate(['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LogBatch', 'chunks' => array_map(static fn (Placement $placement): array => [
            'source' => ['kind' => LogSourceKind::Workload->value, 'id' => $placement->workload_id],
            'seq' => $seq,
            'lines' => [['time' => "2026-10-18T12:00:0{$seq}Z", 'stream' => 'stdout', 'text' => 'GET / 200']],
        ], $placements)]));

        return count(DB::getQueryLog());
    };
    $ship($all, 1); // fills the cache of secret names

    expect($ship($all, 2))->toBe($ship([$first], 3))
        ->and(LogChunk::query()->whereIn('source_id', array_column($all, 'workload_id'))->count())->toBe(13);
});
