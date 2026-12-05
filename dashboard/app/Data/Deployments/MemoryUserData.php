<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Data;

/**
 * One of the services that use the most memory on a server, on the failure
 * card of a deployment that didn't fit there (D118).
 */
final class MemoryUserData extends Data
{
    public function __construct(
        public string $name,
        public string $projectName,
        public string $environmentName,
        /** Its highest use in the last hour, all its replicas on this server. */
        public int $memoryMb,
        /** Its service panel. */
        public string $href,
        /** Little traffic for a week: hibernation would free its memory (D115); its Hibernation settings. */
        public ?string $hibernateHref = null,
    ) {}
}
