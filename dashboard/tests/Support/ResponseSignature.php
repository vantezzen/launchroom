<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Crypto\PublicKeyFormat;

/**
 * Verifies `X-LR-Signature` headers (protocol/SIGNING.md §3) the way the daemon
 * does, so tests can check what the dashboard signed: over the body alone
 * (launchroomd before response binding) or bound to the request (§3.1).
 */
final class ResponseSignature
{
    private const string PATTERN = '/^kid=([A-Za-z0-9._-]{1,64}), sig=([A-Za-z0-9+\/]{86}==)$/D';

    /**
     * @param  array<string, string>  $trustedKeys  kid => "ed25519:<base64>"
     */
    public static function verify(string $header, string $body, array $trustedKeys): bool
    {
        return self::verifyMessage($header, $body, $trustedKeys);
    }

    /**
     * A signature bound to the request it answers (protocol/SIGNING.md
     * §3.1), as launchroomd checks it.
     *
     * @param  array{method: string, path: string, query: string, keyId: string, nonce: string}  $binding
     * @param  array<string, string>  $trustedKeys  kid => "ed25519:<base64>"
     */
    public static function verifyBound(string $header, string $body, array $binding, array $trustedKeys): bool
    {
        $message = "launchroom-response/v1\n".implode("\n", [$binding['method'], $binding['path'], $binding['query'], $binding['keyId'], $binding['nonce']])."\n".$body;

        return self::verifyMessage($header, $message, $trustedKeys);
    }

    /**
     * @param  array<string, string>  $trustedKeys
     */
    private static function verifyMessage(string $header, string $body, array $trustedKeys): bool
    {
        if (preg_match(self::PATTERN, $header, $m) !== 1 || ! isset($trustedKeys[$m[1]])) {
            return false;
        }

        $publicKey = PublicKeyFormat::parseEd25519($trustedKeys[$m[1]]);
        $signature = base64_decode($m[2], true);

        if ($publicKey === null || $publicKey === '' || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, $body, $publicKey);
    }
}
