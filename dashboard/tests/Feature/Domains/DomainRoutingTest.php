<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Servers\RenderNodeState;
use App\Data\Audit\AuditActor;
use App\Data\Domains\DnsCheckData;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsProvider;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\Previews\PreviewSettings;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDns;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Typed routing per domain (D126-D128, docs/05 §5): redirect domains, the
| apex + www choice, a second port, response headers, the IP allow-list,
| path rules, environment protection and webhook exceptions. Every value is
| checked by grammar here and again by launchroomd (rule 5); the rendered
| NodeState validates against the protocol schema.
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
    $this->api = Projects::image($this->project, 'api', port: 8080);
    $this->instance = ServiceInstance::query()->where('service_id', $this->web->id)->sole();
    $this->route = fn (string $name, ?Domain $domain = null): string => route($name, array_filter([$this->project, $this->production, $this->web, $domain]));
    $this->add = fn (array $payload) => $this->actingAs($this->developer)->post(($this->route)('projects.domains.store'), $payload);
    $this->routing = fn (Domain $domain, array $payload) => $this->actingAs($this->developer)->put(($this->route)('projects.domains.routing', $domain), $payload);
});

function drtDomain(string $hostname): Domain
{
    return Domain::query()->where('hostname', $hostname)->sole();
}

/**
 * Deploys production, reports it healthy and returns the domain routes by first host.
 *
 * @return array<string, array<string, mixed>>
 */
function drtRoutes(Server $server, bool $deploy = true): array
{
    if ($deploy) {
        resolve(DeployEnvironment::class)->handle(test()->production, null, AuditActor::system());

        // Both services roll out (build-less images: a few report rounds).
        foreach (range(1, 4) as $round) {
            Projects::report($server);
        }
    }

    $document = resolve(RenderNodeState::class)->handle($server)->version->document;
    expect(ProtocolSchemas::errors('node-state', $document))->toBe([]);

    return collect(Projects::domainRoutes($server))->keyBy(static fn (array $route): string => $route['hosts'][0])->all();
}

test('adding example.com with www adds the www twin as a redirect to it', function (): void {
    ($this->add)(['hostname' => 'example.com', 'withWww' => true])->assertRedirect()->assertSessionHasNoErrors();

    expect(drtDomain('www.example.com')->redirect_to)->toBe('example.com')
        ->and(drtDomain('example.com')->redirect_to)->toBeNull();

    $route = drtRoutes($this->server)['example.com'];
    expect($route['hosts'])->toBe(['example.com', 'www.example.com'])
        ->and($route['redirectWwwTo'])->toBe('example.com');
});

test('a redirect domain answers with its redirect and has no upstreams', function (): void {
    ($this->add)(['hostname' => 'old.example.com', 'redirect' => ['url' => 'https://new.example.com/', 'status' => 308, 'keepPath' => true]])
        ->assertSessionHasNoErrors();

    $domain = drtDomain('old.example.com');
    expect($domain->redirects())->toBeTrue()
        ->and($domain->redirect?->toArray())->toBe(['url' => 'https://new.example.com', 'status' => 308, 'keepPath' => true]);

    $route = drtRoutes($this->server)['old.example.com'];
    expect($route['redirect'])->toBe(['url' => 'https://new.example.com', 'status' => 308, 'keepPath' => true])
        ->and($route['upstreams'])->toBe([])
        ->and($route)->not->toHaveKey('protection');
});

test('redirect targets are checked: grammar, placeholders and loops', function (string $url, string $error): void {
    ($this->add)(['hostname' => 'old.example.com', 'redirect' => ['url' => $url, 'status' => 301, 'keepPath' => true]])
        ->assertSessionHasErrors(['redirect.url' => $error]);

    expect(Domain::query()->where('hostname', 'old.example.com')->exists())->toBeFalse();
})->with([
    ['https://example.com/{env.APP_KEY}', 'Enter a full address such as https://example.com/new, without { or }.'],
    ['javascript:alert(1)', 'Enter a full address such as https://example.com/new, without { or }.'],
    ['https://old.example.com/x', 'It points back at this domain, so visitors would loop. Use another domain.'],
    ['https://www.old.example.com', 'It points back at this domain, so visitors would loop. Use another domain.'],
]);

