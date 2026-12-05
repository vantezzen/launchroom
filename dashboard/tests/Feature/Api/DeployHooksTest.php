<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\DeployHook;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\ServiceSettings;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
 * Deploy hooks (U70, D124, docs/16 §1.5): a URL that deploys one service in
 * one environment, as its own robot. Shown once, hashed, audited,
 * revocable, rate-limited; owners and admins manage them.
 */

beforeEach(function (): void {
    Projects::useTestKek();
    RateLimiter::clear('hook-ip:127.0.0.1');
});

function hookWebInstance(DeploymentUi $world): ServiceInstance
{
    return ServiceInstance::query()->where('service_id', $world->web->id)->sole();
}

/**
 * @return array{hook: array<string, mixed>, url: string}
 */
function createHook(User $actor, ServiceInstance $instance): array
{
    resolve('auth')->forgetGuards();

    /** @var array{hook: array<string, mixed>, url: string} */
    return test()->actingAs($actor)
        ->postJson('/settings/deploy-hooks', ['name' => 'Contentful', 'target' => $instance->public_id])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->json();
}

test('policy matrix: owners and admins create and revoke hooks, everyone sees them', function (TeamRole $role, bool $manages): void {
    $world = DeploymentUi::make();
    $instance = hookWebInstance($world);
    $actor = $world->member($role);
    $created = createHook($world->member(TeamRole::Owner), $instance);

    $this->actingAs($actor)->get('/settings/tokens')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->has('ci.hooks', 1)
            ->missing('ci.hooks.0.url')
            ->where('ci.hooks.0.serviceName', 'web')
            ->where('ci.canManage', $manages)
            ->has('ci.hookTargets', $manages ? 1 : 0));

    $response = $this->actingAs($actor)->postJson('/settings/deploy-hooks', ['name' => 'Sanity', 'target' => $instance->public_id]);
    $manages ? $response->assertCreated() : $response->assertForbidden();

    $revoke = $this->actingAs($actor)->delete('/settings/deploy-hooks/'.$created['hook']['id']);
    $manages ? $revoke->assertRedirect() : $revoke->assertForbidden();
    expect(DeployHook::query()->where('public_id', $created['hook']['id'])->exists())->toBe(! $manages);
})->with([
    'owner' => [TeamRole::Owner, true],
    'admin' => [TeamRole::Admin, true],
    'developer' => [TeamRole::Developer, false],
    'viewer' => [TeamRole::Viewer, false],
]);

test('the URL is shown once, only its hash is stored, and calling it deploys as the hook', function (): void {
    $world = DeploymentUi::make();
    $instance = hookWebInstance($world);
    $created = createHook($world->member(TeamRole::Owner), $instance);
    $hook = DeployHook::query()->sole();
    $secret = (string) str($created['url'])->after('token=');

    expect($created['url'])->toStartWith(url('/api/v1/hooks/'.$hook->public_id).'?token=lr_hook_')
        ->and($hook->secret_hash)->toBe(hash('sha256', $secret))
        ->and(json_encode($hook->toArray(), JSON_THROW_ON_ERROR))->not->toContain($secret)->not->toContain($hook->secret_hash)
        ->and($hook->hint)->toBe('lr_hook_…'.substr($secret, -4));

    $before = Deployment::query()->count();
    resolve('auth')->forgetGuards();
    $this->postJson($created['url'])->assertAccepted()->assertJsonPath('data.status', 'queued');

    $deployment = Deployment::query()->latest('id')->firstOrFail();
    expect(Deployment::query()->count())->toBe($before + 1)
        ->and($deployment->service_instance_id)->toBe($instance->id)
        ->and($deployment->actor_id)->toBe($hook->robot_user_id)
        ->and($hook->refresh()->last_used_at)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::DeployHookCalled->value)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', AuditAction::DeployHookCreated->value)->count())->toBe(1);
});

test('a wrong secret and an unknown hook answer the same 404; a revoked hook stops at once', function (): void {
    $world = DeploymentUi::make();
    $owner = $world->member(TeamRole::Owner);
    $created = createHook($owner, hookWebInstance($world));
    $id = $created['hook']['id'];
    resolve('auth')->forgetGuards();

    $this->postJson("/api/v1/hooks/{$id}?token=lr_hook_wrong")->assertNotFound()->assertJsonPath('error.code', 'not_found');
    $this->postJson("/api/v1/hooks/{$id}")->assertNotFound();
    $this->postJson('/api/v1/hooks/dhk_01JB7Z6X9Q3T8M5N2P4R6S8V0W?token=lr_hook_x')->assertNotFound()->assertJsonPath('error.code', 'not_found');

    $this->actingAs($owner)->delete("/settings/deploy-hooks/{$id}")->assertRedirect();
    resolve('auth')->forgetGuards();
    $this->postJson($created['url'])->assertNotFound();
    expect(AuditEvent::query()->where('action', AuditAction::DeployHookRevoked->value)->count())->toBe(1);
});

test('a hook deploys at most 6 times a minute', function (): void {
    $world = DeploymentUi::make();
    $created = createHook($world->member(TeamRole::Owner), hookWebInstance($world));
    resolve('auth')->forgetGuards();

    for ($i = 0; $i < 6; $i++) {
        expect($this->postJson($created['url'])->status())->not->toBe(429);
    }

    $this->postJson($created['url'])->assertTooManyRequests();
});

test('another team\'s service or hook is out of reach', function (): void {
    $world = DeploymentUi::make();
    $other = DeploymentUi::make();
    $owner = $world->member(TeamRole::Owner);

    $this->actingAs($owner)
        ->postJson('/settings/deploy-hooks', ['name' => 'x', 'target' => hookWebInstance($other)->public_id])
        ->assertUnprocessable();

    $theirs = createHook($other->member(TeamRole::Owner), hookWebInstance($other));
    resolve('auth')->forgetGuards();
    $this->actingAs($owner)->delete('/settings/deploy-hooks/'.$theirs['hook']['id'])->assertNotFound();
});

test('Settings → Deploy lists the service’s own hooks and offers it as the only target', function (): void {
    $world = DeploymentUi::make();
    $instance = hookWebInstance($world);
    createHook($world->member(TeamRole::Owner), $instance);
    $settings = resolve(ServiceSettings::class);

    $forOwner = $settings->for($instance->refresh(), $world->member(TeamRole::Owner))->deployHooks;
    $forDeveloper = $settings->for($instance->refresh(), $world->member(TeamRole::Developer))->deployHooks;
    $database = $settings->for(ServiceInstance::query()->where('service_id', $world->postgres->id)->sole(), $world->member(TeamRole::Owner))->deployHooks;

    expect($forOwner?->hooks)->toHaveCount(1)
        ->and($forOwner?->target?->id)->toBe($instance->public_id)
        ->and($forOwner?->canManage)->toBeTrue()
        ->and($forDeveloper?->canManage)->toBeFalse()
        ->and($database)->toBeNull();
});
