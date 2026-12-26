<?php

declare(strict_types=1);

namespace App\Http\Controllers\Systems;

use App\Data\Systems\HandledForYouData;
use App\Data\Systems\SystemStatusData;
use App\Http\Controllers\Controller;
use App\Http\Routing\CurrentTeam;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Queries\HandledForYou;
use App\Queries\SystemStatus;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The systems badge and the Handled for you view (D167, docs/08 §26).
 * The view is a dialog over the team pages (`?handled=1`); `/handled` is its
 * shareable address and opens it over Projects.
 */
final class HandledForYouController extends Controller
{
    public function show(#[CurrentTeam] Team $team): RedirectResponse
    {
        Gate::authorize('viewAny', [Project::class, $team]);

        return to_route('projects.index', ['handled' => 1]);
    }

    /** The badge: polled while a team page is open, refetched on nudges. */
    public function status(#[CurrentUser] User $user, #[CurrentTeam] Team $team, SystemStatus $status): SystemStatusData
    {
        Gate::authorize('viewAny', [Project::class, $team]);

        return $status->for($team, $user);
    }

    /** The view's content, loaded when it opens. */
    public function data(#[CurrentUser] User $user, #[CurrentTeam] Team $team, HandledForYou $view): HandledForYouData
    {
        Gate::authorize('viewAny', [Project::class, $team]);

        return $view->for($team, $user);
    }
}
