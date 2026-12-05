<?php

declare(strict_types=1);

namespace App\Queries\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\ServiceInstance;

/**
 * The database service instance an import's database item copies into
 * (docs/25 §6.2): the one its project or environment item created. Null
 * until that item created it, or after someone removed the service.
 */
final class ImportDataTarget
{
    public static function owner(ImportRun $run, ImportRunItem $item): ?ImportRunItem
    {
        $run->loadMissing('items');
        $owner = $run->items->firstWhere('key', $item->depends_on[0] ?? $item->project_key);

        return $owner instanceof ImportRunItem ? $owner : null;
    }

    public static function instance(ImportRunItem $owner, PlannedDataItem $planned): ?ServiceInstance
    {
        $serviceId = $owner->state->services[$planned->service] ?? null;

        return $serviceId === null || $owner->state->environmentId === null ? null : ServiceInstance::query()
            ->where('environment_id', $owner->state->environmentId)
            ->where('service_id', $serviceId)
            ->with('service')
            ->first();
    }
}
