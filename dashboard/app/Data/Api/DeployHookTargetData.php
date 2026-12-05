<?php

declare(strict_types=1);

namespace App\Data\Api;

use Spatie\LaravelData\Data;

/**
 * Something a new deploy hook can deploy: one service in one environment.
 */
final class DeployHookTargetData extends Data
{
    public function __construct(
        /** The service instance's public id. */
        public string $id,
        public string $projectName,
        public string $environmentName,
        public string $serviceName,
    ) {}
}
