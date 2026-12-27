<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Enums\Storage\StorageState;
use App\Support\Canvas\NodeStatus;

/** A storage a service's data is on that its server can't use now (D170); an input of {@see NodeStatus}. */
final readonly class WaitingStorage
{
    public function __construct(
        public string $id,
        public string $name,
        public string $server,
        public StorageState $state,
        /** Another server that uses the data there, by name. */
        public ?string $claimedBy = null,
        /** Network storage: it doesn't answer rather than being unplugged. */
        public bool $network = false,
    ) {}
}
