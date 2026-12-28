<?php

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Actions\LiveMoment\CancelFirstDeployment;
use App\Actions\LiveMoment\DismissLiveMoment;
use App\Actions\LiveMoment\RetryFirstDeployment;
use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Http\Toast;
use App\Models\Environment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The first deployment's card and "Site is live" on the canvas (D166,
 * D185). They arrive with the canvas props (`firstDeployment`,
 * `liveMoment`); closing the outcome, cancelling and
 * deploying again are the actions.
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

    public function cancel(Request $request, Project $project, Environment $environment, #[CurrentUser] User $user, CancelFirstDeployment $cancel): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);

        if ($cancel->handle($environment, $this->auditActor($request, $user)) > 0) {
            Toast::success('Deployment cancelled.');
        } else {
            Toast::info('It is already starting, so it runs to the end.');
        }

        return back();
    }

    public function retry(Request $request, Project $project, Environment $environment, #[CurrentUser] User $user, RetryFirstDeployment $retry): RedirectResponse
    {
        RouteScope::environment($project, $environment);
        Gate::authorize('deploy', $environment);

        $retry->handle($environment, $user, $this->auditActor($request, $user));

        return back();
    }
}
