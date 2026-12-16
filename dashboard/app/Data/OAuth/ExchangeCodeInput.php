<?php

declare(strict_types=1);

namespace App\Data\OAuth;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

/**
 * A token request (RFC 6749 §4.1.3, RFC 7636 §4.5, RFC 8707 §2.2).
 */
final class ExchangeCodeInput extends Data
{
    public function __construct(
        #[MapInputName('grant_type')]
        public string $grantType,
        public string $code,
        #[MapInputName('client_id')]
        public string $clientId,
        #[MapInputName('code_verifier'), Regex('/^[A-Za-z0-9._~-]{43,128}$/D')]
        public string $codeVerifier,
        #[MapInputName('redirect_uri')]
        public ?string $redirectUri = null,
        public ?string $resource = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['clientId' => $this->clientId, 'code' => '[redacted]', 'codeVerifier' => '[redacted]'];
    }
}
