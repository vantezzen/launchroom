<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Enums\TeamRole;
use App\Exceptions\ApiError;
use App\Http\Api\StreamSlot;
use App\Http\Api\StreamSlots;
use App\Models\DaemonTask;
use App\Models\User;
use Illuminate\Http\Request;
use Tests\Support\Api;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
 * Open server-sent event streams are capped per token, per person and for
 * the whole dashboard (docs/16 §2.3, StreamSlots): each holds a PHP thread
 * shared with launchroomd's calls, and the rate limit alone does not bound
 * how many are open at once. A response whose body was not read yet is a
 * stream that is still open.
 */

beforeEach(fn () => Projects::useTestKek());

test('a token cannot open more streams than its cap', function (): void {
    config(['api.streams.max_per_token' => 1]);
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $token = Api::token($world->member(TeamRole::Viewer), $world->team, [ApiAbility::Read]);
    $uri = "deployments/{$deployment->public_id}/logs/stream";

    $open = Api::get($uri, $token)->assertOk();

    Api::get($uri, $token)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_streams');

    // The first stream ends (its deployment settled): its slot is free again.
    expect($open->streamedContent())->toContain("event: end\n");
    expect(Api::get($uri, $token)->assertOk()->streamedContent())->toContain("event: end\n");
});

test('a person cannot get around the cap with more tokens', function (): void {
    config(['api.streams.max_per_token' => 5, 'api.streams.max_per_user' => 1]);
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $viewer = $world->member(TeamRole::Viewer);
    $first = Api::token($viewer, $world->team, [ApiAbility::Read]);
    $second = Api::token($viewer, $world->team, [ApiAbility::Read]);
    $uri = "deployments/{$deployment->public_id}/logs/stream";

    Api::get($uri, $first)->assertOk();

    Api::get($uri, $second)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_streams')
        ->assertJsonPath('error.message', 'You already have the most log streams open at once. Close one and try again.');
});

test('the dashboard caps open streams across everyone and starts no tails above it', function (): void {
    config(['api.streams.max_open' => 1]);
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $viewer = Api::token($world->member(TeamRole::Viewer), $world->team, [ApiAbility::Read]);
    $developer = Api::token($world->member(TeamRole::Developer), $world->team, [ApiAbility::Read]);

    Api::get("deployments/{$deployment->public_id}/logs/stream", $viewer)->assertOk();
    $tasks = DaemonTask::query()->where('server_id', $world->server->id)->count();

    Api::get("environments/{$world->production->public_id}/logs/stream?service={$world->web->public_id}", $developer)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'too_many_streams');

    expect(DaemonTask::query()->where('server_id', $world->server->id)->count())->toBe($tasks);
});

test('a stream ends after its maximum length by default well under five minutes', function (): void {
    expect(config()->integer('api.streams.max_seconds'))->toBeLessThanOrEqual(120)
        ->and(config()->integer('api.streams.max_per_token'))->toBeLessThanOrEqual(4)
        ->and(config()->integer('api.streams.max_open'))->toBeLessThan(10);
});

test('a released slot is free again at once and a slot is released only once', function (): void {
    config(['api.streams.max_per_token' => 1, 'api.streams.max_per_user' => 1]);
    $world = DeploymentUi::make();
    $viewer = $world->member(TeamRole::Viewer);
    $request = Request::create('/api/v1/x');
    $request->setUserResolver(static fn (): User => $viewer);
    $slots = new StreamSlots;

    $first = $slots->acquire($request);
    expect(fn (): StreamSlot => $slots->acquire($request))->toThrow(ApiError::class);

    $first->release();
    $first->release();
    $second = $slots->acquire($request);

    // The double release above did not free the second slot.
    expect(fn (): StreamSlot => $slots->acquire($request))->toThrow(ApiError::class);
    $second->release();
});
