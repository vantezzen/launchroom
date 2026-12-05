<?php

declare(strict_types=1);

namespace App\Data\Api;

use SensitiveParameter;
use Spatie\LaravelData\Data;

/**
 * The create response: the hook and its URL, shown once (`Cache-Control:
 * no-store`, never flashed into the session).
 */
final class CreatedDeployHookData extends Data
{
    public function __construct(
        public DeployHookData $hook,
        #[SensitiveParameter]
        public string $url,
    ) {}
}
