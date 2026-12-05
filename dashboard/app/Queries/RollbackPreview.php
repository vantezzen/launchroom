<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Specs\ChangeItem;
use App\Models\Deployment;
use App\Support\Changes\SpecDiff;

/**
 * What a rollback changes for the service (D118, the rollback dialog): the
 * items between the configuration that serves now and the target's, worded
 * like staged changes ("variable GREETING removed"). Values never leave
 * the server, as in every diff (ChangeItem).
 */
final class RollbackPreview
{
    /**
     * @return list<ChangeItem>
     */
    public function for(Deployment $target): array
    {
        $target->loadMissing(['revision', 'serviceInstance.service', 'serviceInstance.activeDeployment.revision']);
        $current = $target->serviceInstance->activeDeployment?->revision;
        $before = $target->revision;

        if ($current === null || $before === null || $current->id === $before->id) {
            return [];
        }

        $service = $target->serviceInstance->service->public_id;
        $items = SpecDiff::between($current->spec, $before->spec)->items;

        return array_values(array_filter($items, static fn (ChangeItem $item): bool => $item->serviceId === $service));
    }
}
