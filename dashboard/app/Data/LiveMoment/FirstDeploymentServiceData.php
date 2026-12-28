<?php

declare(strict_types=1);

namespace App\Data\LiveMoment;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * Another service of a first deployment beside the one its card leads with.
 */
final class FirstDeploymentServiceData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $logo,
        public string $deploymentId,
        #[LiteralTypeScriptType("'deploying' | 'live' | 'failed'")]
        public string $state,
        /** The step it is in ("Build"); null while it waits for its turn, once it is live and when it failed. */
        public ?string $step = null,
    ) {}
}
