<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;

/**
 * Measures a server's CPU and disk for about a minute (protocol
 * ServerTestSpec, "Test this server", D168); with `storage` only that
 * storage's speed (D170). launchroomd fixes the phases and sizes. The result
 * is TaskCompletion.serverTest.
 * Pinned: its creator checks the server's `serverTest` feature.
 */
final class ServerTestSpec extends TaskSpec
{
    public function __construct(
        public ?string $storage = null,
    ) {}

    public function type(): DaemonTaskType
    {
        return DaemonTaskType::ServerTest;
    }

    public function requiredFeatures(): array
    {
        return $this->storage === null ? [] : [DaemonFeature::Storage];
    }
}
