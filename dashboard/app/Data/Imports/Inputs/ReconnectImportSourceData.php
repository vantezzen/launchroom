<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use SensitiveParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * PUT imports/sources/{importSource}/token: a new token for a source whose
 * token stopped working ("Reconnect Railway"); reading continues where it stopped.
 */
final class ReconnectImportSourceData extends Data
{
    public function __construct(
        #[Hidden, SensitiveParameter, Min(8), Max(4096)]
        public string $token,
    ) {}
}
