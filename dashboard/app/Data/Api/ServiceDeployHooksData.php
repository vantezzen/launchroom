<?php

declare(strict_types=1);

namespace App\Data\Api;

use Spatie\LaravelData\Data;

/**
 * Settings → Deploy → Deploy hooks (D124, docs/16 §1.5): the hooks that
 * deploy this service in this environment, the target a new one gets (null
 * while it can't have one) and why not.
 */
final class ServiceDeployHooksData extends Data
{
    /**
     * @param  list<DeployHookData>  $hooks
     */
    public function __construct(
        public array $hooks,
        public ?DeployHookTargetData $target,
        /** Why a hook can't be made here yet ("Deploy it once first."), null when it can. */
        public ?string $unavailable,
        public bool $canManage,
    ) {}
}
