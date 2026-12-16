<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Enums\ApiAbility;
use App\Exceptions\OAuthError;
use App\Support\Crypto\OpaqueToken;
use App\Support\OAuth\AuthorizationRequest;

/**
 * Checks the query of the authorization page (docs/16 §7.7): code flow with
 * PKCE S256 only. Anything wrong with the app or its redirect URI stays on
 * the page; other errors go back to the app.
 */
final readonly class AuthorizationRequests
{
    private const int MAX_STATE = 2000;

    public function __construct(
        private OAuthClients $clients,
        private OAuthEndpoints $endpoints,
    ) {}

    /**
     * @param  array<array-key, mixed>  $query
     *
     * @throws OAuthError
     */
    public function read(array $query): AuthorizationRequest
    {
        $value = static fn (string $key): ?string => is_string($query[$key] ?? null) && $query[$key] !== '' ? $query[$key] : null;

        $client = $this->clients->get($value('client_id') ?? throw new OAuthError('invalid_request', 'This sign-in link is incomplete. Start again in your AI app.'));
        $redirectUri = $value('redirect_uri') ?? (count($client->redirectUris) === 1 ? $client->redirectUris[0] : '');

        if (! $client->allows($redirectUri)) {
            throw new OAuthError('invalid_request', "This sign-in would send the answer somewhere {$client->name} didn't register, so launchroom stopped it.");
        }

        $state = $value('state');

        if ($state !== null && strlen($state) > self::MAX_STATE) {
            throw new OAuthError('invalid_request', 'This sign-in link is too long. Start again in your AI app.');
        }

        $refuse = static fn (string $code, string $message): OAuthError => new OAuthError($code, $message, 400, $redirectUri, $state);
        $challenge = $value('code_challenge') ?? '';

        return match (true) {
            $value('response_type') !== 'code' => throw $refuse('unsupported_response_type', 'Only response_type=code is supported.'),
            $value('code_challenge_method') !== 'S256' || ! OpaqueToken::isWellFormed($challenge) => throw $refuse('invalid_request', 'PKCE with code_challenge_method=S256 is required.'),
            ! $this->endpoints->isOurs($value('resource')) => throw $refuse('invalid_target', 'resource must be '.$this->endpoints->mcpUrl().'.'),
            default => new AuthorizationRequest($client, $redirectUri, $challenge, $state, $this->abilities($value('scope') ?? '')),
        };
    }

    /**
     * Scopes launchroom doesn't have (`openid`, `offline_access`) are ignored.
     *
     * @return list<ApiAbility>
     */
    private function abilities(string $scope): array
    {
        $asked = explode(' ', $scope);

        return array_values(array_filter(ApiAbility::cases(), static fn (ApiAbility $ability): bool => in_array($ability->value, $asked, true)));
    }
}
