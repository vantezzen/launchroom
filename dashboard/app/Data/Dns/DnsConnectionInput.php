<?php

declare(strict_types=1);

namespace App\Data\Dns;

use SensitiveParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Data;

/**
 * Connect Cloudflare for Set up DNS (D156): the pasted API token, or the
 * instance's certificate token (D47, instance owners only).
 */
final class DnsConnectionInput extends Data
{
    public function __construct(
        #[Hidden, SensitiveParameter, Max(512)]
        public ?string $token = null,
        public bool $useCertificateToken = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['token' => '[redacted]', 'useCertificateToken' => $this->useCertificateToken];
    }
}
