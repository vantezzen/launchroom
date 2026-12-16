<?php

declare(strict_types=1);

namespace App\Data\OAuth;

use Spatie\LaravelData\Data;

/**
 * RFC 7009 §2.1.
 */
final class RevokeTokenInput extends Data
{
    public function __construct(
        public string $token,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]'];
    }
}
