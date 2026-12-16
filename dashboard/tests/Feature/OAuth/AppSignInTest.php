<?php

declare(strict_types=1);

use App\Contracts\DnsResolver;
use App\Enums\TeamRole;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Team;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;
use Tests\Support\DeploymentUi;
use Tests\Support\OAuth;
use Tests\Support\Projects;

/*
 * Signing an AI app in to the MCP server (docs/16 §7.7, docs/09 R62).
 */

beforeEach(function (): void {
    Projects::useTestKek();
    $this->world = DeploymentUi::make(false);
    $this->owner = $this->world->member(TeamRole::Owner);
    $this->approval = ['team' => $this->world->team->public_id, 'abilities' => ['read', 'deploy'], 'expiresInDays' => 30];
});

test('a 401 leads an app to the sign-in, all on the dashboard\'s own origin', function (): void {
    $origin = config()->string('app.url');
    $challenge = (string) Api::get('me', null)->assertUnauthorized()->headers->get('WWW-Authenticate');

    expect($challenge)->toContain('resource_metadata="'.$origin.'/.well-known/oauth-protected-resource/mcp"')
        ->toContain('scope="read deploy fix env:read env:write run"')
        ->not->toContain('invalid_token')
        ->and((string) Api::get('me', 'lr_pat_wrong')->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"');

    foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
        $this->get($path)->assertOk()
            ->assertJsonPath('resource', $origin.'/mcp')
            ->assertJsonPath('authorization_servers', [$origin]);
    }

    $this->get('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('issuer', $origin)
        ->assertJsonPath('authorization_endpoint', $origin.'/oauth/authorize')
        ->assertJsonPath('token_endpoint', $origin.'/oauth/token')
        ->assertJsonPath('registration_endpoint', $origin.'/oauth/register')
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('token_endpoint_auth_methods_supported', ['none'])
        ->assertJsonPath('client_id_metadata_document_supported', true);
});

test('an app registers, a member approves it, and it gets a normal token once', function (): void {
    $client = OAuth::register();

    $this->actingAs($this->owner)->get(OAuth::url($client))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('oauth/authorize')
            ->where('problem', null)
            ->where('app.name', 'Claude Code')
            ->where('app.publishedBy', null)
            ->where('app.returnsToThisComputer', true)
            // Run was asked for: mentioned, never preselected.
            ->where('app.requestedAbilities', ['run'])
            ->where('app.suggestedAbilities', ['read', 'deploy', 'env:read', 'env:write', 'fix']));

    $response = $this->actingAs($this->owner)->post(OAuth::url($client), $this->approval)->assertRedirect();
    $answer = OAuth::answer($response);

    expect((string) $response->headers->get('Location'))->toStartWith(OAuth::REDIRECT.'?')
        ->and($answer['state'])->toBe('st4te')
        ->and($answer['iss'])->toBe(config()->string('app.url'))
        ->and(ApiToken::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'api_token.app_sign_in_approved')->count())->toBe(1);

    $token = OAuth::exchange($client, $answer['code'])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('scope', 'read deploy')
        ->json();

    expect($token['expires_in'])->toBeGreaterThan(30 * 86_400 - 60)->toBeLessThanOrEqual(30 * 86_400);

    $row = ApiToken::query()->sole();
    expect($row->client->value)->toBe('mcp')
        ->and($row->name)->toBe('Claude Code')
        ->and($row->team_id)->toBe($this->world->team->id);

    Api::get('me', $token['access_token'])->assertOk()->assertJsonPath('data.token.client', 'mcp');

    // The code is spent; using it again also takes the token back.
    OAuth::exchange($client, $answer['code'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    expect(ApiToken::query()->count())->toBe(0);
});

test('an app signs out, with its own kind of token only', function (): void {
    $client = OAuth::register();
    $code = OAuth::answer($this->actingAs($this->owner)->post(OAuth::url($client), $this->approval))['code'];
    $token = OAuth::exchange($client, $code)->json('access_token');
    $other = Api::token($this->owner, $this->world->team);

    $this->post('/oauth/revoke', ['token' => $token])->assertOk();
    $this->post('/oauth/revoke', ['token' => $other])->assertOk();
    $this->post('/oauth/revoke', ['token' => 'unknown'])->assertOk();

    Api::get('me', $token)->assertUnauthorized();
    Api::get('me', $other)->assertOk();
});

test('a code works only for the app, address and verifier it was issued to', function (array $overrides, string $error): void {
    $client = OAuth::register();
    $code = OAuth::answer($this->actingAs($this->owner)->post(OAuth::url($client), $this->approval))['code'];

    OAuth::exchange($client, $code, $overrides)->assertStatus(400)->assertJsonPath('error', $error);
    expect(ApiToken::query()->count())->toBe(0);
})->with([
    'another verifier' => [['code_verifier' => str_repeat('a', 43)], 'invalid_grant'],
    'no verifier' => [['code_verifier' => null], 'invalid_request'],
    'another app' => [['client_id' => 'someone-else'], 'invalid_grant'],
    'another redirect' => [['redirect_uri' => 'http://localhost:1/callback'], 'invalid_grant'],
    'another resource' => [['resource' => 'https://other.example/mcp'], 'invalid_target'],
    'a refresh' => [['grant_type' => 'refresh_token'], 'unsupported_grant_type'],
    'a made-up code' => [['code' => 'nope'], 'invalid_grant'],
]);

test('a code is gone after a minute', function (): void {
    $client = OAuth::register();
    $code = OAuth::answer($this->actingAs($this->owner)->post(OAuth::url($client), $this->approval))['code'];

    $this->travel(61)->seconds();
    OAuth::exchange($client, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('someone who left the team in between gets no token', function (): void {
    $client = OAuth::register();
    $member = $this->world->member(TeamRole::Developer);
    $code = OAuth::answer($this->actingAs($member)->post(OAuth::url($client), $this->approval))['code'];
    $member->teams()->detach($this->world->team->id);

    OAuth::exchange($client, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    expect(ApiToken::query()->count())->toBe(0);
});

test('an unknown app or redirect is explained on the page, never followed', function (Closure $url): void {
    $this->actingAs($this->owner)->get($url())
        ->assertStatus(400)
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->component('oauth/authorize')->where('app', null)->whereType('problem', 'string'));
    $this->actingAs($this->owner)->post($url(), $this->approval)->assertStatus(400)->assertHeaderMissing('Location');
})->with([
    'unknown app' => [fn (): string => OAuth::url('made-up')],
    'a tampered registration' => [fn (): string => OAuth::url('x'.OAuth::register())],
    'an unsigned registration' => [fn (): string => OAuth::url(explode('.', OAuth::register())[0])],
    'another address' => [fn (): string => OAuth::url(OAuth::register(), ['redirect_uri' => 'https://evil.example/callback'])],
    'another path' => [fn (): string => OAuth::url(OAuth::register(), ['redirect_uri' => 'http://localhost:53682/other'])],
    'another local name' => [fn (): string => OAuth::url(OAuth::register(), ['redirect_uri' => 'http://localhost.evil.example/callback'])],
    'a port on a real host' => [fn (): string => OAuth::url(OAuth::register(['https://claude.ai/callback']), ['redirect_uri' => 'https://claude.ai:8443/callback'])],
]);

test('other mistakes go back to the app', function (array $overrides, string $error): void {
    $client = OAuth::register();
    $answer = OAuth::answer($this->actingAs($this->owner)->get(OAuth::url($client, $overrides))->assertRedirect());

    expect($answer)->toMatchArray(['error' => $error, 'state' => 'st4te', 'iss' => config()->string('app.url')]);
})->with([
    'no PKCE' => [['code_challenge' => null, 'code_challenge_method' => null], 'invalid_request'],
    'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'],
    'implicit flow' => [['response_type' => 'token'], 'unsupported_response_type'],
    'another server\'s resource' => [['resource' => 'https://other.example/mcp'], 'invalid_target'],
]);

test('denying sends access_denied back and grants nothing', function (): void {
    $client = OAuth::register();
    $url = str_replace('/oauth/authorize?', '/oauth/authorize/deny?', OAuth::url($client));
    $answer = OAuth::answer($this->actingAs($this->owner)->post($url)->assertRedirect());

    expect($answer['error'])->toBe('access_denied')
        ->and($answer)->not->toHaveKey('code')
        ->and(AuditEvent::query()->where('action', 'api_token.app_sign_in_denied')->count())->toBe(1);
});

test('only for a team of one\'s own, with what the role allows', function (): void {
    $client = OAuth::register();
    $other = Team::factory()->create();
    $viewer = $this->world->member(TeamRole::Viewer);

    $this->actingAs($this->owner)->from(OAuth::url($client))
        ->post(OAuth::url($client), [...$this->approval, 'team' => $other->public_id])
        ->assertRedirect(OAuth::url($client))->assertSessionHasErrors('team');
    $this->actingAs($viewer)->from(OAuth::url($client))
        ->post(OAuth::url($client), $this->approval)
        ->assertRedirect(OAuth::url($client))->assertSessionHasErrors('abilities');
});

test('guests sign in first and come back to the same request', function (): void {
    $url = OAuth::url(OAuth::register());
    $this->get($url)->assertRedirect('/login');
    expect(session('url.intended'))->toContain('/oauth/authorize?')->toContain('code_challenge=');
});

test('an app can register only addresses launchroom would send a person to', function (string $uri, bool $ok): void {
    $response = $this->postJson('/oauth/register', ['client_name' => 'X', 'redirect_uris' => [$uri]]);

    $ok ? $response->assertCreated() : $response->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
})->with([
    ['https://claude.ai/api/mcp/auth_callback', true],
    ['http://127.0.0.1:33418/', true],
    ['http://[::1]:9/cb', true],
    ['cursor://anysphere.cursor-mcp/oauth/callback', true],
    ['http://example.com/callback', false],
    ['http://127.0.0.1.nip.io/callback', false],
    ['javascript:alert(1)', false],
    ['JavaScript://x/%0aalert(1)', false],
    ['data:text/html,x', false],
    ['https://user@claude.ai/callback', false],
    ['https://claude.ai/callback#x', false],
    ["https://claude.ai/call\nback", false],
    ['/relative', false],
]);

test('the name an app gives itself is one line of plain text', function (): void {
    $client = OAuth::register(name: "Good\u{202E} App\n\n".str_repeat('x', 200));

    $this->actingAs($this->owner)->get(OAuth::url($client))
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('app.name', static fn (string $name): bool => str_starts_with($name, 'Good App xxx') && mb_strlen($name) === 80));
});

test('a broken registration is an OAuth error, not a page', function (): void {
    $this->postJson('/oauth/register', [])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
});

/**
 * `claude.ai` resolves and serves $document at $url.
 *
 * @param  array<string, mixed>  $document
 */
function publishApp(string $url, array $document): void
{
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $hostname): array
        {
            return $hostname === 'claude.ai' ? ['160.79.104.10'] : [];
        }
    });
    Http::fake([$url => Http::response($document), '*' => Http::response('', 500)]);
}

