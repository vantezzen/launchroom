<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Protocol\V1\StorageMarker;
use App\Data\Storage\NetworkSetupData;
use App\Enums\Storage\StorageStatus;
use App\Models\Storage\Storage;
use App\Services\Storage\EarlierStorage;
use App\Services\Storage\NetworkStorages;

/** How the setup of a network storage goes, for the dialog that started it (D170). Callers authorize. */
final class NetworkSetups
{
    public function of(Storage $storage): NetworkSetupData
    {
        $storage->loadMissing('servers.server');
        $row = $storage->servers->first();
        $failed = $storage->status === StorageStatus::Failed;
        $join = $failed ? EarlierStorage::joinable($storage) : null;

        return new NetworkSetupData(
            id: $storage->public_id,
            status: $storage->status,
            href: route('storage.show', $storage, false),
            reason: $failed ? $storage->failure : null,
            message: $failed ? $storage->failure_message : null,
            address: $row?->address,
            publicIp: $row?->address === null ? null : NetworkStorages::seenAs($row->server, $row->address),
            firewallOff: $row !== null && NetworkStorages::firewallOff($row->server),
            joinId: $join?->public_id,
            joinName: $join?->name,
            canAdopt: $failed && EarlierStorage::adoptable($storage) instanceof StorageMarker,
        );
    }
}
