<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Actions\OAuth\ExchangeAuthorizationCode;
use App\Actions\OAuth\RevokeAppToken;
use App\Data\OAuth\ExchangeCodeInput;
use App\Data\OAuth\RevokeTokenInput;
use App\Enums\ApiAbility;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The token and revocation endpoints (docs/16 §7.7). Public by necessity:
 * the code with its PKCE verifier, or the token itself, is the credential.
 */
final class OAuthTokenController extends Controller
{
    public function store(ExchangeCodeInput $input, ExchangeAuthorizationCode $exchange): JsonResponse
    {
        $new = $exchange->handle($input);

        return $this->noStore(new JsonResponse([
            'access_token' => $new->plainText,
            'token_type' => 'Bearer',
            'expires_in' => (int) now()->diffInSeconds($new->token->expires_at),
            'scope' => implode(' ', array_map(static fn (ApiAbility $ability): string => $ability->value, $new->token->effectiveAbilities())),
        ]));
    }

    public function revoke(Request $request, RevokeTokenInput $input, RevokeAppToken $revoke): JsonResponse
    {
        $revoke->handle($input, $request->ip(), $request->userAgent());

        return $this->noStore(new JsonResponse((object) []));
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        return $response->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
