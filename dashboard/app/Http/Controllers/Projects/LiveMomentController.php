<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\LiveMoment\DismissLiveMoment;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Environment;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Site is live" on the canvas (D166). It arrives with the canvas props
 * (`liveMoment`); closing it is the only action.
 */
final class LiveMomentController extends Controller
{
    public function dismiss(Project $project, Environment $environment, DismissLiveMoment $dismiss): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('view', $environment);

        $dismiss->handle($environment);

        return back();
    }
}
