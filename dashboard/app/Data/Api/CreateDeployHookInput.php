<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Data\Attributes\PublicIdOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;

/**
 * Tokens & CLI → Create deploy hook (docs/16 §1.5): a name ("Contentful")
 * and the service instance it deploys, of the current team.
 */
final class CreateDeployHookInput extends Data
{
    public function __construct(
        #[Min(1), Max(80)]
        public string $name,
        #[PublicIdOf('sin')]
        public string $target,
    ) {}
}
