<?php

declare(strict_types=1);

namespace App\Listeners\Teams;

use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Settings → Members shows owners and admins when each person last signed
 * in (D124). Only the time: no IP or device is kept for it. A quiet write
 * that never touches `updated_at`.
 */
final class RecordSignIn
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || $user->robot_team_id !== null) {
            return;
        }

        User::query()->whereKey($user->getKey())->toBase()->update(['last_signed_in_at' => now()]);
    }
}
