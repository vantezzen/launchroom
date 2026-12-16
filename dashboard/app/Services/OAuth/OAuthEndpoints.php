<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Enums\ApiAbility;
use App\Services\Instance\DashboardOrigin;

/**
 * The URLs and metadata documents of the MCP server and its OAuth server
 * (docs/16 §7.7), always on the canonical dashboard origin: AI apps compare
 * them character by character.
 */
final readonly class OAuthEndpoints
{
    public function __construct(
        private DashboardOrigin $origin,
    ) {}

    public function issuer(): string
    {
        return $this->origin->canonical();
    }

    public function mcpUrl(): string
    {
        return $this->issuer().'/mcp';
    }

    /**
     * RFC 8707: the token is for this launchroom's MCP server. Apps that
     * don't name a resource get the same token.
     */
    public function isOurs(?string $resource): bool
    {
        return $resource === null || in_array(rtrim($resource, '/'), [$this->issuer(), $this->mcpUrl()], true);
    }

    /**
     * The WWW-Authenticate header of a 401 (RFC 9728 §5.1): where an AI app
     * finds out how to sign in.
     */
    public function challenge(bool $invalidToken): string
    {
        return 'Bearer '.($invalidToken ? 'error="invalid_token", ' : '')
            .'resource_metadata="'.$this->issuer().'/.well-known/oauth-protected-resource/mcp", scope="'.$this->scope().'"';
    }

    /**
     * RFC 9728.
     *
     * @return array<string, mixed>
     */
    public function protectedResource(): array
    {
        return [
            'resource' => $this->mcpUrl(),
            'resource_name' => 'launchroom',
            'authorization_servers' => [$this->issuer()],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => $this->scopes(),
        ];
    }

    /**
     * RFC 8414.
     *
     * @return array<string, mixed>
     */
    public function authorizationServer(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->issuer().route('oauth.authorize', absolute: false),
            'token_endpoint' => $this->issuer().route('oauth.token', absolute: false),
            'registration_endpoint' => $this->issuer().route('oauth.register', absolute: false),
            'revocation_endpoint' => $this->issuer().route('oauth.revoke', absolute: false),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => $this->scopes(),
        ];
    }

    private function scope(): string
    {
        return implode(' ', $this->scopes());
    }

    /**
     * @return list<string>
     */
    private function scopes(): array
    {
        return array_map(static fn (ApiAbility $ability): string => $ability->value, ApiAbility::forAiAgents());
    }
}
