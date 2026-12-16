<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Support\Crypto\OpaqueToken;
use App\Support\OAuth\AuthorizationGrant;
use Illuminate\Contracts\Cache\Repository;
use SensitiveParameter;

/**
 * Authorization codes (docs/16 §7.7, docs/09 R62): 256-bit, stored by their
 * hash for a minute, exchanged once. A used code stays known for a while,
 * so a second exchange can take back the first one's token.
 */
final readonly class AuthorizationCodes
{
    private const int LIFETIME_SECONDS = 60;

    private const int REMEMBER_SECONDS = 600;

    public function __construct(
        private Repository $cache,
    ) {}

    public function issue(AuthorizationGrant $grant): string
    {
        $code = OpaqueToken::generate();
        $this->cache->put($this->key('code', $code), $grant->toArray(), self::LIFETIME_SECONDS);

        return $code;
    }

    /**
     * The grant, once; null for an unknown, expired or used code.
     */
    public function redeem(#[SensitiveParameter] string $code): ?AuthorizationGrant
    {
        $stored = $this->cache->get($this->key('code', $code));

        // add() is atomic: of two simultaneous exchanges, one gets the grant.
        if (! is_array($stored) || ! $this->cache->add($this->key('used', $code), true, self::REMEMBER_SECONDS)) {
            return null;
        }

        $this->cache->forget($this->key('code', $code));

        return AuthorizationGrant::fromArray($stored);
    }

    public function rememberToken(#[SensitiveParameter] string $code, int $tokenId): void
    {
        $this->cache->put($this->key('token', $code), $tokenId, self::REMEMBER_SECONDS);
    }

    /**
     * The token a used code was exchanged for.
     */
    public function tokenId(#[SensitiveParameter] string $code): ?int
    {
        $id = $this->cache->get($this->key('token', $code));

        return is_numeric($id) ? (int) $id : null;
    }

    private function key(string $kind, #[SensitiveParameter] string $code): string
    {
        return "oauth:{$kind}:".OpaqueToken::hash($code);
    }
}
