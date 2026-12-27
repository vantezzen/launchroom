<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Data\Protocol\V1\StorageMarker;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageStatus;
use App\Models\InstanceSettings;
use App\Models\Storage\Storage;

/** Which launchroom storage a refused setup of network storage found at its address (D170). */
final class EarlierStorage
{
    /** The team's storage it already is, for "Connect"; null when it is none a server can join. */
    public static function joinable(Storage $failed): ?Storage
    {
        $marker = self::marker($failed);

        return $marker instanceof StorageMarker ? Storage::query()
            ->current()
            ->where('team_id', $failed->team_id)
            ->where('public_id', $marker->storage)
            ->where('status', StorageStatus::Ready)
            ->get()
            ->first(static fn (Storage $storage): bool => $storage->isShared()) : null;
    }

    /** The marker of a storage nobody uses any more. What another team kept there stays theirs. */
    public static function adoptable(Storage $failed): ?StorageMarker
    {
        $marker = self::marker($failed);

        if (! $marker instanceof StorageMarker) {
            return null;
        }

        $known = Storage::query()->where('public_id', $marker->storage)->first();

        return $known === null || ($known->team_id === $failed->team_id && $known->removed_at !== null) ? $marker : null;
    }

    private static function marker(Storage $failed): ?StorageMarker
    {
        $marker = $failed->status === StorageStatus::Failed && $failed->failure === StorageSetupRefusal::MarkerExists->value ? $failed->servers->first()?->marker : null;

        return $marker?->installation === InstanceSettings::instanceId() ? $marker : null;
    }
}
