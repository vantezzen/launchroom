<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\Teams\DismissTeamWelcome;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Team;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Dismisses the one-time "Welcome to <team>" card on Projects (U26).
 */
final class TeamWelcomeController extends Controller
{
    public function destroy(#[CurrentUser] User $user, #[CurrentTeam] Team $team, DismissTeamWelcome $dismiss): RedirectResponse
    {
        Gate::authorize('view', $team);

        $dismiss->handle($team, $user);

        return back();
    }
}