/** Requests for app documents (Inertia's server rendering also uses Http). */
function documentsFetched(): int
{
    return Http::recorded(static fn (Request $request): bool => str_starts_with($request->url(), 'https://'))->count();
}

test('an app with a published document needs no registration', function (): void {
    $id = 'https://claude.ai/oauth/claude-code-client-metadata';
    publishApp($id, ['client_id' => $id, 'client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost/callback']]);

    $this->actingAs($this->owner)->get(OAuth::url($id))->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('app.publishedBy', 'claude.ai')->where('app.name', 'Claude Code'));
    $code = OAuth::answer($this->actingAs($this->owner)->post(OAuth::url($id), $this->approval))['code'];
    OAuth::exchange($id, $code)->assertOk();
    expect(documentsFetched())->toBe(1);
});

test('a document that names another app, or none, is refused', function (array $document): void {
    $id = 'https://claude.ai/oauth/client';
    publishApp($id, $document);

    $this->actingAs($this->owner)->get(OAuth::url($id))->assertStatus(400);
    expect(documentsFetched())->toBe(1);
})->with([
    'another client id' => [['client_id' => 'https://evil.example/x', 'client_name' => 'X', 'redirect_uris' => ['http://localhost/callback']]],
    'no redirects' => [['client_id' => 'https://claude.ai/oauth/client', 'client_name' => 'X']],
    'no name' => [['client_id' => 'https://claude.ai/oauth/client', 'redirect_uris' => ['http://localhost/callback']]],
]);

test('a document on a private address is never fetched', function (): void {
    Http::fake();
    foreach (['https://127.0.0.1/app', 'https://10.0.0.5/app', 'https://claude.ai/'] as $id) {
        $this->actingAs($this->owner)->get(OAuth::url($id))->assertStatus(400);
    }
    expect(documentsFetched())->toBe(0);
});
