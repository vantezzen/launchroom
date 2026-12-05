<?php

declare(strict_types=1);

namespace App\Data\Deployments;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * Where memory was short for a deployment and what uses it (D118): the
 * server with the most room, what one copy needs, what it has left, and the
 * biggest users there, so the card can say what to stop or hibernate.
 */
final class MemoryUsageData extends Data
{
    /**
     * @param  list<MemoryUserData>  $users
     */
    public function __construct(
        public string $serverId,
        public string $serverName,
        public string $serverHref,
        public int $needMb,
        public int $freeMb,
        #[DataCollectionOf(MemoryUserData::class)]
        public array $users = [],
        /** Services on the server beyond the listed ones. */
        public int $more = 0,
    ) {}
}
