<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Specs\ChangeItem;
use App\Models\ServiceInstance;
use App\Support\Changes\ServiceChanges;

/**
 * How the settings a redeploy uses (the environment's last applied ones)
 * differ from those of the live version (D176, the redeploy dialog): after
 * a failed deploy or a rollback they do.
 */
final class RedeployPreview
{
    /**
     * @return list<ChangeItem>
     */
    public function for(ServiceInstance $instance): array
    {
        $instance->loadMissing(['service', 'activeDeployment.revision', 'environment.lastAppliedRevision']);
        $live = $instance->activeDeployment?->revision;
        $applied = $instance->environment->lastAppliedRevision;

        if ($live === null || $applied === null || $live->id === $applied->id) {
            return [];
        }

        return array_values(array_filter(
            ServiceChanges::between($live->spec, $applied->spec, $instance->service->public_id),
            static fn (ChangeItem $item): bool => $item->effect->needsDeployment(),
        ));
    }
}
