<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use App\Enums\Imports\ImportSourceKind;
use SensitiveParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * POST imports/sources: connect a platform and start reading it (docs/25
 * §8.1 Connect). The token is checked with one read before anything is
 * stored, then sealed (ImportVault); it never comes back.
 */
final class ConnectImportSourceData extends Data
{
    public function __construct(
        public ImportSourceKind $kind,
        #[Hidden, SensitiveParameter, Min(8), Max(4096)]
        public string $token,
        /** Self-hosted panels: https://panel.example.com */
        #[Max(2048)]
        public ?string $baseUrl = null,
        /** Owners only: the panel is on a private address (R5 LAN override). */
        public bool $allowPrivateNetwork = false,
        /** Keep the source connected after the run (else its token is deleted when the run ends). */
        public bool $keep = false,
    ) {}
}
