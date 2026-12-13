<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Domains\DnsCheckData;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\Domains\RateLimitMode;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Queries\ServiceSettings;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Rate limits at the edge and Cloudflare in front (D147, docs/22 §6.8): a
| domain's typed rate limit is checked here and by launchroomd, rendered for
| edges with the `rateLimit` feature only (fail open), and a domain resolving
| to Cloudflare says "Through Cloudflare" with whether every edge trusts it.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    [$this->server] = Projects::server($this->team, ip: '203.0.113.7');
    $this->server->forceFill(['daemon_features' => array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases())])->save();
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->web = Projects::image($this->project, 'web', port: 3000);
    $this->instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
    $this->route = fn (string $name, ?Domain $domain = null): string => route($name, array_filter([$this->project, $this->production, $this->web, $domain]));
    $this->actingAs($this->developer)->post(($this->route)('projects.domains.store'), ['hostname' => 'shop.example.com']);
    $this->domain = Domain::query()->where('hostname', 'shop.example.com')->sole();
    $this->routing = fn (array $payload) => $this->actingAs($this->developer)->put(($this->route)('projects.domains.routing', $this->domain), $payload);
});

/**
 * @return array<string, array<string, mixed>>
 */
function rltRoutes(Server $server, bool $deploy = true): array
{
    if ($deploy) {
        resolve(DeployEnvironment::class)->handle(test()->production, null, AuditActor::system());

        foreach (range(1, 4) as $round) {
            Projects::report($server);
        }
    }

    $document = resolve(RenderNodeState::class)->handle($server)->version->document;
    expect(ProtocolSchemas::errors('node-state', $document))->toBe([]);

    return collect(Projects::domainRoutes($server))->keyBy(static fn (array $route): string => $route['hosts'][0])->all();
}

$limit = [
    'mode' => 'block',
    'rules' => [
        ['prefix' => null, 'requests' => 600, 'windowSeconds' => 60],
        ['prefix' => '/login/', 'requests' => 10, 'windowSeconds' => 60],
    ],
    'except' => ['/health'],
];

test('a rate limit is saved canonical, audited by counts and rendered on the route', function () use ($limit): void {
    ($this->routing)(['rateLimit' => $limit])->assertSessionHasNoErrors();

    $saved = $this->domain->refresh()->rate_limit;
    expect($saved?->mode)->toBe(RateLimitMode::Block)
        ->and($saved?->rules[1]->prefix)->toBe('/login')
        ->and($saved?->rules[0]->prefix)->toBeNull()
        ->and($saved?->except)->toBe(['/health']);

    $audit = AuditEvent::query()->where('action', AuditAction::DomainRoutingChanged->value)->latest('id')->firstOrFail();
    expect($audit->meta['rateLimit'] ?? null)->toBe('block')
        ->and($audit->meta['rateLimitRules'] ?? null)->toBe(2)
        ->and($audit->meta['rateLimitExcept'] ?? null)->toBe(1);

    expect(rltRoutes($this->server)['shop.example.com']['rateLimit'])->toBe([
        'mode' => 'block',
        'rules' => [
            ['requests' => 600, 'windowSeconds' => 60],
            ['prefix' => '/login', 'requests' => 10, 'windowSeconds' => 60],
        ],
        'except' => ['/health'],
    ]);

    // Off again: nothing on the route.
    ($this->routing)(['rateLimit' => null])->assertSessionHasNoErrors();
    expect($this->domain->refresh()->rate_limit)->toBeNull()
        ->and(rltRoutes($this->server, deploy: false)['shop.example.com'])->not->toHaveKey('rateLimit');
});