test('a second port must be one the service declares or exposes, and serves local replicas only', function (): void {
    ($this->add)(['hostname' => 'console.example.com']);
    $domain = drtDomain('console.example.com');

    ($this->routing)($domain, ['targetPort' => 9001])->assertSessionHasErrors(['targetPort' => 'Port 9001 isn’t one this service declares or its image exposes.']);

    $this->instance->forceFill(['plan' => ['status' => 'ready', 'summary' => ['builder' => 'dockerfile', 'builderReason' => 'explicit', 'image' => ['exposedPorts' => [3000, 9001]]]]])->save();
    ($this->routing)($domain, ['targetPort' => 9001])->assertSessionHasNoErrors();

    expect($domain->refresh()->target_port)->toBe(9001);

    $routes = drtRoutes($this->server);
    expect(collect($routes['console.example.com']['upstreams'])->pluck('port')->unique()->all())->toBe([9001])
        // The generated domain stays on the main port.
        ->and(collect(collect($routes)->first(fn (array $route): bool => str_starts_with($route['hosts'][0], 'web-'))['upstreams'])->pluck('port')->unique()->all())->toBe([3000]);
});

test('response headers: deny-list, placeholders, duplicates; launchroom\'s own win', function (): void {
    ($this->add)(['hostname' => 'shop.example.com']);
    $domain = drtDomain('shop.example.com');

    ($this->routing)($domain, ['headers' => [['name' => 'Set-Cookie', 'value' => 'x=1']]])
        ->assertSessionHasErrors(['headers.0.name' => 'Set-Cookie is set by launchroom or the app, not here.']);
    ($this->routing)($domain, ['headers' => [['name' => 'X-Launchroom-Ray', 'value' => 'x']]])->assertSessionHasErrors('headers.0.name');
    ($this->routing)($domain, ['headers' => [['name' => 'X-Env', 'value' => '{env.APP_KEY}']]])->assertSessionHasErrors('headers.0.value');
    ($this->routing)($domain, ['headers' => [['name' => 'X-A', 'value' => '1'], ['name' => 'x-a', 'value' => '2']]])->assertSessionHasErrors(['headers.1.name' => 'x-a is in the list twice.']);
    ($this->routing)($domain, ['headers' => array_map(static fn (int $i): array => ['name' => "X-H{$i}", 'value' => 'v'], range(1, 33))])->assertSessionHasErrors('headers');

    ($this->routing)($domain, ['headers' => [
        ['name' => 'Access-Control-Allow-Origin', 'value' => 'https://app.example.com'],
        ['name' => 'X-Powered-By', 'value' => ''],
    ]])->assertSessionHasNoErrors();

    $route = drtRoutes($this->server)['shop.example.com'];
    expect($route['headers'])->toBe(['Access-Control-Allow-Origin' => 'https://app.example.com', 'X-Powered-By' => '']);

    $audit = AuditEvent::query()->where('action', AuditAction::DomainRoutingChanged->value)->latest('id')->firstOrFail();
    // Names only: values may carry tokens.
    expect($audit->meta['headers'])->toBe(['Access-Control-Allow-Origin', 'X-Powered-By'])
        ->and(json_encode($audit->meta))->not->toContain('app.example.com');
});

test('the IP allow-list is canonical and renders on the route', function (): void {
    ($this->add)(['hostname' => 'admin.example.com']);
    $domain = drtDomain('admin.example.com');

    ($this->routing)($domain, ['allowFrom' => ['0.0.0.0/0']])->assertSessionHasErrors('allowFrom.0');
    ($this->routing)($domain, ['allowFrom' => ['169.254.169.254']])->assertSessionHasErrors('allowFrom.0');
    ($this->routing)($domain, ['allowFrom' => ['203.0.113.9', '203.0.113.9/32', '2001:db8::/48']])->assertSessionHasNoErrors();

    expect($domain->refresh()->allow_from)->toBe(['203.0.113.9/32', '2001:db8::/48'])
        ->and(drtRoutes($this->server)['admin.example.com']['allowFrom'])->toBe(['203.0.113.9/32', '2001:db8::/48']);
});

