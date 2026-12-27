<?php

declare(strict_types=1);

namespace App\Services\Holds;

use App\Data\Holds\Hold;
use App\Enums\HoldKind;
use App\Models\Storage\VolumeDoubt;
use App\Services\Instance\RecoveryMode;
use App\Services\Volumes\MountedVolumes;

/**
 * Services whose data is in two places after the dashboard was restored
 * (D170, docs/14 §19): they would start on old data, so they wait for the
 * answer in the recovery checklist.
 */
final class VolumeDoubtHolds implements HoldSource
{
    public static function active(): array
    {
        // Recovery can't be finished with an open question, so there are none outside of it.
        if (! RecoveryMode::active()) {
            return [];
        }

        $holds = [];

        foreach (VolumeDoubt::query()->with('volume.serviceInstance.service')->orderBy('id')->get()->groupBy('volume_id') as $doubts) {
            $volume = $doubts->firstOrFail()->volume;
            $holds[] = new Hold(
                HoldKind::VolumeDoubt,
                self::heldBy($volume->id, $volume->service_instance_id),
                "the data of {$volume->serviceInstance->service->name} was found in two places after the dashboard was restored",
                'the answer in the recovery checklist',
            );
        }

        return $holds;
    }

    /**
     * @return list<int>
     */
    public static function heldBy(int $volumeId, int $instanceId): array
    {
        $ids = array_values(array_unique([$instanceId, ...MountedVolumes::borrowersOf([$volumeId])]));
        sort($ids);

        return $ids;
    }
}
