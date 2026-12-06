<?php

declare(strict_types=1);

namespace App\Data\Security;

use App\Data\Protocol\V1\SecurityPatch;

/**
 * One security patch an app's build sends (D140) and the service instances
 * whose open findings it fixes (the app, its workers and crons); empty for
 * a patch carried over from the live build.
 */
final readonly class SecurityPatchCandidate
{
    /**
     * @param  list<int>  $instanceIds
     */
    public function __construct(
        public SecurityPatch $patch,
        public array $instanceIds,
    ) {}
}
