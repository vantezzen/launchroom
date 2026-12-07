<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use App\Enums\Imports\ImportSourceKind;
use SensitiveParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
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
        /** Hosted platforms: the team or workspace to read (an id, a slug or a name), when the token reaches several. Empty: every one it reaches. */
        #[Max(255), Regex('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,254}$/D')]
        public ?string $scope = null,
        /** Platforms with a dashboard login only (CapRover): the two-factor code for the one sign-in. Never stored. */
        #[Hidden, SensitiveParameter, Max(16), Regex('/^[0-9]{4,16}$/D')]
        public ?string $code = null,
    ) {}
}
