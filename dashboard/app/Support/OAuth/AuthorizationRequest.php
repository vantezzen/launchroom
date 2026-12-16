<?php

declare(strict_types=1);

namespace App\Support\OAuth;

use App\Enums\ApiAbility;

/**
 * A checked authorization request: the app, where the answer goes, its PKCE
 * challenge and what it would like to do (docs/16 §7.7).
 */
final readonly class AuthorizationRequest
{
    /**
     * @param  list<ApiAbility>  $requested
     */
    public function __construct(
        public OAuthClient $client,
        public string $redirectUri,
        public string $codeChallenge,
        public ?string $state,
        public array $requested,
    ) {}
}
