<?php

declare(strict_types=1);

namespace App\Support\Crypto;

use App\Support\Cron\CronRequestRules;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Seals a request-path cron's headers to a daemon's X25519 key (D139,
 * protocol CronRequestHeaders): base64(crypto_box_seal({"serverId",
 * "workloadId", "headers"})), like a workload's env ({@see WorkloadEnvSealer}).
 * Binding the server and the cron's workload id into the plaintext prevents
 * re-targeting; the values (a `Bearer` secret) never travel in the clear.
 */
final class CronRequestHeaderSealer
{
    /**
     * @param  string  $sealingKey  `x25519:<base64>` from enrollment
     * @param  array<string, string>  $headers
     */
    public static function seal(string $sealingKey, string $serverId, string $workloadId, #[SensitiveParameter] array $headers): string
    {
        $publicKey = PublicKeyFormat::parseX25519($sealingKey);

        if ($publicKey === null) {
            throw new InvalidArgumentException('The server has no valid X25519 sealing key.');
        }

        if (count($headers) > CronRequestRules::MAX_HEADERS) {
            throw new InvalidArgumentException('A cron sends at most '.CronRequestRules::MAX_HEADERS.' headers.');
        }

        foreach ($headers as $name => $value) {
            if (CronRequestRules::nameError((string) $name) !== null || ! CronRequestRules::sendable($value)) {
                throw new InvalidArgumentException("Header {$name} can't be sent (name grammar, line break or size).");
            }
        }

        $document = json_encode(
            ['serverId' => $serverId, 'workloadId' => $workloadId, 'headers' => (object) $headers],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return base64_encode(sodium_crypto_box_seal($document, $publicKey));
    }
}
