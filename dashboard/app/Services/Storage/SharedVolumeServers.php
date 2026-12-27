<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\DaemonFeature;
use App\Models\Storage\StorageServer;
use App\Models\Volume;

/** Where a volume that several servers use may run (D170, contract-2 §4.2). */
final class SharedVolumeServers
{
    /**
     * Servers that reach its storage now and say who uses what there.
     *
     * @return list<int>
     */
    public static function of(Volume $volume): array
    {
        $volume->loadMissing('storage.servers.server');

        return array_values($volume->storage?->servers
            ->filter(static fn (StorageServer $row): bool => $row->connected && $row->isReady() && $row->server->supportsDaemonFeature(DaemonFeature::StorageClaims))
            ->map(static fn (StorageServer $row): int => $row->server_id)
            ->all() ?? []);
    }
}
