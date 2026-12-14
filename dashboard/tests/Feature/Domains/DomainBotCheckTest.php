<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Security\ProvisionBotCheckKeys;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Domains\DomainBotCheckData;
use App\Data\Domains\DomainRedirectData;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Specs\DomainSpec;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DomainKind;
use App\Enums\Domains\BotCheckMode;
use App\Enums\ServerRole;
use App\Enums\TeamRole;
use App\Events\NodeStateInvalidated;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\Security\BotCheckKey;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Queries\ServiceSettings;
use App\Services\Security\BotCheckKeys;
use App\Support\Ingress\DomainRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Bot protection at the edge (D158): a domain's typed bot check is checked
| here and by launchroomd, rendered only where the app serves anyone (never
| beside forward auth, on stopped, maintenance or redirect routes) and for
| edges with the `botCheck` feature (fail open). The team's key is sealed to
| each of its edges, rotated after 30 days, the previous one kept 7 days.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    [$this->server, $this->keypair] = Projects::server($this->team, ip: '203.0.113.7');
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

afterEach(fn () => CarbonImmutable::setTestNow());

/**
 * @return array<string, mixed>
 */
function bctState(Server $server, bool $deploy = true): array
{
    if ($deploy) {
        resolve(DeployEnvironment::class)->handle(test()->production, null, AuditActor::system());

        foreach (range(1, 4) as $round) {
            Projects::report($server);
        }
    }

    $document = resolve(RenderNodeState::class)->handle($server)->version->document;
    expect(ProtocolSchemas::errors('node-state', $document))->toBe([]);

    return json_decode($document, true, 64, JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $state
 * @return array<string, mixed>
 */
function bctRoute(array $state, string $host = 'shop.example.com'): array
{
    return collect($state['routes'])->first(static fn (array $route): bool => $route['hosts'][0] === $host) ?? [];
}

/**
 * @return array{serverId: string, purpose: string, values: array<string, string>}
 */
function bctOpen(string $sealed, string $keypair): array
{
    $plaintext = sodium_crypto_box_seal_open((string) base64_decode($sealed, true), $keypair);
    expect($plaintext)->toBeString();

    return json_decode((string) $plaintext, true, 8, JSON_THROW_ON_ERROR);
}

test('bot protection is saved canonical, audited, rendered on the route with the team key sealed to the edge', function (): void {
    ($this->routing)(['botCheck' => ['mode' => 'on', 'except' => ['/webhooks/', '/embed']]])->assertSessionHasNoErrors();

    $saved = $this->domain->refresh()->bot_check;
    expect($saved?->mode)->toBe(BotCheckMode::On)
        ->and($saved?->except)->toBe(['/webhooks', '/embed']);

    $audit = AuditEvent::query()->where('action', AuditAction::DomainRoutingChanged->value)->latest('id')->firstOrFail();
    expect($audit->meta['botCheck'] ?? null)->toBe('on')
        ->and($audit->meta['botCheckExcept'] ?? null)->toBe(2);

    // Turning it on created the team's key before the first render.
    $key = BotCheckKey::query()->where('team_id', $this->team->id)->sole();
    $state = bctState($this->server);

    expect(bctRoute($state)['botCheck'])->toBe(['mode' => 'on', 'except' => ['/webhooks', '/embed']]);

    $opened = bctOpen($state['ingress']['botCheck']['sealed'], $this->keypair);
    expect($opened['serverId'])->toBe($this->server->public_id)
        ->and($opened['purpose'])->toBe('bot_check')
        ->and(array_keys($opened['values']))->toBe(['key', 'keyId'])
        ->and($opened['values']['keyId'])->toBe((string) $key->id)
        ->and(strlen((string) base64_decode($opened['values']['key'], true)))->toBe(32);

    // The key never shows in the document or the page props.
    $settings = resolve(ServiceSettings::class)->for($this->instance->refresh(), $this->developer);
    expect(json_encode($settings->toArray()))->not->toContain($opened['values']['key'])
        ->and(collect($settings->domains)->firstWhere('hostname', 'shop.example.com')?->botCheck?->mode)->toBe(BotCheckMode::On)
        ->and($settings->routing->botCheckUpdate)->toBe([]);

    // Log only, then off: the route follows.
    ($this->routing)(['botCheck' => ['mode' => 'log']])->assertSessionHasNoErrors();
    expect(bctRoute(bctState($this->server, deploy: false))['botCheck'])->toBe(['mode' => 'log']);

    ($this->routing)(['botCheck' => null])->assertSessionHasNoErrors();
    expect($this->domain->refresh()->bot_check)->toBeNull()
        ->and(bctRoute(bctState($this->server, deploy: false)))->not->toHaveKey('botCheck');
});

test('bot protection is checked by grammar and bounds', function (array $botCheck, string $field): void {
    ($this->routing)(['botCheck' => $botCheck])->assertSessionHasErrors($field);
    expect($this->domain->refresh()->bot_check)->toBeNull()
        ->and(BotCheckKey::query()->count())->toBe(0);
})->with([
    'bad mode' => [['mode' => 'block'], 'botCheck.mode'],
    'no mode' => [['except' => ['/a']], 'botCheck.mode'],
    'relative path' => [['mode' => 'on', 'except' => ['webhooks']], 'botCheck.except.0'],
    'dot segment' => [['mode' => 'on', 'except' => ['/a/../b']], 'botCheck.except.0'],
    'placeholder' => [['mode' => 'on', 'except' => ['/{env.X}']], 'botCheck.except.0'],
    'twice' => [['mode' => 'on', 'except' => ['/a', '/a/']], 'botCheck.except.1'],
    'seventeen paths' => [['mode' => 'on', 'except' => array_map(static fn (int $i): string => "/p{$i}", range(1, 17))], 'botCheck.except'],
]);

test('edges without the botCheck feature serve the domain without it and get no key (fail open)', function (): void {
    ($this->routing)(['botCheck' => ['mode' => 'on']])->assertSessionHasNoErrors();
    $this->server->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features ?? [], [DaemonFeature::BotCheck->value]))])->save();

    $state = bctState($this->server);
    $route = bctRoute($state);
    expect($route)->not->toHaveKey('botCheck')
        ->and($route['upstreams'])->not->toBe([])
        ->and($state['ingress'] ?? [])->not->toHaveKey('botCheck');

    $settings = resolve(ServiceSettings::class)->for($this->instance->refresh(), $this->developer);
    expect($settings->routing->botCheckUpdate)->toBe([$this->server->name]);
});

