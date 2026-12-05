<?php

declare(strict_types=1);

namespace App\Data\Api;

use App\Enums\DeploymentStatus;
use Spatie\LaravelData\Data;

/**
 * What a deploy hook call started (docs/16 §1.5): the deployment's public
 * id and its first status. Nothing else, since the caller has only the URL.
 */
final class DeployHookCallData extends Data
{
    public function __construct(
        public string $deployment,
        public DeploymentStatus $status,
    ) {}
}