test('path rules go to other web services of the environment, longest prefix first', function (): void {
    ($this->add)(['hostname' => 'shop.example.com']);
    $domain = drtDomain('shop.example.com');

    ($this->routing)($domain, ['paths' => [['prefix' => '/../admin', 'service' => $this->api->public_id]]])->assertSessionHasErrors('paths.0.prefix');
    ($this->routing)($domain, ['paths' => [['prefix' => '/api', 'service' => $this->web->public_id]]])->assertSessionHasErrors(['paths.0.service' => 'Choose another web service of this environment.']);
    ($this->routing)($domain, ['paths' => [['prefix' => '/api', 'service' => 'svc_01JZZZZZZZZZZZZZZZZZZZZZZZ']]])->assertSessionHasErrors('paths.0.service');
    ($this->routing)($domain, ['paths' => [['prefix' => '/api', 'service' => $this->api->public_id], ['prefix' => '/API/', 'service' => $this->api->public_id]]])->assertSessionHasErrors('paths.1.prefix');

    ($this->routing)($domain, ['paths' => [
        ['prefix' => '/api', 'service' => $this->api->public_id, 'strip' => true],
        ['prefix' => '/api/v2/', 'service' => $this->api->public_id],
    ]])->assertSessionHasNoErrors();

    $route = drtRoutes($this->server)['shop.example.com'];
    $api = ServiceInstance::query()->where('service_id', $this->api->id)->sole();

    expect(array_column($route['paths'], 'prefix'))->toBe(['/api/v2', '/api'])
        ->and($route['paths'][1]['strip'])->toBeTrue()
        ->and($route['paths'][0])->not->toHaveKey('strip')
        ->and($route['paths'][1]['service'])->toBe($api->public_id)
        ->and(collect($route['paths'][1]['upstreams'])->pluck('port')->unique()->all())->toBe([8080])
        ->and(collect($route['upstreams'])->pluck('port')->unique()->all())->toBe([3000]);

    // A removed target loses its rule; the rest of the domain keeps serving.
    $api->forceFill(['removed_at' => now()])->save();
    $revision = $this->production->refresh()->lastAppliedRevision;
    $spec = $revision->spec;
    unset($spec->services[$this->api->public_id]);
    // Revisions are immutable in the app; the test rewrites the stored one.
    DB::table('environment_revisions')->where('id', $revision->id)->update(['spec' => json_encode($spec->toArray(), JSON_THROW_ON_ERROR)]);
    expect(drtRoutes($this->server, deploy: false)['shop.example.com'])->not->toHaveKey('paths');
});

test('edges without routeRules fail closed: no route for redirects or allow-lists, no path rules', function (): void {
    ($this->add)(['hostname' => 'old.example.com', 'redirect' => ['url' => 'https://new.example.com', 'status' => 301, 'keepPath' => false]]);
    ($this->add)(['hostname' => 'admin.example.com']);
    ($this->add)(['hostname' => 'shop.example.com']);
    ($this->routing)(drtDomain('admin.example.com'), ['allowFrom' => ['203.0.113.9']]);
    ($this->routing)(drtDomain('shop.example.com'), ['paths' => [['prefix' => '/api', 'service' => $this->api->public_id]]]);

    $this->server->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features ?? [], [DaemonFeature::RouteRules->value]))])->save();
    $routes = drtRoutes($this->server);

    expect($routes)->not->toHaveKey('old.example.com')
        ->and($routes)->not->toHaveKey('admin.example.com')
        ->and($routes['shop.example.com'])->not->toHaveKey('paths');
});

