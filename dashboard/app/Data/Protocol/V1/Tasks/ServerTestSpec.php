<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1\Tasks;

use App\Enums\DaemonTaskType;

/**
 * Measures a server's CPU and disk for about a minute (protocol
 * ServerTestSpec, "Test this server", D168). No parameters: launchroomd
 * fixes the phases and sizes. The result is TaskCompletion.serverTest.
 * Pinned: its creator checks the server's `serverTest` feature.
 */
final class ServerTestSpec extends TaskSpec
{
    public function type(): DaemonTaskType
    {
        return DaemonTaskType::ServerTest;
    }
}