test('rate limits are checked by grammar and bounds', function (array $rateLimit, string $field): void {
    ($this->routing)(['rateLimit' => $rateLimit])->assertSessionHasErrors($field);
    expect($this->domain->refresh()->rate_limit)->toBeNull();
})->with([
    'no rules' => [['mode' => 'block', 'rules' => []], 'rateLimit.rules'],
    'bad mode' => [['mode' => 'drop', 'rules' => [['requests' => 1, 'windowSeconds' => 60]]], 'rateLimit.mode'],
    'zero requests' => [['mode' => 'block', 'rules' => [['requests' => 0, 'windowSeconds' => 60]]], 'rateLimit.rules.0.requests'],
    'too many requests' => [['mode' => 'block', 'rules' => [['requests' => 100001, 'windowSeconds' => 60]]], 'rateLimit.rules.0.requests'],
    'long window' => [['mode' => 'block', 'rules' => [['requests' => 1, 'windowSeconds' => 3601]]], 'rateLimit.rules.0.windowSeconds'],
    'dot segment' => [['mode' => 'block', 'rules' => [['prefix' => '/a/../b', 'requests' => 1, 'windowSeconds' => 60]]], 'rateLimit.rules.0.prefix'],
    'placeholder' => [['mode' => 'block', 'rules' => [['prefix' => '/{env.X}', 'requests' => 1, 'windowSeconds' => 60]]], 'rateLimit.rules.0.prefix'],
    'twice' => [['mode' => 'block', 'rules' => [['prefix' => '/a', 'requests' => 1, 'windowSeconds' => 60], ['prefix' => '/A/', 'requests' => 1, 'windowSeconds' => 60]]], 'rateLimit.rules.1'],
    'nine rules' => [['mode' => 'block', 'rules' => array_map(static fn (int $i): array => ['requests' => $i, 'windowSeconds' => 60], range(1, 9))], 'rateLimit.rules'],
    'bad exception' => [['mode' => 'log', 'rules' => [['requests' => 1, 'windowSeconds' => 60]], 'except' => ['health']], 'rateLimit.except.0'],
]);

test('edges without the rateLimit feature serve the domain without one (fail open)', function () use ($limit): void {
    ($this->routing)(['rateLimit' => $limit])->assertSessionHasNoErrors();
    $this->server->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features ?? [], [DaemonFeature::RateLimit->value]))])->save();

    $route = rltRoutes($this->server)['shop.example.com'];
    expect($route)->not->toHaveKey('rateLimit')
        ->and($route['upstreams'])->not->toBe([]);

    $settings = resolve(ServiceSettings::class)->for($this->instance->refresh(), $this->developer);
    expect($settings->routing->rateLimitUpdate)->toBe([$this->server->name]);
});

test('a redirect domain has no rate limit', function () use ($limit): void {
    $this->actingAs($this->developer)->post(($this->route)('projects.domains.store'), ['hostname' => 'old.example.com', 'redirect' => ['url' => 'https://new.example.com', 'status' => 301, 'keepPath' => false]]);
    $old = Domain::query()->where('hostname', 'old.example.com')->sole();

    $this->actingAs($this->developer)->put(($this->route)('projects.domains.routing', $old), ['redirect' => ['url' => 'https://new.example.com', 'status' => 301, 'keepPath' => false], 'rateLimit' => $limit])
        ->assertSessionHasErrors('general');
});

test('viewers can\'t set a rate limit', function () use ($limit): void {
    $this->actingAs($this->viewer)->put(($this->route)('projects.domains.routing', $this->domain), ['rateLimit' => $limit])->assertForbidden();
    expect($this->domain->refresh()->rate_limit)->toBeNull();
});

test('a domain resolving to Cloudflare says so, with the edges that trust it', function (): void {
    $this->domain->forceFill(['verification' => new DnsCheckData(
        status: DnsCheckStatus::Ok, hostname: 'shop.example.com', addresses: ['104.16.1.1'], expected: ['203.0.113.7'], cname: null,
        message: '', checkedAt: now()->toIso8601String(), proxy: 'Cloudflare', reachedOverHttp: true,
    )])->save();

    $settings = resolve(ServiceSettings::class)->for($this->instance->refresh(), $this->developer);
    $domain = collect($settings->domains)->firstWhere('hostname', 'shop.example.com');

    expect($domain?->throughCloudflare)->toBeTrue()
        ->and($settings->edges[0]->cloudflareTrust)->toBeTrue()
        ->and($settings->edges[0]->rateLimit)->toBeTrue();

    $this->server->forceFill(['daemon_features' => [DaemonFeature::RouteRules->value]])->save();
    $settings = resolve(ServiceSettings::class)->for($this->instance->refresh(), $this->developer);
    expect($settings->edges[0]->cloudflareTrust)->toBeFalse();
});