test('environment protection: only team members, with webhook exceptions', function (): void {
    config(['launchroom.previews.auth_url' => 'http://dashboard:8000/auth/preview']);
    ($this->add)(['hostname' => 'staging.example.com']);
    $url = route('projects.environments.protection', [$this->project, $this->production]);

    $this->actingAs($this->viewer)->patch($url, ['enabled' => true, 'exceptions' => []])->assertForbidden();
    $this->actingAs($this->developer)->patch($url, ['enabled' => true, 'exceptions' => ['/api/../admin']])->assertSessionHasErrors('exceptions.0');
    $this->actingAs($this->developer)->patch($url, ['enabled' => true, 'exceptions' => ['/api/webhooks/', '/API/webhooks']])->assertSessionHasNoErrors();

    expect($this->production->refresh()->protection?->toArray())->toBe(['enabled' => true, 'exceptions' => ['/api/webhooks']]);

    $route = drtRoutes($this->server)['staging.example.com'];
    expect($route['protection'])->toBe(['forwardAuth' => ['url' => 'http://dashboard:8000/auth/preview', 'stripHeaders' => ['X-Launchroom-Bypass']], 'except' => ['/api/webhooks']])
        // Indexing follows the environment kind as before.
        ->and($route)->not->toHaveKey('headers');

    // The forward-auth check asks visitors of the protected environment to sign in.
    $this->withHeaders(['X-Forwarded-Host' => 'staging.example.com', 'X-Forwarded-Uri' => '/', 'X-Forwarded-Method' => 'GET'])
        ->get('/auth/preview')
        ->assertRedirect();
    $this->withHeaders(['X-Forwarded-Host' => 'staging.example.com', 'X-Forwarded-Uri' => '/', 'X-Forwarded-Method' => 'POST', 'Accept' => 'text/plain'])
        ->get('/auth/preview')
        ->assertStatus(401)
        ->assertSee('sign in to view this site');

    $this->actingAs($this->developer)->patch($url, ['enabled' => false, 'exceptions' => []])->assertSessionHasNoErrors();
    expect(drtRoutes($this->server, deploy: false)['staging.example.com'])->not->toHaveKey('protection');
});

test('preview protection takes webhook exceptions too', function (): void {
    $this->actingAs($this->developer)->get(route('projects.settings', [$this->project, 'previews']))->assertOk();
    $settings = PreviewSettings::forProject($this->project);
    $payload = [
        'enabled' => true, 'baseEnvironmentId' => null, 'targetBranches' => null, 'requiredLabel' => null,
        'maxConcurrent' => 5, 'expiryDays' => 7, 'forkPolicy' => $settings->fork_policy->value, 'protection' => true,
        'allowProductionClone' => false, 'protectionExceptions' => ['/webhooks/stripe/', '/{x}'],
    ];
    $update = fn (array $payload) => $this->actingAs(memberOf($this->team, TeamRole::Admin))->put(route('projects.previews.settings', $this->project), $payload);

    $update($payload)->assertSessionHasErrors('protectionExceptions.1');
    $update([...$payload, 'protectionExceptions' => ['/webhooks/stripe/']])->assertSessionHasNoErrors();

    expect($settings->refresh()->protection_exceptions)->toBe(['/webhooks/stripe']);
});

test('the DNS check finds the zone and its provider once and keeps them', function (): void {
    FakeDns::setZone('example.co.uk', ['lara.ns.cloudflare.com', 'rob.ns.cloudflare.com']);
    ($this->add)(['hostname' => 'shop.example.co.uk']);

    $check = drtDomain('shop.example.co.uk')->verification;
    expect($check)->toBeInstanceOf(DnsCheckData::class)
        ->and($check?->zone)->toBe('example.co.uk')
        ->and($check?->provider)->toBe(DnsProvider::Cloudflare)
        ->and($check?->nextCheckAt)->not->toBeNull();

    $this->actingAs($this->developer)->get(route('projects.services.show', [$this->project, $this->production, $this->web, 'settings']))
        ->assertInertia(fn ($page) => $page
            ->where('panel.settings.domains.0.zone', 'example.co.uk')
            ->where('panel.settings.domains.0.dnsProvider', 'cloudflare')
            ->where('panel.settings.domains.0.apex', false)
            ->where('panel.settings.domains.0.canRoute', true)
            ->where('panel.settings.routing.services.0.name', 'api'));
});

test('viewers can\'t change routing; www twins have none of their own', function (): void {
    ($this->add)(['hostname' => 'example.com', 'withWww' => true]);

    $this->actingAs($this->viewer)->put(($this->route)('projects.domains.routing', drtDomain('example.com')), ['headers' => []])->assertForbidden();
    ($this->routing)(drtDomain('www.example.com'), ['headers' => []])->assertSessionHasErrors('general');
    expect(drtDomain('www.example.com')->kind)->toBe(DomainKind::Custom);
});
