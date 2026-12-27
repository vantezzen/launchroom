<?php

declare(strict_types=1);

namespace App\Policies\Moves;

use App\Models\Moves\VolumeTakeover;
use App\Models\User;

final class VolumeTakeoverPolicy
{
    /** Whoever could have moved the service's data. */
    public function close(User $user, VolumeTakeover $takeover): bool
    {
        return $user->can('moveData', $takeover->serviceInstance);
    }
}
