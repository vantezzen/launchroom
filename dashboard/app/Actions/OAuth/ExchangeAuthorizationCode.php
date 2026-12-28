<?php

declare(strict_types=1);

namespace App\Actions\OAuth;

use App\Actions\Api\CreateApiToken;
use App\Actions\Api\RevokeApiToken;
use App\Data\Audit\AuditActor;
use App\Data\OAuth\ExchangeCodeInput;
use App\Enums\ApiTokenClient;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\OAuthError;
use App\Models\ApiToken;
use App\Models\Team;
use App\Models\User;
use App\Services\OAuth\AuthorizationCodes;
use App\Services\OAuth\OAuthEndpoints;
use App\Support\Api\NewApiToken;
use App\Support\OAuth\AuthorizationGrant;

/**
 * An AI app turns its code into a token (docs/16 §7.7): a normal personal
 * token (client `mcp`) with what the person approved and their role still
 * allows. The code works once, for the app and redirect URI it was issued
 * to, with the PKCE verifier only that app has. Used twice, it was stolen
 * by one side: the first exchange's token goes too (RFC 6749 §4.1.2).
 */
final readonly class ExchangeAuthorizationCode
{
    public function __construct(
        private AuthorizationCodes $codes,
        private OAuthEndpoints $endpoints,
        private CreateApiToken $createToken,
        private RevokeApiToken $revokeToken,
    ) {}

    public function handle(ExchangeCodeInput $input): NewApiToken
    {
        if ($input->grantType !== 'authorization_code') {
            throw new OAuthError('unsupported_grant_type', 'Only grant_type=authorization_code is supported. Sign in again when the token expires.');
        }

        if (! $this->endpoints->isOurs($input->resource)) {
            throw new OAuthError('invalid_target', 'resource must be '.$this->endpoints->mcpUrl().'.');
        }

        $grant = $this->codes->redeem($input->code);

        if (! $grant instanceof AuthorizationGrant) {
            $this->revokeEarlierToken($input->code);

            throw new OAuthError('invalid_grant', 'This code is unknown, expired or already used. Sign in again.');
        }

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $input->codeVerifier, true)), '+/', '-_'), '=');

        if (! hash_equals($grant->codeChallenge, $challenge)
            || $grant->clientId !== $input->clientId
            || ($input->redirectUri !== null && $grant->redirectUri !== $input->redirectUri)) {
            throw new OAuthError('invalid_grant', 'This code was issued to another app or sign-in.');
        }

        $user = User::query()->whereKey($grant->userId)->first();
        $team = Team::query()->whereKey($grant->teamId)->first();

        if (! $user instanceof User || ! $team instanceof Team) {
            throw new OAuthError('invalid_grant', 'The account or team no longer exists.');
        }

        // A credential change since the approval signed that session out (docs/09 R10).
        if ($user->session_epoch !== $grant->sessionEpoch) {
            throw new OAuthError('invalid_grant', 'The account\'s sign-in changed since this was approved. Sign in again.');
        }

        try {
            $new = $this->createToken->handle($user, $team, $grant->clientName, $grant->abilities, $grant->expiresInDays, ApiTokenClient::Mcp, AuditActor::user($user, $grant->ip, $grant->userAgent), $grant->fullAccess);
        } catch (DomainRuleViolation $e) {
            throw new OAuthError('invalid_grant', $e->getMessage());
        }

        $this->codes->rememberToken($input->code, $new->token->id);

        return $new;
    }

    private function revokeEarlierToken(#[\SensitiveParameter] string $code): void
    {
        $id = $this->codes->tokenId($code);
        $token = $id === null ? null : ApiToken::query()->whereKey($id)->where('client', ApiTokenClient::Mcp)->first();

        if ($token instanceof ApiToken) {
            $this->revokeToken->handle($token, AuditActor::system());
        }
    }
}
