<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/** How many servers use a volume at once (D170). */
enum VolumeAccess: string
{
    /** Pinned to `volumes.server_id` once placed. */
    case OneServer = 'one_server';

    /** Every server its shared storage is connected to; `server_id` is null then. */
    case SeveralServers = 'several_servers';
}
