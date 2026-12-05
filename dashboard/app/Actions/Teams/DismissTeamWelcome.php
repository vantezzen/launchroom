<?php

declare(strict_types=1);

namespace App\Actions\Teams;

use App\Models\Membership;
use App\Models\Team;
use App\Models\User;

/**
 * "Got it" on the "Welcome to <team>" card (U26): stored on the member's
 * own membership, so it never shows again for that team.
 */
final readonly class DismissTeamWelcome
{
    public function handle(Team $team, User $user): void
    {
        Membership::query()
            ->where('team_id', $team->id)
            ->where('user_id', $user->id)
            ->whereNull('welcomed_at')
            ->update(['welcomed_at' => now()]);
    }
}
