<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * An AI app signing in to the MCP server (docs/16 §7.7).
 */
final class OAuth
{
    public const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    public const string REDIRECT = 'http://localhost:53682/callback';

    /**
     * @param  list<string>  $redirectUris
     */
    public static function register(array $redirectUris = ['http://localhost/callback'], string $name = 'Claude Code'): string
    {
        return (string) test()->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => $redirectUris])
            ->assertCreated()
            ->json('client_id');
    }

    /**
     * The consent page's URL.
     *
     * @param  array<string, string|null>  $overrides
     */
    public static function url(string $clientId, array $overrides = []): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'st4te',
            'resource' => config()->string('app.url').'/mcp',
            'scope' => 'read deploy fix env:read env:write run',
            ...$overrides,
        ], static fn (?string $value): bool => $value !== null));
    }

    /**
     * The query the browser brings back to the app.
     *
     * @return array<string, string>
     */
    public static function answer(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param  array<string, string|null>  $overrides
     */
    public static function exchange(string $clientId, string $code, array $overrides = []): TestResponse
    {
        return test()->post('/oauth/token', array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => self::VERIFIER,
            'resource' => config()->string('app.url').'/mcp',
            ...$overrides,
        ], static fn (?string $value): bool => $value !== null));
    }
}
