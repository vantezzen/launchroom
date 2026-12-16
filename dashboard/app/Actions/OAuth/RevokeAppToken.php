<?php

declare(strict_types=1);

namespace App\Actions\OAuth;

use App\Actions\Api\RevokeApiToken;
use App\Data\Audit\AuditActor;
use App\Data\OAuth\RevokeTokenInput;
use App\Enums\ApiTokenClient;
use App\Models\ApiToken;

/**
 * An AI app signs out (RFC 7009): holding the token is the proof. Only
 * tokens such a sign-in created; anything else is ignored without a word.
 */
final readonly class RevokeAppToken
{
    public function __construct(
        private RevokeApiToken $revoke,
    ) {}

    public function handle(RevokeTokenInput $input, ?string $ip, ?string $userAgent): void
    {
        $token = ApiToken::findToken($input->token);

        if ($token instanceof ApiToken && $token->client === ApiTokenClient::Mcp) {
            $this->revoke->handle($token, AuditActor::user($token->user, $ip, $userAgent));
        }
    }
}