test('a redirect domain has no bot protection', function (): void {
    $this->actingAs($this->developer)->post(($this->route)('projects.domains.store'), ['hostname' => 'old.example.com', 'redirect' => ['url' => 'https://new.example.com', 'status' => 301, 'keepPath' => false]]);
    $old = Domain::query()->where('hostname', 'old.example.com')->sole();

    $this->actingAs($this->developer)->put(($this->route)('projects.domains.routing', $old), ['redirect' => ['url' => 'https://new.example.com', 'status' => 301, 'keepPath' => false], 'botCheck' => ['mode' => 'on']])
        ->assertSessionHasErrors('general');
});

test('viewers can\'t set bot protection', function (): void {
    $this->actingAs($this->viewer)->put(($this->route)('projects.domains.routing', $this->domain), ['botCheck' => ['mode' => 'on']])->assertForbidden();
    expect($this->domain->refresh()->bot_check)->toBeNull();
});

test('the route gets the bot check only where the app serves anyone', function (): void {
    $spec = static fn (array $patch = []): DomainSpec => new DomainSpec(...[
        'id' => 'dom_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'hostname' => 'shop.example.com', 'kind' => DomainKind::Custom,
        'botCheck' => new DomainBotCheckData(BotCheckMode::On, ['/webhooks']), ...$patch,
    ]);
    $upstreams = [['workload' => 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', 'port' => 3000]];
    $serving = DomainRoute::serving('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'shop.example.com', ['shop.example.com'], true, true, $upstreams);
    $protected = DomainRoute::serving('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'shop.example.com', ['shop.example.com'], true, true, $upstreams, protection: ['forwardAuth' => ['url' => 'http://dashboard:8000/auth/preview']]);
    $stopped = DomainRoute::stopped('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'shop.example.com', ['shop.example.com'], true, true);
    $maintenance = DomainRoute::maintenance('rt_01J9Z8X7W6V5T4S3R2Q1P0N9P1', 'shop.example.com', ['shop.example.com'], true, true);

    expect(DomainRoute::withRules($serving, $spec(), [], true)?->botCheck)->toBe(['mode' => 'on', 'except' => ['/webhooks']])
        ->and(DomainRoute::withRules($protected, $spec(), [], true)?->botCheck)->toBeNull()
        ->and(DomainRoute::withRules($stopped, $spec(), [], true)?->botCheck)->toBeNull()
        ->and(DomainRoute::withRules($maintenance, $spec(), [], true)?->botCheck)->toBeNull()
        ->and(DomainRoute::withRules($serving, $spec(['redirect' => new DomainRedirectData('https://new.example.com', 301)]), [], true)?->botCheck)->toBeNull()
        ->and(DomainRoute::withRules($serving, $spec(['botCheck' => null]), [], true)?->botCheck)->toBeNull();

    // The protocol mirror keeps it both ways.
    $route = DomainRoute::withRules($serving, $spec(), [], true);
    expect($route)->toBeInstanceOf(RouteSpec::class);
    $wire = json_decode((string) json_encode($route?->toProtocol()), false);
    expect(RouteSpec::fromProtocol($wire)->botCheck)->toBe(['mode' => 'on', 'except' => ['/webhooks']]);
});

test('team keys rotate after 30 days, keep the previous one for 7 days and re-render the edges', function (): void {
    CarbonImmutable::setTestNow('2026-11-01 10:00:00');
    $provision = resolve(ProvisionBotCheckKeys::class);
    $keys = resolve(BotCheckKeys::class);

    // No domain with bot protection: nothing to do.
    expect($provision->handle())->toBe([])
        ->and(BotCheckKey::query()->count())->toBe(0);

    $this->domain->forceFill(['bot_check' => new DomainBotCheckData(BotCheckMode::On)])->save();
    Event::fake([NodeStateInvalidated::class]);

    expect($provision->handle())->toBe([$this->team->id]);
    Event::assertDispatched(NodeStateInvalidated::class, fn (NodeStateInvalidated $event): bool => in_array($this->server->id, $event->serverIds, true));
    $first = $keys->current($this->team->id);
    expect($first)->toBeInstanceOf(BotCheckKey::class)
        ->and($provision->handle())->toBe([]);

    $fingerprint = bctState($this->server)['ingress']['botCheck'] ?? null;
    expect($fingerprint)->not->toBeNull();

    // 29 days: still current.
    CarbonImmutable::setTestNow('2026-11-30 10:00:00');
    expect($provision->handle())->toBe([]);

    // 30 days: retired, a new key, the old one sent as previousKey.
    CarbonImmutable::setTestNow('2026-12-01 10:00:00');
    expect($provision->handle())->toBe([$this->team->id]);
    $second = $keys->current($this->team->id);
    expect($second?->id)->not->toBe($first?->id)
        ->and($keys->previous($this->team->id)?->id)->toBe($first?->id);

    $state = bctState($this->server, deploy: false);
    $opened = bctOpen($state['ingress']['botCheck']['sealed'], $this->keypair);
    expect($opened['values']['keyId'])->toBe((string) $second?->id)
        ->and($opened['values']['previousKeyId'])->toBe((string) $first?->id)
        ->and($opened['values']['previousKey'])->not->toBe($opened['values']['key'])
        ->and(strlen((string) base64_decode($opened['values']['previousKey'], true)))->toBe(32);

    // 7 days after the rotation: the previous key is gone.
    CarbonImmutable::setTestNow('2026-12-08 10:00:01');
    expect($provision->handle())->toBe([$this->team->id])
        ->and(BotCheckKey::query()->whereKey($first?->id)->exists())->toBeFalse();
    $opened = bctOpen(bctState($this->server, deploy: false)['ingress']['botCheck']['sealed'], $this->keypair);
    expect(array_keys($opened['values']))->toBe(['key', 'keyId']);

    // Bot protection off everywhere: the key is retired, then deleted.
    $this->domain->forceFill(['bot_check' => null])->save();
    expect($provision->handle())->toBe([$this->team->id])
        ->and($keys->current($this->team->id))->toBeNull()
        ->and(bctState($this->server, deploy: false)['ingress'] ?? [])->not->toHaveKey('botCheck');

    CarbonImmutable::setTestNow('2026-12-16 10:00:00');
    $provision->handle();
    expect(BotCheckKey::query()->count())->toBe(0);
});

test('every edge of the team gets the same key, sealed to itself', function (): void {
    [$other, $otherKeypair] = Projects::server($this->team, roles: [ServerRole::Edge], ip: '203.0.113.8');
    $other->forceFill(['daemon_features' => $this->server->daemon_features])->save();
    ($this->routing)(['botCheck' => ['mode' => 'on']])->assertSessionHasNoErrors();

    $one = bctOpen(bctState($this->server)['ingress']['botCheck']['sealed'], $this->keypair);
    $two = bctOpen(bctState($other, deploy: false)['ingress']['botCheck']['sealed'], $otherKeypair);

    expect($two['serverId'])->toBe($other->public_id)
        ->and($two['values'])->toBe($one['values']);
});

test('the scheduled command provisions keys', function (): void {
    $this->domain->forceFill(['bot_check' => new DomainBotCheckData(BotCheckMode::Log)])->save();

    $this->artisan('launchroom:bot-check:keys')->expectsOutputToContain('Changed bot check keys for 1 team.')->assertSuccessful();
    $this->artisan('launchroom:bot-check:keys')->expectsOutputToContain('Bot check keys are up to date.')->assertSuccessful();
});
