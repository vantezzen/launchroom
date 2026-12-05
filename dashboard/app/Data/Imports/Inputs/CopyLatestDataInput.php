<?php

declare(strict_types=1);

namespace App\Data\Imports\Inputs;

use Spatie\LaravelData\Attributes\Validation\Accepted;
use Spatie\LaravelData\Data;

/**
 * POST imports/{importRun}/items/{importItem}/copy-latest: copy a
 * database's data again, replacing what the first copy brought, once the
 * user stopped the app at the source (docs/25 §6.5).
 */
final class CopyLatestDataInput extends Data
{
    public function __construct(
        #[Accepted]
        public bool $sourceStopped,
    ) {}
}
